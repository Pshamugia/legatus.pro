<?php

namespace App\Console\Commands;

use App\Jobs\SendAssistedOrderRequest;
use App\Models\Agent;
use App\Models\AssistedOrderRequest;
use Illuminate\Console\Command;

class ManageAssistedOrders extends Command
{
    protected $signature = 'legatus:order-intake {agent? : Exact agent ID or slug} {--enable} {--disable} {--email=} {--use-owner-email} {--dispatch}';
    protected $description = 'Configure tenant order-request email intake, dispatch pending requests, and purge expired contact data';

    public function handle(): int
    {
        if ($this->option('dispatch')) {
            AssistedOrderRequest::where('expires_at', '<=', now())->whereNotNull('payload')->update(['payload' => null, 'status' => 'expired', 'summary_hash' => null]);
            AssistedOrderRequest::where('status', 'sending')->where('updated_at', '<', now()->subMinutes(10))->update(['status' => 'unknown']);
            AssistedOrderRequest::where('status', 'queued')->where('expires_at', '>', now())->eachById(fn ($request) => SendAssistedOrderRequest::dispatch($request->id));
            return self::SUCCESS;
        }
        $identifier = (string) $this->argument('agent');
        $agent = ctype_digit($identifier) ? Agent::find($identifier) : Agent::where('slug', $identifier)->first();
        if (! $agent || $identifier === '') {
            $this->error('Specify an existing agent ID or exact slug.');
            return self::FAILURE;
        }
        if ($this->option('disable')) {
            $agent->update(['settings' => array_merge($agent->settings ?? [], ['order_intake_enabled' => false])]);
            $this->info('Order intake disabled for agent #'.$agent->id.'. Already confirmed requests remain queued.');
            return self::SUCCESS;
        }
        $email = $this->option('email');
        if ($this->option('use-owner-email')) {
            $owners = $agent->organization->users()->wherePivot('role', 'owner')->get();
            if ($owners->count() !== 1) {
                $this->error('Exactly one business owner is required; otherwise specify --email explicitly.');
                return self::FAILURE;
            }
            $email = $owners->first()->email;
        }
        $email = $email ?: data_get($agent->settings, 'order_intake_email');
        if (! $this->option('enable') || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Use --enable with --email or --use-owner-email. No setting changed.');
            return self::FAILURE;
        }
        $agent->update(['settings' => array_merge($agent->settings ?? [], ['order_intake_enabled' => true, 'order_intake_email' => $email])]);
        $this->info('Order-request email intake enabled for agent #'.$agent->id.'. Website orders are not created automatically.');
        return self::SUCCESS;
    }
}
