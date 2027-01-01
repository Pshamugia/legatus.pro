<?php

namespace App\Http\Controllers;

use App\Models\ChannelConnection;
use App\Models\GmailAccount;
use App\Models\GmailCall;
use App\Services\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class GmailConnectionController extends Controller
{
    public function connect(Request $request, TenantContext $tenant)
    {
        $tenant->authorize(['owner', 'admin']);
        abort_unless(config('gmail.enabled') && config('gmail.client_id') && config('gmail.client_secret'), 503, 'Gmail is not configured by the platform operator yet.');
        $state = Str::random(64);
        $request->session()->put('gmail_oauth', ['state' => $state, 'agent' => $tenant->agent()->id, 'user' => $request->user()->id, 'expires' => time() + 600]);
        return redirect()->away('https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => config('gmail.client_id'), 'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code', 'scope' => implode(' ', config('gmail.scopes')),
            'state' => $state, 'access_type' => 'offline', 'prompt' => 'consent select_account',
        ]));
    }

    public function callback(Request $request, TenantContext $tenant)
    {
        $tenant->authorize(['owner', 'admin']);
        $oauth = $request->session()->pull('gmail_oauth');
        abort_unless(is_array($oauth) && hash_equals($oauth['state'], (string) $request->query('state'))
            && $oauth['agent'] === $tenant->agent()->id && $oauth['user'] === $request->user()->id && $oauth['expires'] > time(), 403);
        if ($request->filled('error')) { return to_route('channels.index')->with('channel_error', 'Gmail permission was cancelled.'); }
        try {
            $token = Http::asForm()->connectTimeout(3)->timeout(15)->post('https://oauth2.googleapis.com/token', [
                'client_id' => config('gmail.client_id'), 'client_secret' => config('gmail.client_secret'),
                'redirect_uri' => $this->redirectUri(), 'grant_type' => 'authorization_code', 'code' => (string) $request->query('code'),
            ])->throw()->json();
            if (! isset($token['access_token'], $token['refresh_token'])
                || array_diff(array_slice(config('gmail.scopes'), 2), explode(' ', $token['scope'] ?? ''))) {
                throw new \RuntimeException('Required Google permissions were not granted.');
            }
            $profile = Http::withToken($token['access_token'])->connectTimeout(3)->timeout(15)->get('https://openidconnect.googleapis.com/v1/userinfo')->throw()->json();
            if (empty($profile['sub']) || empty($profile['email_verified']) || ! filter_var($profile['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
                throw new \RuntimeException('Google identity is incomplete.');
            }
            DB::transaction(function () use ($tenant, $token, $profile): void {
                $agent = $tenant->agent();
                // Exactly one mailbox per business; a Google identity cannot belong to two tenants.
                if ($agent->channelConnections()->where('provider', 'gmail')->exists() || GmailAccount::where('google_subject', $profile['sub'])->exists()) {
                    throw new \RuntimeException('Mailbox is already connected.');
                }
                $connection = $agent->channelConnections()->create([
                    'provider' => 'gmail', 'external_account_id' => $profile['sub'], 'external_account_name' => $profile['email'],
                    'status' => 'active', 'connected_at' => now(), 'metadata' => [], 'access_token' => '',
                ]);
                GmailAccount::create(['channel_connection_id' => $connection->id, 'google_subject' => $profile['sub'],
                    'credentials' => ['access_token' => $token['access_token'], 'refresh_token' => $token['refresh_token'], 'expires_at' => time() + (int) ($token['expires_in'] ?? 3600)],
                    'enabled_at' => now()]);
            });
        } catch (\Throwable) {
            return to_route('channels.index')->with('channel_error', 'Gmail could not be connected. Grant read/send and offline access, and ensure this mailbox is not already connected. Existing channels were not changed.');
        }
        return to_route('channels.index')->with('channel_success', 'Gmail connected. Only new customer emails are eligible. Google may request additional approval before replying.');
    }

    public function manage(TenantContext $tenant)
    {
        $tenant->authorize(['owner', 'admin']);
        $account = GmailAccount::whereHas('connection', fn ($q) => $q->where('agent_id', $tenant->agent()->id))->first();
        return view('gmail', ['account' => $account, 'calls' => $account?->calls()->whereIn('status', ['approval', 'unknown', 'sending', 'denied'])->latest()->get() ?? collect()]);
    }

    public function approve(Request $request, GmailCall $call, TenantContext $tenant)
    {
        $tenant->authorize(['owner', 'admin']);
        abort_unless($call->account?->connection?->agent_id === $tenant->agent()->id, 404);
        Cache::lock('gmail-call:'.$call->gmail_account_id.':'.$call->call_key, 45)->block(3, function () use ($call, $request): void {
            $call->refresh();
            abort_unless($call->status === 'approval' && $call->updated_at->gt(now()->subDays(6)), 409);
            $payload = $call->payload;
            $choices = data_get($payload, 'challenge.inputRequests.approval_choice.params.requestedSchema.properties.approval_choice.enum', []);
            $choice = $request->validate(['choice' => ['required', 'string', \Illuminate\Validation\Rule::in($choices)]])['choice'];
            if ($choice === 'DENY_ONCE') {
                $call->update(['status' => 'denied']);
                return;
            }
            $payload['choice'] = $choice;
            $call->update(['payload' => $payload]);
        });
        return back()->with('success', 'Your decision was saved. The worker will recheck the conversation before continuing; this does not confirm delivery.');
    }

    public function disconnect(Request $request, GmailAccount $account, TenantContext $tenant)
    {
        $tenant->authorize(['owner', 'admin']);
        abort_unless($account->connection->agent_id === $tenant->agent()->id, 404);
        $request->validate(['confirm' => 'required|accepted']);
        $connection = $account->connection;
        $connection->update(['status' => 'disconnected']);
        // Local shutdown happens first. Revocation is best-effort; never expose Google's response.
        try { Http::asForm()->connectTimeout(3)->timeout(10)->post('https://oauth2.googleapis.com/revoke', ['token' => $account->credentials['refresh_token']]); } catch (\Throwable) {}
        DB::transaction(function () use ($account, $connection): void {
            app(\App\Services\GmailDataPurger::class)->purge($account, true);
            $account->delete();
            $connection->delete();
        });
        return to_route('channels.index')->with('channel_success', 'Gmail disconnected. Imported Gmail history and credentials were removed from Legatus.');
    }

    private function redirectUri(): string { return config('gmail.redirect_uri') ?: route('channels.gmail.callback'); }
}
