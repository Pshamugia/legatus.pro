<?php

namespace App\Services;

use App\Models\Agent;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Reservation;
use App\Support\PrivacyRedactor;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Channel-neutral conversation runtime.
 *
 * Website, Messenger, Instagram, and future transports must all enter here so
 * they share the same grounding, guardrails, handoff, and audit trail.
 */
class ConversationEngine
{
    public function __construct(
        private SalesAgentService $salesAgent,
        private ?ResponseReliabilityGuard $reliabilityGuard = null,
    ) {}

    public function handle(
        Agent $agent,
        string $text,
        string $channel,
        string $customerId,
        ?string $requestId = null,
        ?string $customerName = null,
        ?string $interactionIntent = null,
    ): array {
        $customerMessage = $requestId === null ? null : Message::query()
            ->where('role', 'customer')
            ->where('request_id', $requestId)
            ->whereHas('conversation', fn ($query) => $query
                ->where('agent_id', $agent->id)
                ->where('visitor_id', $customerId))
            ->with('conversation')
            ->latest('id')
            ->first();

        if ($customerMessage && ($replay = $this->replayResponse($customerMessage, $requestId))) {
            return $replay;
        }

        $conversation = $customerMessage?->conversation ?? $agent->conversations()
            ->where('visitor_id', $customerId)
            ->where('channel', $channel)
            ->whereIn('status', ['ai', 'open', 'human'])
            ->latest('id')
            ->first() ?? $agent->conversations()->create([
                'visitor_id' => $customerId,
                'status' => 'ai',
                'channel' => $channel,
                'customer_name' => $customerName ?: $this->defaultCustomerName($channel),
            ]);

        if (! $customerMessage) {
            try {
                $redactedText = PrivacyRedactor::text($text);
                $messageMetadata = [
                    'contact_evidence' => PrivacyRedactor::contactEvidence($text),
                ];
                if ($interactionIntent !== null) {
                    $messageMetadata['interaction_intent'] = $interactionIntent;
                }
                if ($redactedText !== $text) {
                    $messageMetadata['pii_redacted'] = true;
                }
                $customerMessage = $conversation->messages()->create([
                    'role' => 'customer',
                    'content' => $redactedText,
                    'request_id' => $requestId,
                    'metadata' => $messageMetadata,
                ]);
            } catch (UniqueConstraintViolationException $exception) {
                if ($requestId === null) {
                    throw $exception;
                }

                $customerMessage = $conversation->messages()
                    ->where('role', 'customer')
                    ->where('request_id', $requestId)
                    ->firstOrFail();

                if ($replay = $this->replayResponse($customerMessage, $requestId)) {
                    return $replay;
                }
            }
        }

        $context = is_array($conversation->context) ? $conversation->context : [];
        $automaticImageHandoff = $conversation->status === 'human'
            && blank($conversation->assigned_to)
            && data_get($context, 'automatic_handoff.type') === 'image_recognition'
            && (int) data_get($context, 'automatic_handoff.source_message_id') > 0
            && $customerMessage->id > (int) data_get($context, 'automatic_handoff.source_message_id')
            && ! $conversation->messages()
                ->where('role', 'human')
                ->where('id', '>', (int) data_get($context, 'automatic_handoff.source_message_id'))
                ->exists();
        $automaticMetaPause = $conversation->status === 'human'
            && $conversation->assigned_to === 'Meta inbox'
            && ! $conversation->messages()->where('role', 'human')->exists();
        if ($automaticMetaPause || $automaticImageHandoff) {
            if ($automaticImageHandoff) {
                unset($context['automatic_handoff']);
            }
            $conversation->update([
                'status' => 'ai',
                'assigned_to' => null,
                'priority' => 'normal',
                'intent' => null,
                'handoff_reason' => null,
                'handoff_summary' => null,
                'suggested_reply' => null,
                'outcome' => null,
                'resolved_at' => null,
                'context' => $context,
            ]);
        }

        if ($conversation->status === 'human') {
            $conversation->update(['last_message_at' => now()]);

            return $this->rememberResponse($customerMessage, $this->humanQueueResponse(
                $conversation,
                $customerMessage,
                $requestId,
            ));
        }

        $assistedReply = app(AssistedOrderService::class)->respond($agent, $conversation, $customerMessage, $text);
        $reply = $assistedReply ?? ($interactionIntent === null
            ? $this->salesAgent->reply($agent, $text, $conversation)
            : $this->salesAgent->reply($agent, $text, $conversation, $interactionIntent));
        $reply = ($this->reliabilityGuard ?? app(ResponseReliabilityGuard::class))
            ->enforce($agent, $conversation, $text, $reply);

        // The model call happens outside a database lock and can take several
        // seconds. An operator may open/take over the conversation meanwhile.
        // Human ownership always wins: discard the completed AI draft before
        // it is stored or dispatched by any channel.
        $conversation->refresh();
        if ($conversation->status === 'human' && ! ($reply['handoff'] ?? false)) {
            $conversation->update(['last_message_at' => now()]);

            return $this->rememberResponse($customerMessage, $this->humanQueueResponse(
                $conversation,
                $customerMessage,
                $requestId,
            ));
        }

        if (str_ends_with($channel, '_comment') && ($reply['handoff'] ?? false)) {
            // A public comment that needs human judgment must not create even
            // an internal assistant draft for the outbound dispatcher to see.
            $conversation->update([
                'status' => 'human',
                'intent' => 'handoff',
                'priority' => 'high',
                'handoff_reason' => $conversation->handoff_reason
                    ?: ($reply['escalation_reason'] ?? 'A public comment needs human review.'),
                'handoff_summary' => $conversation->handoff_summary
                    ?: 'Review the public comment and verified evidence before replying.',
                'last_message_at' => now(),
            ]);

            return $this->rememberResponse($customerMessage, $this->humanQueueResponse(
                $conversation,
                $customerMessage,
                $requestId,
            ));
        }

        if (($reply['handoff'] ?? false) && trim((string) ($reply['text'] ?? '')) === '') {
            // A channel-neutral silent handoff must not create an empty
            // assistant message that an outbound transport could dispatch.
            $conversation->update([
                'status' => 'human',
                'intent' => 'handoff',
                'priority' => 'high',
                'handoff_reason' => $conversation->handoff_reason
                    ?: ($reply['escalation_reason'] ?? 'The automated reply requires human review.'),
                'last_message_at' => now(),
            ]);

            return $this->rememberResponse($customerMessage, $this->humanQueueResponse(
                $conversation,
                $customerMessage,
                $requestId,
            ));
        }

        if (($reply['silent'] ?? false) === true) {
            $conversation->update(['intent' => 'conversation', 'last_message_at' => now()]);

            return $this->rememberResponse($customerMessage, $reply + [
                'customer_message_id' => $customerMessage->public_id,
                'cursor' => $customerMessage->id,
                'request_id' => $requestId,
                'conversation_id' => $conversation->id,
            ]);
        }

        $reply['text'] = PrivacyRedactor::text($reply['text']);
        $reply['products'] = $this->publicProducts($reply['products'] ?? [], $conversation);
        if ($reply['products'] !== []) {
            $context = is_array($conversation->context) ? $conversation->context : [];
            $shownIds = collect($reply['products'])->pluck('id')->map(fn ($id): int => (int) $id)->filter()->unique()->values();
            $context['last_catalog_product_ids'] = $shownIds->all();
            if (is_array(data_get($context, 'active_catalog_scope'))) {
                data_set($context, 'active_catalog_scope.shown_product_ids', collect(array_merge(
                    (array) data_get($context, 'active_catalog_scope.shown_product_ids', []),
                    $shownIds->all(),
                ))->map(fn ($id): int => (int) $id)->filter()->unique()->values()->all());
            }
            $conversation->context = $context;
            $conversation->save();
        }

        $reliabilityIssues = $reply['reliability_issues'] ?? [];
        $assistant = $conversation->messages()->create([
            'role' => 'assistant',
            'content' => $reply['text'],
            'confidence' => $reply['confidence'],
            'metadata' => [
                'intent' => $reply['intent'],
                'sources' => $reply['sources'] ?? [],
                'tools_used' => $reply['tools_used'] ?? [],
                'escalation_reason' => $reply['escalation_reason'] ?? null,
                'products' => $reply['products'],
                'handoff' => (bool) $reply['handoff'],
                'reliability_issues' => $reliabilityIssues,
                'request_id' => $requestId,
            ],
        ]);
        $conversation->update([
            'intent' => $reply['intent'],
            'status' => $reply['handoff'] ? 'human' : 'ai',
            'last_message_at' => now(),
        ]);

        unset($reply['reliability_issues']);

        return $this->rememberResponse($customerMessage, $reply + [
            'message_id' => $assistant->public_id,
            'customer_message_id' => $customerMessage->public_id,
            'cursor' => $assistant->id,
            'request_id' => $requestId,
            'conversation_id' => $conversation->id,
        ]);
    }

    private function humanQueueResponse(
        Conversation $conversation,
        Message $customerMessage,
        ?string $requestId,
    ): array {
        return [
            'text' => null,
            'intent' => 'handoff',
            'confidence' => 1,
            'handoff' => true,
            'escalation_reason' => $conversation->handoff_reason,
            'products' => [],
            'sources' => [],
            'tools_used' => ['human_queue'],
            'customer_message_id' => $customerMessage->public_id,
            'cursor' => $customerMessage->id,
            'request_id' => $requestId,
            'conversation_id' => $conversation->id,
        ];
    }

    private function replayResponse(Message $customerMessage, string $requestId): ?array
    {
        $snapshot = data_get($customerMessage->metadata, 'response_payload');
        if (is_array($snapshot)) {
            return array_replace($snapshot, ['request_id' => $requestId]);
        }

        $assistant = $customerMessage->conversation->messages()
            ->where('role', 'assistant')
            ->where('metadata->request_id', $requestId)
            ->latest('id')
            ->first();

        if (! $assistant) {
            return null;
        }

        $metadata = $assistant->metadata ?? [];

        return $this->rememberResponse($customerMessage, [
            'text' => $assistant->content,
            'intent' => $metadata['intent'] ?? $customerMessage->conversation->intent ?? 'answer',
            'confidence' => $assistant->confidence,
            'handoff' => (bool) ($metadata['handoff'] ?? false),
            'escalation_reason' => $metadata['escalation_reason'] ?? null,
            'products' => $metadata['products'] ?? [],
            'sources' => $metadata['sources'] ?? [],
            'tools_used' => $metadata['tools_used'] ?? [],
            'message_id' => $assistant->public_id,
            'customer_message_id' => $customerMessage->public_id,
            'cursor' => $assistant->id,
            'request_id' => $requestId,
            'conversation_id' => $customerMessage->conversation_id,
        ]);
    }

    private function rememberResponse(Message $customerMessage, array $payload): array
    {
        $customerMessage->update([
            'metadata' => array_merge($customerMessage->metadata ?? [], [
                'response_payload' => $payload,
            ]),
        ]);

        return $payload;
    }

    private function publicProducts(iterable $products, Conversation $conversation): array
    {
        $products = collect($products)->values();
        $ids = $products->pluck('id')->filter()->map(fn ($id) => (int) $id)->unique();
        $heldByOthers = Reservation::query()
            ->whereIn('product_id', $ids)
            ->where('conversation_id', '!=', $conversation->id)
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->selectRaw('product_id, SUM(quantity) as held_quantity')
            ->groupBy('product_id')
            ->pluck('held_quantity', 'product_id');

        return $products->map(function ($product) use ($heldByOthers): array {
            $id = (int) data_get($product, 'id');
            $stock = max(0, (int) data_get($product, 'stock', 0) - (int) ($heldByOthers[$id] ?? 0));
            $url = data_get($product, 'url')
                ?: data_get($product, 'metadata.product_url')
                ?: data_get($product, 'metadata.url');
            return [
                'id' => $id,
                'name' => data_get($product, 'name'),
                'price' => (float) data_get($product, 'price', 0),
                'stock' => $stock,
                'image' => data_get($product, 'image'),
                'url' => $url,
                'original_price' => ($original = data_get($product, 'metadata.original_price')) !== null ? (float) $original : null,
                'discount_percent' => ($discount = data_get($product, 'metadata.discount_percent')) !== null ? (float) $discount : null,
            ];
        })->values()->all();
    }

    private function defaultCustomerName(string $channel): string
    {
        return match ($channel) {
            'facebook' => 'Facebook customer',
            'instagram' => 'Instagram customer',
            'widget' => 'Website visitor',
            default => 'Website visitor',
        };
    }
}
