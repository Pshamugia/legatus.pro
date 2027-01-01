<?php

namespace App\Services;

use App\Jobs\SendAssistedOrderRequest;
use App\Models\Agent;
use App\Models\AssistedOrderRequest;
use App\Models\Conversation;
use App\Models\Message;
use App\Support\PrivacyRedactor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AssistedOrderService
{
    public function __construct(private AssistedOrderInterpreter $interpreter, private SalesToolbox $tools) {}

    public function respond(Agent $agent, Conversation $conversation, Message $customer, string $text): ?array
    {
        $recipient = data_get($agent->settings, 'order_intake_email');
        if (! data_get($agent->settings, 'order_intake_enabled', false)
            || ! filter_var($recipient, FILTER_VALIDATE_EMAIL)
            || ! in_array($conversation->channel, ['widget', 'web', 'facebook', 'instagram', 'whatsapp'], true)
            || data_get($agent->settings, 'assistant_mode') === 'platform_support') {
            return null;
        }
        $request = AssistedOrderRequest::where('conversation_id', $conversation->id)->where('agent_id', $agent->id)->first();
        if ($request && ! in_array($request->status, ['draft', 'awaiting_confirmation', 'cancelled', 'expired'], true)) {
            return null;
        }
        $payload = $request && $request->expires_at->isFuture() ? ($request->payload ?? []) : [];
        $ids = collect(data_get($conversation->context, 'last_catalog_product_ids', []))
            ->merge(collect($payload['items'] ?? [])->pluck('product_id'))->unique()->take(20);
        $products = $agent->customerProducts()->whereIn('id', $ids)->where('is_active', true)->get();
        $decision = $this->interpreter->interpret($agent, $conversation, $text, [
            'status' => $request?->status,
            'items' => $payload['items'] ?? [],
            'contact_fields_received' => array_keys($payload['contact'] ?? []),
        ], $products->map(fn ($p): array => ['id' => $p->id, 'name' => $p->name])->all());
        $ka = ($decision['language'] ?? null) === 'ka' || preg_match('/[\x{10A0}-\x{10FF}]/u', $text);
        if ($decision === null) {
            return $request ? $this->reply($ka ? 'შეკვეთის მოთხოვნის დამუშავება დროებით ვერ შევძელი. არაფერი გამიგზავნია; შეგიძლიათ მოგვიანებით სცადოთ ან ოპერატორს მიმართოთ.' : 'I could not process the request right now. Nothing was submitted; please try later or contact an operator.') : null;
        }
        $action = $decision['action'] ?? 'none';
        if ($action === 'none' || ! in_array($action, ['purchase', 'assist', 'update', 'confirm', 'cancel'], true)) {
            return null;
        }
        $evidence = $decision['evidence'] ?? null;
        if (! is_string($evidence) || trim($evidence) === '' || ! str_contains($text, $evidence)) {
            return $request ? $this->reply($ka ? 'მოთხოვნა არ გაგზავნილა. გსურთ მისი ოპერატორთან გადაცემა?' : 'The request has not been submitted. Would you like it forwarded to an operator?') : null;
        }

        $result = Cache::lock('assisted-order:'.$conversation->id, 60)->get(function () use ($agent, $conversation, $customer, $text, $recipient, $decision, $action, $evidence, $ka, $products): ?array {
            $conversation->refresh();
            if ($conversation->status === 'human'
                || (int) $conversation->messages()->where('role', 'customer')->max('id') !== (int) $customer->id) {
                return $this->reply('', true);
            }
            $request = AssistedOrderRequest::firstOrCreate(['conversation_id' => $conversation->id], [
                'agent_id' => $agent->id, 'status' => 'draft', 'expires_at' => now()->addDay(), 'payload' => [],
            ]);
            if (in_array($request->status, ['cancelled', 'expired'], true) && in_array($action, ['assist', 'purchase'], true)) {
                $request->update(['status' => 'draft', 'payload' => [], 'summary_hash' => null, 'expires_at' => now()->addDay()]);
            }
            if ((int) $request->agent_id !== (int) $agent->id || ! in_array($request->status, ['draft', 'awaiting_confirmation'], true)) {
                return $this->reply('', true);
            }
            if ($action === 'cancel') {
                $request->update(['status' => 'cancelled', 'payload' => null, 'summary_hash' => null]);
                return $this->reply($ka ? 'მოთხოვნა გაუქმებულია; ბიზნესთან არ გამიგზავნია.' : 'The request is cancelled and has not been submitted.');
            }
            $payload = $request->expires_at->isFuture() ? ($request->payload ?? []) : [];
            $oldPayload = $payload;
            $incoming = collect($decision['items'] ?? []);
            if ($incoming->isNotEmpty()) {
                if ($incoming->count() > 10 || $incoming->pluck('product_id')->unique()->count() !== $incoming->count()
                    || $incoming->contains(fn ($item): bool => ! is_array($item)
                        || ! $products->contains('id', $item['product_id'] ?? null)
                        || ! is_int($item['quantity'] ?? null) || $item['quantity'] < 1 || $item['quantity'] > 100)) {
                    return $this->reply($ka ? 'მოთხოვნის მომზადებამდე კონკრეტული პროდუქტი უნდა გადავამოწმო. რომელი პროდუქტის შეძენა გსურთ?' : 'Which product would you like to buy? I need to verify it before preparing a request.');
                }
                $payload['items'] = $incoming->map(fn ($item): array => ['product_id' => (int) $item['product_id'], 'quantity' => $item['quantity']])->all();
            }
            if ($action === 'purchase') {
                $selected = $products->whereIn('id', collect($payload['items'] ?? [])->pluck('product_id'));
                $links = $selected->map(fn ($p) => data_get($p->metadata, 'product_url'))
                    ->filter(fn ($url): bool => is_string($url) && filter_var($url, FILTER_VALIDATE_URL) && in_array(parse_url($url, PHP_URL_SCHEME), ['https', 'http'], true));
                $request->update(['payload' => $payload, 'status' => 'draft', 'summary_hash' => null, 'expires_at' => now()->addDay()]);
                if ($links->isEmpty()) {
                    return null; // The normal catalog flow must locate a verified product first.
                }
                return $this->reply(($ka ? 'შეძენა შეგიძლიათ პროდუქტის გვერდიდან: ' : 'You can purchase through the product page: ').$links->implode("\n"));
            }
            if (! ($payload['items'] ?? [])) {
                return $this->reply($ka ? 'რომელი პროდუქტის შეძენაში გჭირდებათ დახმარება?' : 'Which product would you like help purchasing?');
            }
            // Accept only literal values from this customer's current message.
            foreach (['name', 'phone', 'email', 'address'] as $field) {
                $value = $decision[$field] ?? null;
                if (! is_string($value) || trim($value) === '' || mb_strlen($value) > 500 || ! str_contains($text, $value)) {
                    continue;
                }
                if ($field === 'email' && ! filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    continue;
                }
                if ($field === 'phone' && (! preg_match('/^\+?[\d ()-]{9,25}$/', trim($value))
                    || strlen(preg_replace('/\D/', '', $value)) < 9 || strlen(preg_replace('/\D/', '', $value)) > 15)) {
                    continue;
                }
                if ($field === 'address' && mb_strlen(trim($value)) < 8) {
                    continue;
                }
                $payload['contact'][$field] = trim($value);
                $payload['contact_message_ids'][$field] = $customer->id;
                if (in_array($field, ['name', 'address'], true)) {
                    $customer->content = str_replace($value, '['.$field.' redacted]', $customer->content);
                    $customer->save();
                }
            }
            $payload['request_evidence'] ??= ['message_id' => $customer->id, 'text' => PrivacyRedactor::text($evidence)];
            $missing = array_diff(['name', 'phone', 'email', 'address'], array_keys($payload['contact'] ?? []));
            if ($missing) {
                $request->update(['payload' => $payload, 'status' => 'draft', 'summary_hash' => null, 'expires_at' => now()->addDay()]);
                $labels = $ka ? ['name' => 'სახელი და გვარი', 'phone' => 'საკონტაქტო ტელეფონი', 'email' => 'ელფოსტა', 'address' => 'ზუსტი მისამართი, ქალაქის ჩათვლით'] : array_combine(['name', 'phone', 'email', 'address'], ['full name', 'phone number', 'email', 'full delivery address including city']);
                return $this->reply(($ka ? 'შემიძლია მოთხოვნა ოპერატორს გადავცე ხელით გასაფორმებლად. მომწერეთ: ' : 'I can forward a request to the business for manual processing. Please provide: ')
                    .implode(', ', array_map(fn ($key) => $labels[$key], $missing))
                    .($ka ? '. გაგზავნამდე შეჯამებას გაჩვენებთ და თქვენს დასტურს დაველოდები.' : '. I will show a summary and wait for your confirmation before forwarding your details.'));
            }

            $verified = [];
            foreach ($payload['items'] as $item) {
                $stock = $this->tools->execute('check_stock', $item, $agent, $conversation);
                if (($stock['ok'] ?? false) !== true || ($stock['available'] ?? false) !== true || ! is_numeric($stock['price'] ?? null)
                    || ! is_finite((float) $stock['price']) || (float) $stock['price'] < 0) {
                    $request->update(['status' => 'draft', 'summary_hash' => null, 'payload' => $payload]);
                    return $this->reply($ka ? 'პროდუქტის მიმდინარე ფასისა და მოთხოვნილი რაოდენობის დადასტურება ვერ შევძელი. მოთხოვნა არ გაგზავნილა; საჭიროა ოპერატორის გადამოწმება.' : 'I could not verify the current price and requested quantity. Nothing was submitted; an operator needs to check it.');
                }
                $verified[] = $item + ['name' => $stock['name'], 'price' => number_format((float) $stock['price'], 2, '.', ''),
                    'url' => data_get($products->firstWhere('id', $item['product_id'])?->metadata, 'product_url')];
            }
            $payload['verified_items'] = $verified;
            $payload['currency'] = strtoupper((string) data_get($agent->organization?->settings, 'currency', 'GEL'));
            if (! preg_match('/^[A-Z]{3}$/', $payload['currency'])) {
                return $this->reply($ka ? 'ფასის ვალუტის გადამოწმებაა საჭირო. მოთხოვნა არ გაგზავნილა.' : 'The price currency needs verification. Nothing was submitted.');
            }
            $payload['recipient'] = $recipient;
            $changed = ($oldPayload['items'] ?? []) !== $payload['items']
                || ($oldPayload['contact'] ?? []) !== $payload['contact']
                || ($oldPayload['verified_items'] ?? []) !== $verified
                || ($oldPayload['currency'] ?? null) !== $payload['currency']
                || ($oldPayload['recipient'] ?? null) !== $recipient;
            $previousAssistant = $conversation->messages()->where('role', 'assistant')->where('id', '<', $customer->id)->latest('id')->first();
            $canConfirm = $action === 'confirm' && ! $changed && $request->status === 'awaiting_confirmation'
                && $request->expires_at->isFuture() && $previousAssistant
                && hash_equals((string) $request->summary_hash, hash('sha256', $previousAssistant->content));
            if ($canConfirm) {
                $submitted = DB::transaction(function () use ($request, $conversation, $customer, $payload, $evidence): bool {
                    $owner = Conversation::whereKey($conversation->id)->lockForUpdate()->firstOrFail();
                    $locked = AssistedOrderRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
                    if ($owner->status === 'human' || $locked->status !== 'awaiting_confirmation'
                        || (int) $owner->messages()->where('role', 'customer')->max('id') !== (int) $customer->id) {
                        return false;
                    }
                    $locked->update(['status' => 'queued', 'payload' => $payload + ['confirmation' => PrivacyRedactor::text($evidence)],
                        'confirmation_message_id' => $customer->id, 'confirmed_at' => now(), 'expires_at' => now()->addDays(90)]);
                    $owner->update(['status' => 'human', 'priority' => 'high', 'outcome' => 'assisted_order_request',
                        'handoff_reason' => 'Customer confirmed an assisted order request for manual processing.']);
                    SendAssistedOrderRequest::dispatch($locked->id)->afterCommit();
                    return true;
                });
                if (! $submitted) {
                    return $this->reply('', true);
                }
                return $this->reply($ka ? 'თქვენი დადასტურებული მოთხოვნა მიღებულია ოპერატორისთვის გადასაცემად. ეს ჯერ გაფორმებული შეკვეთა არ არის — ოპერატორი გადაამოწმებს მიწოდებას, საბოლოო ჯამსა და გადახდის პირობებს და დაგიკავშირდებათ.' : 'Your confirmed request has been recorded for the business. This is not yet a placed order. An operator will verify delivery, the final total and payment terms and contact you.', false, true);
            }
            $lines = collect($verified)->map(fn ($item) => $item['name'].' × '.$item['quantity'].' — '.number_format($item['price'] * $item['quantity'], 2).' '.$payload['currency']);
            $subtotal = collect($verified)->sum(fn ($item) => $item['price'] * $item['quantity']);
            $payload['revision'] = (int) ($payload['revision'] ?? 0) + 1;
            $summary = ($ka ? 'შეკვეთის მოთხოვნა' : 'Order request').' #'.$request->id.' / '.$payload['revision'].":\n".$lines->implode("\n")
                ."\n".($ka ? 'პროდუქტების ჯამი: ' : 'Product subtotal: ').number_format($subtotal, 2).' '.$payload['currency']
                .($ka ? "\nსახელი, ტელეფონი, ელფოსტა და მისამართი მიღებულია. მიწოდება, საბოლოო ჯამი და გადახდის პირობები ოპერატორთან დაზუსტდება.\nადასტურებთ ამ მოთხოვნისა და თქვენი საკონტაქტო მონაცემების ბიზნესთან გაგზავნას ხელით გასაფორმებლად?" : "\nName, phone, email and address received. Delivery, final total and payment terms will be confirmed by the operator.\nDo you authorize sending this request and your contact details to the business for manual processing?");
            $request->update(['payload' => $payload, 'status' => 'awaiting_confirmation', 'summary_hash' => hash('sha256', PrivacyRedactor::text($summary)), 'expires_at' => now()->addDay()]);
            return $this->reply($summary);
        });
        return $result === false ? $this->reply('', true) : $result;
    }

    private function reply(string $text, bool $silent = false, bool $handoff = false): array
    {
        return ['text' => $text, 'silent' => $silent, 'intent' => $handoff ? 'handoff' : 'conversation', 'confidence' => 1,
            'handoff' => $handoff, 'escalation_reason' => $handoff ? 'Customer-confirmed order request.' : null,
            'products' => [], 'sources' => [], 'tools_used' => ['assisted_order_request']];
    }
}
