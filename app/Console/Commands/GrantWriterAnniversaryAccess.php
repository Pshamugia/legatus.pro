<?php

namespace App\Console\Commands;

use App\Models\Agent;
use Illuminate\Console\Command;

class GrantWriterAnniversaryAccess extends Command
{
    protected $signature = 'legatus:writer-anniversary-access {agent : Agent ID} {--revoke : Remove access and disable the schedule}';

    protected $description = 'Grant or revoke the tenant-scoped Writer Anniversary feature';

    public function handle(): int
    {
        $agent = Agent::query()->findOrFail((int) $this->argument('agent'));
        $settings = (array) $agent->settings;
        data_set($settings, 'features.writer_anniversary', ! $this->option('revoke'));
        $agent->update(['settings' => $settings]);
        if ($this->option('revoke')) {
            $agent->writerAnniversarySchedule()->update(['enabled' => false]);
        }

        $this->info($this->option('revoke')
            ? "Writer Anniversary access revoked for agent {$agent->id}."
            : "Writer Anniversary access granted for agent {$agent->id}; the schedule remains off until enabled in the dashboard.");

        return self::SUCCESS;
    }
}
