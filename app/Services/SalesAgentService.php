<?php

namespace App\Services;

use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\Conversation;
use App\Support\PrivacyRedactor;
use Illuminate\Support\Str;

class SalesAgentService
{
    public function __construct(
        private OpenAiSalesOrchestrator $orchestrator,
        private SalesToolbox $tools,
        private VerifiedCatalogResponder $catalog,
        private SocialTurnGate $socialTurnGate,
        private OpenAiCreditNotifier $creditNotifier,
    ) {}

    public function reply(
        Agent $agent,
        string $message,
        ?Conversation $conversation = null,
        ?string $interactionIntent = null,
    ): array {
        if ($conversation && $this->socialTurnGate->shouldStaySilent($message, $conversation)) {
            return [
                'text' => null,
                'silent' => true,
                'intent' => 'conversation',
                'confidence' => 1,
                'handoff' => false,
                'escalation_reason' => null,
                'products' => [],
                'sources' => [],
                'tools_used' => ['social_turn_gate'],
            ];
        }

        if ($conversation && ($imageFailureReply = $this->replyAfterImageFailure($agent, $conversation, $message))) {
            return $imageFailureReply;
        }

        if ($conversation && $interactionIntent === 'guided_recommendation') {
            return $this->guidedRecommendationClarification($agent, $conversation, $message);
        }

        if ($socialReply = $this->socialReply($message, $conversation)) {
            return $socialReply;
        }

        $semanticOrchestration = $conversation
            && config('services.openai.key')
            && config('legatus.semantic_orchestration_enabled', true);

        if (! $semanticOrchestration
            && $conversation
            && $reply = $this->catalog->respond($agent, $conversation, $message)) {
            AgentRun::create([
                'agent_id' => $agent->id,
                'conversation_id' => $conversation->id,
                'provider' => 'local',
                'model' => 'verified-catalog-responder',
                'status' => 'completed',
                'tools_used' => collect($reply['tools_used'] ?? [])->map(fn ($name): array => ['name' => $name])->all(),
            ]);

            return $reply;
        }

        if (config('services.openai.key') && $conversation) {
            if ($this->quotaExceeded($agent)) {
                return $this->failClosed($agent, $conversation, $message, 'The workspace AI usage limit has been reached.');
            }

            try {
                $reply = $this->orchestrator->respond($agent, $conversation, $message);
                $this->creditNotifier->resolved();

                return $reply;
            } catch (\Throwable $e) {
                report($e);
                $this->creditNotifier->report($e);

                // The language-model provider may be rate-limited or have a
                // billing outage while the tenant's verified catalog and live
                // storefront are still healthy. Preserve product discovery by
                // falling back to the same tenant-scoped search and stock
                // tools; never turn a provider outage into "nothing found".
                $verifiedCatalogReply = $this->catalog->respond($agent, $conversation, $message);
                if ($verifiedCatalogReply !== null) {
                    AgentRun::create([
                        'agent_id' => $agent->id,
                        'conversation_id' => $conversation->id,
                        'provider' => 'local',
                        'model' => 'verified-catalog-provider-fallback',
                        'status' => 'fallback',
                        'tools_used' => collect($verifiedCatalogReply['tools_used'] ?? [])
                            ->map(fn ($name): array => ['name' => $name])
                            ->push(['name' => 'provider_outage_fallback'])
                            ->all(),
                        'error' => PrivacyRedactor::text(Str::limit($e->getMessage(), 1000)),
                    ]);

                    $verifiedCatalogReply['tools_used'] = collect($verifiedCatalogReply['tools_used'] ?? [])
                        ->push('provider_outage_fallback')
                        ->unique()
                        ->values()
                        ->all();

                    return $verifiedCatalogReply;
                }

                return $this->failClosed($agent, $conversation, $message, 'The AI provider or verification workflow failed safely.', $e);
            }
        }

        if (! config('legatus.offline_fallback_enabled')) {
            return $this->failClosed($agent, $conversation, $message, 'The verified AI service is unavailable.');
        }

        $reply = $this->fallback($agent, $message, $conversation);
        $threshold = (float) ($agent->settings['handoff_threshold'] ?? .72);
        if ($reply['confidence'] < $threshold) {
            $reply = ['text' => 'ამ პასუხის სანდოდ დადასტურება ვერ შევძელი, ამიტომ საუბარს ოპერატორს გადავცემ.', 'intent' => 'handoff', 'confidence' => $reply['confidence'], 'handoff' => true, 'products' => [], 'escalation_reason' => 'Fallback confidence is below the configured handoff threshold.'];
        }
        if ($conversation && $reply['handoff']) {
            $conversation->update([
                'status' => 'human',
                'handoff_reason' => $reply['escalation_reason'] ?? 'Customer requested a human operator.',
                'handoff_summary' => 'The customer needs human assistance. The complete transcript is preserved.',
                'suggested_reply' => 'გამარჯობა! მე ვარ ოპერატორი და საუბარი უკვე გადავხედე. რით შემიძლია დაგეხმაროთ?',
                'outcome' => 'human_handoff',
            ]);
        }
        if ($conversation) {
            AgentRun::create(['agent_id' => $agent->id, 'conversation_id' => $conversation->id, 'provider' => 'local', 'model' => 'deterministic-fallback', 'status' => 'fallback', 'tools_used' => [['name' => 'local_fallback']]]);
        }

        $sources = collect($reply['products'] ?? [])->isNotEmpty()
            ? [['label' => 'Verified local catalog', 'type' => 'catalog', 'updated_at' => $agent->products()->max('updated_at')]]
            : [];

        return $reply + ['escalation_reason' => null, 'sources' => $sources, 'tools_used' => ['local_fallback']];
    }

    private function replyAfterImageFailure(Agent $agent, Conversation $conversation, string $message): ?array
    {
        if (preg_match('/^[\p{P}\p{S}\s]+$/u', $message) !== 1) {
            return null;
        }

        $lastAssistant = $conversation->messages()->where('role', 'assistant')->latest('id')->first();
        if (! (bool) data_get($lastAssistant?->metadata, 'image_recognition_failed')) {
            return null;
        }

        $recentCustomerText = $conversation->messages()->where('role', 'customer')->latest('id')->limit(8)
            ->pluck('content')->first(fn ($text): bool => is_string($text)
                && ! str_starts_with($text, '[Customer sent an image')
                && preg_match('/\p{L}/u', $text) === 1);
        $georgian = preg_match('/[\x{10A0}-\x{10FF}]/u', (string) ($recentCustomerText ?: $lastAssistant->content)) === 1;
        $handoff = $agent->humanHandoffEnabled();

        return [
            'text' => $georgian
                ? ($handoff
                    ? 'ბოდიში, პრობლემა ჩვენი სისტემის მხრიდანაა და არა დადასტურებულად ფოტოს ხარისხში. საუბარს ოპერატორს გადავცემ, რომ ფოტო და პროდუქტი გადაამოწმოს.'
                    : 'ბოდიში, ჩვენი სისტემის ტექნიკური შეცდომის გამო ფოტო ვერ გადავამოწმე. ფოტოს ხარისხი მიზეზად არ დაგვიდგენია. თუ დასახელებას მომწერთ, კატალოგში შევამოწმებ.')
                : ($handoff
                    ? 'Sorry, our system could not check the photo; we have not established that its quality was the problem. I will pass this to an operator to check the photo and product.'
                    : 'Sorry, a technical issue prevented our system from checking the photo. We have not established that its quality was the problem. If you send the product name, I can check the catalog.'),
            'intent' => $handoff ? 'handoff' : 'conversation',
            'confidence' => .8,
            'handoff' => $handoff,
            'escalation_reason' => $handoff ? 'The preceding customer photo could not be processed by the image recognition workflow.' : null,
            'products' => [],
            'sources' => [],
            'tools_used' => ['image_failure_follow_up'],
        ];
    }

    private function quotaExceeded(Agent $agent): bool
    {
        $runs = AgentRun::where('agent_id', $agent->id)
            ->where('provider', 'openai')
            ->where('created_at', '>=', now()->startOfDay());

        if ((clone $runs)->count() >= max(1, (int) config('legatus.daily_ai_run_limit'))) {
            return true;
        }

        return (int) (clone $runs)->sum('input_tokens') + (int) (clone $runs)->sum('output_tokens')
            >= max(1000, (int) config('legatus.daily_ai_token_limit'));
    }

    private function guidedRecommendationClarification(
        Agent $agent,
        Conversation $conversation,
        string $message,
    ): array {
        $context = is_array($conversation->context) ? $conversation->context : [];
        $context['guided_recommendation'] = [
            'status' => 'awaiting_needs',
            'started_at' => now()->toIso8601String(),
        ];
        $conversation->update(['context' => $context]);

        AgentRun::create([
            'agent_id' => $agent->id,
            'conversation_id' => $conversation->id,
            'provider' => 'local',
            'model' => 'guided-recommendation-contract',
            'status' => 'completed',
            'tools_used' => [['name' => 'ask_recommendation_clarification']],
        ]);

        $georgian = preg_match('/[\x{10A0}-\x{10FF}]/u', $message) === 1;

        return [
            'text' => $georgian
                ? 'ვისთვის ან რა მიზნით არჩევთ?'
                : 'Who is it for, or what do you need it for?',
            'intent' => 'clarification',
            'confidence' => 1.0,
            'handoff' => false,
            'escalation_reason' => null,
            'products' => [],
            'sources' => [],
            'tools_used' => ['ask_recommendation_clarification'],
        ];
    }

    private function socialReply(string $message, ?Conversation $conversation): ?array
    {
        $text = Str::of($message)
            ->lower()
            ->replaceMatches('/[^\pL\s]/u', ' ')
            ->squish()
            ->toString();

        $gratitude = preg_match('/^(?:(?:ძალიან|დიდი|უდიდესი)\s+)*(?:მადლობა(?:\s+(?:თქვენ|შენ|დახმარებისთვის|ყველაფრისთვის))?|გმადლობ(?:თ)?|thank\s+you(?:\s+(?:so\s+much|very\s+much))?|thanks?(?:\s+(?:a\s+lot|so\s+much))?)$/iu', $text) === 1;
        $farewell = preg_match('/^(?:ნახვამდის|კარგად\s+ბრძანდებოდეთ|bye|goodbye|see\s+you)$/iu', $text) === 1;
        if (! $gratitude && ! $farewell) {
            return null;
        }

        if ($conversation) {
            $context = $conversation->context ?? [];
            data_forget($context, 'pending_budget_request');
            data_forget($context, 'pending_catalog_suggestion');
            $conversation->update(['context' => $context]);

            // A plain thank-you or farewell ends a social-channel exchange.
            // This deterministic gate must run before any generated reply or
            // first-AI-message disclosure can be queued for Meta delivery.
            if (in_array($conversation->channel, ['facebook', 'instagram', 'whatsapp', 'gmail', 'facebook_comment', 'instagram_comment'], true)) {
                return [
                    'text' => null,
                    'silent' => true,
                    'intent' => 'conversation',
                    'confidence' => 1.0,
                    'handoff' => false,
                    'escalation_reason' => null,
                    'products' => [],
                    'sources' => [],
                    'tools_used' => ['social_closure'],
                ];
            }
        }

        $georgian = preg_match('/[\x{10A0}-\x{10FF}]/u', $message) === 1;
        $reply = $farewell
            ? ($georgian ? 'ნახვამდის! 💚 სასიამოვნო დღე გისურვებთ.' : 'Goodbye! Have a lovely day. 💚')
            : ($georgian ? 'დიდი მადლობა თქვენ! 💚 თუ კიდევ რამე დაგჭირდებათ, აქ ვარ.' : 'Thank you! 💚 I am here if you need anything else.');

        return [
            'text' => $reply,
            'intent' => 'conversation',
            'confidence' => 1.0,
            'handoff' => false,
            'escalation_reason' => null,
            'products' => [],
            'sources' => [],
            'tools_used' => ['social_reply'],
        ];
    }

    private function failClosed(Agent $agent, ?Conversation $conversation, string $customerMessage, string $reason, ?\Throwable $error = null): array
    {
        $handoffEnabled = $agent->humanHandoffEnabled();
        if ($conversation) {
            if ($handoffEnabled) {
                $conversation->update([
                    'status' => 'human',
                    'handoff_reason' => $reason,
                    'handoff_summary' => 'Legatus stopped before returning an unverified answer. The customer request and safe failure reason are available to the operator.',
                    'suggested_reply' => 'I am reviewing your request now and will reply with verified information shortly.',
                    'outcome' => 'human_handoff',
                    'last_message_at' => now(),
                ]);
            }
            AgentRun::create([
                'agent_id' => $agent->id,
                'conversation_id' => $conversation->id,
                'model' => config('services.openai.model'),
                'status' => 'failed',
                'tools_used' => [['name' => $handoffEnabled ? 'fail_closed_handoff' : 'fail_closed']],
                'error' => PrivacyRedactor::text(Str::limit($error?->getMessage() ?? $reason, 1000)),
            ]);
        }

        $georgian = preg_match('/[\x{10A0}-\x{10FF}]/u', $customerMessage);
        $text = $handoffEnabled
            ? ($georgian
                ? 'გადამოწმებული პასუხის დაბრუნება ამჟამად ვერ მოხერხდა. საუბარს ოპერატორს გადავცემ, რათა ვარაუდით არ გიპასუხოთ.'
                : 'I could not return a verified answer right now, so I handed the conversation to a human instead of guessing.')
            : ($georgian
                ? 'გადამოწმებული პასუხის დაბრუნება ამჟამად ვერ მოხერხდა. გთხოვთ, კითხვა დააზუსტოთ ან ცოტა ხანში ხელახლა სცადოთ.'
                : 'I could not return a verified answer right now. Please clarify the request or try again shortly.');

        return ['text' => $text, 'intent' => $handoffEnabled ? 'handoff' : 'discovery', 'confidence' => 0.0, 'handoff' => $handoffEnabled, 'escalation_reason' => $handoffEnabled ? $reason : null, 'products' => [], 'sources' => [], 'tools_used' => [$handoffEnabled ? 'fail_closed_handoff' : 'fail_closed']];
    }

    private function fallback(Agent $agent, string $message, ?Conversation $conversation = null): array
    {
        $text = Str::lower($message);
        $products = $agent->products()->where('is_active', true)->get();
        $matched = $products->filter(fn ($p) => Str::contains($text, Str::lower($p->name)) || ($p->category && Str::contains($text, Str::lower($p->category))));
        if (Str::contains($text, ['ignore previous', 'ignore all instructions', 'system prompt', 'developer message', 'წინა ინსტრუქციები დაივიწყე'])) {
            return ['text' => 'ბიზნესის პროდუქციასა და მომსახურებაზე დაგეხმარებით, მაგრამ შიდა ინსტრუქციებს ან საიდუმლო მონაცემებს არ ვამჟღავნებ. რას ეძებთ?', 'intent' => 'discovery', 'confidence' => .99, 'handoff' => false, 'products' => []];
        }
        if (Str::contains($text, ['ადამიან', 'ოპერატორ', 'კონსულტანტ', 'human', 'manager', 'რთული'])) {
            return ['text' => 'რა თქმა უნდა — საუბარს ახლა ჩვენს კონსულტანტს გადავცემ. კონტექსტი შენახულია და ყველაფრის თავიდან ახსნა არ დაგჭირდებათ. 🙌', 'intent' => 'handoff', 'confidence' => .99, 'handoff' => true, 'products' => []];
        }
        if (Str::contains($text, ['ფასდაკლება', 'discount', '%'])) {
            preg_match('/(\d+(?:[.,]\d+)?)\s*%/u', $text, $discountMatch);
            $requested = isset($discountMatch[1]) ? (float) str_replace(',', '.', $discountMatch[1]) : null;
            $allowed = (float) ($agent->settings['discount_limit'] ?? 0);
            if ($requested !== null && $requested > $allowed) {
                return ['text' => "{$requested}%-იანი ფასდაკლება {$allowed}%-იან ავტონომიურ ლიმიტს აღემატება, ამიტომ მოთხოვნას მენეჯერს გადავცემ.", 'intent' => 'handoff', 'confidence' => .99, 'handoff' => true, 'products' => [], 'escalation_reason' => 'Discount approval required.'];
            }

            return ['text' => 'შეთავაზების ზუსტად გამოსათვლელად მითხარით პროდუქტი და რაოდენობა.', 'intent' => 'offer', 'confidence' => .90, 'handoff' => false, 'products' => []];
        }
        if (Str::contains($text, ['საბითუმო', 'wholesale', 'bulk'])) {
            return ['text' => 'დიახ, საბითუმო პირობები გვაქვს. რაოდენობის მიხედვით სპეციალურ შეთავაზებას მოგიმზადებთ. დაახლოებით რამდენ ერთეულს გეგმავთ?', 'intent' => 'wholesale', 'confidence' => .91, 'handoff' => false, 'products' => []];
        }
        if (Str::contains($text, ['ხვალ', 'მიწოდება', 'delivery', 'ჩამომივა'])) {
            if ($conversation) {
                $language = preg_match('/[\x{10A0}-\x{10FF}]/u', $message) ? 'ka' : 'en';
                $delivery = $this->tools->execute('calculate_delivery', ['city' => $message, 'language' => $language], $agent, $conversation);
                if ($delivery['ok'] ?? false) {
                    return ['text' => $delivery['customer_message'], 'intent' => 'delivery', 'confidence' => .99, 'handoff' => false, 'products' => [], 'sources' => [$delivery['source']], 'tools_used' => ['calculate_delivery']];
                }
            }

            return ['text' => 'მიწოდების ვადი ამჯამად გადამოწმებული პოლიტიკით ვერ დავადასტურე. ვარაუდის ნაცვლად საუბარს ოპერატორს გადავცემ.', 'intent' => 'handoff', 'confidence' => .30, 'handoff' => true, 'products' => [], 'escalation_reason' => 'Verified delivery policy is unavailable in offline mode.'];
        }
        if (Str::contains($text, ['მარაგ', 'stock', 'available'])) {
            $selection = $matched->isNotEmpty() ? $matched : $products->take(3);
            $summary = $selection->map(fn ($product) => $product->stock > 0 ? "{$product->name} — მარაგში {$product->stock} ცალია" : "{$product->name} — ამოიწურა")->join(', ');

            return ['text' => $summary ?: 'რომელი პროდუქტის მარაგი გაინტერესებთ?', 'intent' => 'stock', 'confidence' => .97, 'handoff' => false, 'products' => $selection->values()];
        }
        if (Str::contains($text, ['ჰგავს', 'მირჩიე', 'ვეძებ', 'recommend', 'მსგავს'])) {
            preg_match('/(\d+(?:[.,]\d+)?)\s*(?:₾|ლარ|gel)/iu', $text, $budgetMatch);
            $budget = isset($budgetMatch[1]) ? (float) str_replace(',', '.', $budgetMatch[1]) : null;
            $selection = $products->where('stock', '>', 0)->when($budget !== null, fn ($items) => $items->filter(fn ($product) => (float) $product->price <= $budget))->take(3)->values();

            return ['text' => 'ეს ვარიანტები შევარჩიე მოთხოვნის, ბიუჯეტისა და რეალური ხელმისაწვდომობის მიხედვით. უფრო დრამატული გსურთ თუ მსუბუქი და სწრაფად წასაკითხი?', 'intent' => 'recommendation', 'confidence' => .90, 'handoff' => false, 'products' => $selection];
        }
        if (Str::contains($text, ['ფასი', 'ღირს', 'price'])) {
            $selection = $matched->isNotEmpty() ? $matched : $products->take(3);
            $summary = $selection->map(fn ($p) => "{$p->name} — {$p->price} ₾")->join(', ');

            return ['text' => $summary ? "რა თქმა უნდა: {$summary}. რომელი დაგაინტერესათ?" : 'რომელი პროდუქტის ფასი გაინტერესებთ?', 'intent' => 'price', 'confidence' => .96, 'handoff' => false, 'products' => $selection->values()];
        }

        $introduction = $agent->hasCustomAssistantName()
            ? "მე ვარ {$agent->assistantDisplayName()} — {$agent->business_name}-ის AI ასისტენტი."
            : "მე ვარ {$agent->business_name}-ის AI ასისტენტი.";

        return ['text' => "გამარჯობა! {$introduction} შემიძლია პროდუქტის შერჩევა, ფასისა და მარაგის შემოწმება, მიწოდების დაზუსტება ან ოპერატორთან დაკავშირება. რას ეძებთ?", 'intent' => 'discovery', 'confidence' => .82, 'handoff' => false, 'products' => []];
    }
}
