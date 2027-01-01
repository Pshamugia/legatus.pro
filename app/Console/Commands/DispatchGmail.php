<?php

namespace App\Console\Commands;

use App\Jobs\ProcessGmailThread;
use App\Jobs\SyncGmailMailbox;
use App\Models\GmailAccount;
use Illuminate\Console\Command;

class DispatchGmail extends Command
{
    protected $signature = 'legatus:sync-gmail';
    protected $description = 'Poll connected Gmail mailboxes and resume pending approved conversations';
    public function handle(): int
    {
        GmailAccount::eachById(fn ($account) => app(\App\Services\GmailDataPurger::class)->purge($account));
        if (! config('gmail.enabled')) { return self::SUCCESS; }
        GmailAccount::whereHas('connection', fn ($q) => $q->where('status', 'active'))->eachById(function ($account): void {
            SyncGmailMailbox::dispatch($account->id);
            $threads = $account->events()->whereIn('status', ['received', 'prepared'])->where('created_at', '>', now()->subDays(6))->pluck('thread_id');
            foreach ($account->calls()->whereIn('status', ['ready', 'approval'])->where('created_at', '>', now()->subDays(6))->get() as $call) {
                if ($thread = data_get($call->payload, 'arguments.threadId')) { $threads->push($thread); }
            }
            foreach ($threads->unique() as $thread) { ProcessGmailThread::dispatch($account->id, $thread); }
        });
        return self::SUCCESS;
    }
}
