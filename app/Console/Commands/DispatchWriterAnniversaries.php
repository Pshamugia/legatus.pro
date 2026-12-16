<?php

namespace App\Console\Commands;

use App\Jobs\PrepareWriterAnniversary;
use App\Models\WriterAnniversarySchedule;
use Illuminate\Console\Command;

class DispatchWriterAnniversaries extends Command
{
    protected $signature = 'legatus:dispatch-writer-anniversaries';

    protected $description = 'Queue due Writer Anniversary research and publishing runs';

    public function handle(): int
    {
        $dispatched = 0;
        WriterAnniversarySchedule::query()->with('agent')->where('enabled', true)->each(function ($schedule) use (&$dispatched): void {
            if (! $schedule->agent?->writerAnniversaryAvailable()) {
                return;
            }
            $now = now($schedule->timezone);
            if ($now->format('H:i') < $schedule->posting_time
                || $schedule->posts()->whereDate('anniversary_date', $now->toDateString())->exists()
                || ($schedule->last_attempted_at && $schedule->last_attempted_at->gt(now()->subHour()))) {
                return;
            }
            $schedule->update(['last_attempted_at' => now()]);
            PrepareWriterAnniversary::dispatch($schedule->id, $now->toDateString())->onQueue('channels');
            $dispatched++;
        });

        $this->info("Queued {$dispatched} Writer Anniversary run(s).");

        return self::SUCCESS;
    }
}
