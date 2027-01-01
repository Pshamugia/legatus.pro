<?php

namespace App\Jobs;

use App\Models\AssistedOrderRequest;
use App\Models\Conversation;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class SendAssistedOrderRequest implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 60;

    public function __construct(public int $requestId)
    {
        $this->onQueue('channels');
    }

    public function handle(): void
    {
        $request = DB::transaction(function (): ?AssistedOrderRequest {
            $record = AssistedOrderRequest::whereKey($this->requestId)->lockForUpdate()->first();
            if (! $record || $record->status !== 'queued' || ! $record->confirmed_at || $record->expires_at->isPast()) {
                return null;
            }
            $record->update(['status' => 'sending']);
            return $record;
        });
        if (! $request) {
            return;
        }
        try {
            $conversation = Conversation::whereKey($request->conversation_id)->where('agent_id', $request->agent_id)->firstOrFail();
            $confirmation = $conversation->messages()->whereKey($request->confirmation_message_id)->where('role', 'customer')->firstOrFail();
            $payload = $request->payload;
            $recipient = $payload['recipient'] ?? null;
            if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
                throw new \RuntimeException('Missing order request recipient.');
            }
            $body = "Customer-confirmed request #{$request->id} — MANUAL PROCESSING REQUIRED\n"
                ."This is not a website order. No inventory has been reserved and no payment has been collected. Verify delivery, total and payment terms with the customer.\n\n";
            foreach ($payload['verified_items'] as $item) {
                $body .= $item['name'].' × '.$item['quantity'].' — '.number_format($item['price'] * $item['quantity'], 2).' '.$payload['currency']."\n".($item['url'] ?? '')."\n";
            }
            foreach ($payload['contact'] as $field => $value) {
                $body .= ucfirst($field).': '.$value."\n";
            }
            $body .= "\nChannel: {$conversation->channel}\nCustomer display name: {$conversation->customer_name}\n"
                ."Channel-scoped customer identifier (not a public profile URL): {$conversation->visitor_id}\n"
                .'Review original conversation: '.route('inbox.index', ['conversation' => $conversation->id])."\n"
                .'Initial customer request excerpt: '.data_get($payload, 'request_evidence.text', '')."\n"
                .'Initial request message ID: '.data_get($payload, 'request_evidence.message_id', '')."\n"
                ."Confirmation message ID: {$confirmation->id}\nCustomer confirmation: {$confirmation->content}\n"
                .'Contact source message IDs: '.json_encode($payload['contact_message_ids'])."\n";
            Mail::raw($body, function ($mail) use ($recipient, $request): void {
                $mail->to($recipient)->subject('Confirmed order request #'.$request->id.' — manual processing');
            });
            $request->update(['status' => 'sent', 'sent_at' => now()]);
        } catch (\Throwable) {
            // SMTP may have accepted the email before the connection failed.
            // Never automatically resend an ambiguous delivery into a duplicate.
            $request->update(['status' => 'unknown']);
            Conversation::whereKey($request->conversation_id)->where('agent_id', $request->agent_id)
                ->update(['status' => 'human', 'priority' => 'high', 'handoff_reason' => 'Order request email delivery is unconfirmed. Review the request before retrying.']);
        }
    }
}
