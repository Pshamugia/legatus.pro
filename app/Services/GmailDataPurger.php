<?php

namespace App\Services;

use App\Models\AgentRun;
use App\Models\GmailAccount;
use App\Models\Lead;
use Illuminate\Support\Facades\DB;

class GmailDataPurger
{
    public function purge(GmailAccount $account, bool $all = false): void
    {
        DB::transaction(function () use ($account, $all): void {
            $conversations = $account->connection->conversations()->where('channel', 'gmail');
            if (! $all) { $conversations->where('updated_at', '<', now()->subDays(30)); }
            $ids = $conversations->pluck('id');
            AgentRun::whereIn('conversation_id', $ids)->delete();
            Lead::whereIn('conversation_id', $ids)->delete();
            if (! $all) {
                // Retention must never silently resume a thread taken over by a person.
                foreach ((clone $conversations)->where('status', 'human')->get() as $conversation) {
                    $conversation->messages()->delete();
                    $conversation->update(['context' => null, 'customer_name' => 'Gmail customer',
                        'handoff_reason' => 'Human takeover remains active after history cleanup.']);
                }
                $conversations->where('status', '!=', 'human');
            }
            $conversations->delete();
            $calls = $account->calls();
            if (! $all) { $calls->where('created_at', '<', now()->subDays(30)); }
            $calls->delete();
        });
    }
}
