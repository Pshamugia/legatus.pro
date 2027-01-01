<?php

namespace App\Jobs;

use App\Models\Conversation;
use App\Models\GmailAccount;
use App\Models\GmailEvent;
use App\Services\ConversationEngine;
use App\Services\GmailClient;
use App\Services\GmailMessageSafety;
use App\Support\PrivacyRedactor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class ProcessGmailThread implements ShouldQueue
{
    use Queueable;
    public int $tries = 1;
    public int $timeout = 180;
    public function __construct(public int $accountId, public string $threadId) { $this->onQueue('channels'); }

    public function handle(GmailClient $client, ConversationEngine $engine, GmailMessageSafety $safety): void
    {
        Cache::lock('gmail-thread:'.$this->accountId.':'.$this->threadId, 200)->get(function () use ($client, $engine, $safety): void {
            $account = GmailAccount::find($this->accountId);
            if (! $account || ! config('gmail.enabled') || ! $account->connection?->isActive()) { return; }
            $agent = $account->connection->agent;
            if (! $agent->is_active || (config('paddle.billing_enforced') && filled(config('paddle.client_token')) && ! $agent->organization->hasBillingAccess())) { return; }
            $event = null;
            try {
                $thread = $client->call($account, 'get_thread', ['threadId' => $this->threadId, 'messageFormat' => 'PLAIN_TEXT']);
                $messages = collect($thread['messages'] ?? [])->filter(fn ($m) => is_string($m['id'] ?? null));
                if ($messages->isEmpty()) { return; }
                $latest = $messages->last();
                $visitor = 'gmail:'.$account->id.':'.$this->threadId;
                $conversation = $agent->conversations()->firstOrCreate(['visitor_id' => $visitor, 'channel' => 'gmail'], [
                    'channel_connection_id' => $account->channel_connection_id, 'status' => 'ai', 'customer_name' => 'Gmail customer',
                    'context' => ['gmail_thread_id' => $this->threadId],
                ]);
                foreach ($messages as $mail) {
                    $received = \Carbon\Carbon::parse($mail['date'] ?? '1970-01-01');
                    if ($received->lt($account->enabled_at) || $received->lt(now()->subDays(30))) { continue; }
                    $row = $account->events()->firstOrCreate(['external_id' => $mail['id']], ['thread_id' => $this->threadId, 'conversation_id' => $conversation->id, 'status' => 'received']);
                    $sent = in_array('SENT', $mail['labelIds'] ?? [], true);
                    $ourReply = $account->events()->where('reply_id', $mail['id'])->exists()
                        || $account->calls()->where('tool', 'reply')->where('status', 'complete')->get()->contains(fn ($c) => data_get($c->payload, 'output.id') === $mail['id']);
                    if ($sent && ! $ourReply && $row->status === 'received') {
                        $conversation->messages()->create(['role' => 'human', 'content' => PrivacyRedactor::text(mb_substr($mail['plaintextBody'] ?? '[Gmail reply]', 0, 16000)), 'metadata' => ['gmail_message_id' => $mail['id']]]);
                        $conversation->update(['status' => 'human', 'handoff_reason' => 'A person replied in Gmail. AI remains paused until explicitly resumed.', 'last_message_at' => now()]);
                        $row->update(['status' => 'human']);
                    } elseif ($sent && $ourReply) { $row->update(['status' => 'sent']); }
                    elseif ($mail['id'] !== $latest['id'] && $row->status === 'received') {
                        $conversation->messages()->create(['role' => 'customer', 'content' => PrivacyRedactor::text(mb_substr($mail['plaintextBody'] ?? '[Email without text]', 0, 16000)), 'metadata' => ['gmail_message_id' => $mail['id']]]);
                        $row->update(['status' => 'history']);
                    }
                }
                $event = $account->events()->where('external_id', $latest['id'])->first();
                if (! $event || ! in_array($event->status, ['received', 'prepared'], true)) { return; }
                if ($conversation->fresh()->status === 'human') {
                    if ($event->status === 'received') {
                        $conversation->messages()->create(['role' => 'customer', 'content' => PrivacyRedactor::text(mb_substr($latest['plaintextBody'] ?? '[Email without text]', 0, 16000))]);
                    }
                    $event->update(['status' => 'suppressed']);
                    return;
                }
                if ($event->status === 'received') {
                    // RAW is supported only for body-only mail. Attachments are intentionally human-reviewed.
                    $raw = [];
                    if (empty($latest['attachmentIds']) && empty($latest['attachments'])) {
                        try {
                            $raw = $client->call($account, 'get_message', ['messageId' => $latest['id'], 'messageFormat' => 'RAW']);
                        } catch (\App\Services\GmailPaused $exception) {
                            $denied = $account->calls()->where('tool', 'get_message')->where('status', 'denied')->get()
                                ->contains(fn ($call) => data_get($call->payload, 'arguments.messageId') === $latest['id']);
                            if (! $denied) { throw $exception; }
                            // Unsupported RAW mail must remain visible for a human, not retry forever.
                        }
                    }
                    if (! $safety->allows($latest, $account->connection->external_account_name, $raw['raw'] ?? '')
                        || trim($latest['plaintextBody'] ?? '') === '' || $messages->count() > 100
                        || $account->events()->where('thread_id', $this->threadId)->where('status', 'sent')->where('created_at', '>', now()->subDay())->count() >= 10) {
                        $conversation->messages()->create(['role' => 'customer', 'content' => PrivacyRedactor::text(mb_substr($latest['plaintextBody'] ?? '[Email requiring review]', 0, 16000))]);
                        $conversation->update(['status' => 'human', 'handoff_reason' => 'Email requires manual review: automatic/list mail, attachments, unverified sender, group recipients or reply limit.', 'last_message_at' => now()]);
                        $event->update(['status' => 'suppressed']);
                        return;
                    }
                    $text = (! empty($latest['subject']) ? 'Email subject: '.mb_substr($latest['subject'], 0, 500)."\n\n" : '').$latest['plaintextBody'];
                    $response = $engine->handle($agent, $text, 'gmail', $visitor, \Ramsey\Uuid\Uuid::uuid5(\Ramsey\Uuid\Uuid::NAMESPACE_URL, 'gmail-'.$account->id.'-'.$latest['id'])->toString());
                    if (($response['silent'] ?? false) || trim($response['text'] ?? '') === '') {
                        $event->update(['status' => 'suppressed']); return;
                    }
                    $event->update(['status' => 'prepared', 'reply' => $response['text']]);
                }
                // Fresh provider check after model latency and again after any pending approval.
                $fresh = $client->call($account, 'get_thread', ['threadId' => $this->threadId, 'messageFormat' => 'METADATA_ONLY']);
                $newest = collect($fresh['messages'] ?? [])->last();
                if (($newest['id'] ?? null) !== $latest['id'] || $conversation->fresh()->status === 'human'
                    || ! $account->connection->fresh()?->isActive()) {
                    $event->update(['status' => 'suppressed']); return;
                }
                $body = preg_replace('/\[([^\]]+)\]\((https?:\/\/[^)]+)\)/u', '$1: $2', $event->reply);
                $body = str_replace('**', '', $body);
                $sent = $client->call($account, 'reply', ['messageId' => $latest['id'], 'body' => $body,
                    'replyAll' => false, 'to' => [$latest['sender']], 'includeSignature' => false]);
                $event->update(['status' => 'sent', 'reply_id' => $sent['id'], 'reply' => null]);
                $account->connection->update(['last_error' => null]);
            } catch (\Throwable) {
                // Provider exceptions may contain private mail; do not log or serialize them.
                $account->connection->update(['last_error' => 'Gmail processing needs attention. Review Google approvals and uncertain deliveries in Gmail settings.']);
            }
        });
    }
}
