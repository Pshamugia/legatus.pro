<?php

namespace App\Jobs;

use App\Models\GmailAccount;
use App\Services\GmailClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class SyncGmailMailbox implements ShouldQueue
{
    use Queueable;
    public int $tries = 1;
    public int $timeout = 90;
    public function __construct(public int $accountId) { $this->onQueue('channels'); }
    public function handle(GmailClient $client): void
    {
        Cache::lock('gmail-sync:'.$this->accountId, 100)->get(function () use ($client): void {
            $account = GmailAccount::find($this->accountId);
            if (! $account || ! $account->connection?->isActive() || ! config('gmail.enabled')) { return; }
            try {
                $cursor = $account->cursor ?? ['after' => $account->enabled_at->format('Y/m/d')];
                $args = ['query' => 'after:'.$cursor['after'].' -in:trash -in:spam', 'pageSize' => 20, 'view' => 'THREAD_VIEW_SUMMARY'];
                if (! empty($cursor['page'])) { $args['pageToken'] = $cursor['page']; }
                $result = $client->call($account, 'search_threads', $args);
                foreach ($result['threads'] ?? [] as $thread) {
                    $latestId = data_get($thread, 'messages.0.id');
                    if ($latestId && $account->events()->where('external_id', $latestId)->whereIn('status', ['sent', 'human', 'suppressed', 'history'])->exists()) { continue; }
                    if (is_string($thread['id'] ?? null)) { ProcessGmailThread::dispatch($account->id, $thread['id']); }
                }
                $cursor['page'] = $result['nextPageToken'] ?? null;
                // Keep an overlapping day once a complete paginated pass finishes.
                if (! $cursor['page']) { $cursor['after'] = now()->subDay()->max($account->enabled_at)->format('Y/m/d'); }
                $account->update(['cursor' => $cursor]);
                $account->connection->update(['last_webhook_at' => now(), 'last_error' => null]);
            } catch (\Throwable) {
                $account->connection->update(['last_error' => 'Gmail sync is waiting for Google approval or connection recovery. Open Gmail settings.']);
            }
        });
    }
}
