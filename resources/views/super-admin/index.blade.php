<!doctype html>
<html lang="ka">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Super Admin · Legatus</title>
    <link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@600;700;800&display=swap" rel="stylesheet">
    <style>
        :root{--ink:#13231e;--green:#153c30;--muted:#697872;--line:#e1e8e3;--lime:#d9ff72;--bg:#f4f7f3}*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font-family:'DM Sans',sans-serif}.shell{max-width:1700px;margin:auto;padding:28px}.top{display:flex;align-items:center;gap:18px;margin-bottom:26px}.brand{display:flex;align-items:center;gap:10px;font:800 19px Manrope}.mark{display:grid;place-items:center;width:38px;height:38px;border-radius:12px;background:var(--green);color:var(--lime)}.top h1{margin:0;font:800 28px Manrope}.top p{margin:3px 0;color:var(--muted);font-size:12px}.actions{margin-left:auto;display:flex;gap:9px}.btn{display:inline-flex;align-items:center;border:1px solid var(--line);border-radius:11px;background:#fff;padding:10px 13px;color:var(--ink);font-weight:700;text-decoration:none;cursor:pointer}.metrics{display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:13px;margin-bottom:18px}.metric,.panel{background:#fff;border:1px solid var(--line);border-radius:17px}.metric{padding:18px}.metric span{display:block;color:var(--muted);font-size:11px}.metric strong{display:block;margin-top:8px;font:800 27px Manrope}.metric small{display:block;margin-top:5px;color:var(--muted);font-size:9px}.notice{padding:12px 16px;margin-bottom:14px;border-radius:12px;background:#e8f7df;color:#367048;font-weight:700}.cost-note{padding:11px 16px;border-bottom:1px solid var(--line);background:#fafcf9;color:var(--muted);font-size:11px}.panel{overflow:hidden}.toolbar{display:flex;align-items:center;gap:14px;padding:17px;border-bottom:1px solid var(--line)}.toolbar h2{margin:0;font:700 17px Manrope}.env{padding:5px 9px;border-radius:99px;background:#edf4ef;color:#46675b;font-size:10px;font-weight:800;text-transform:uppercase}.search{margin-left:auto;display:flex;gap:7px}.search input{width:270px;border:1px solid var(--line);border-radius:10px;padding:10px 12px;font:inherit}.search button,.grant-form button{border:0;border-radius:9px;background:var(--green);color:white;padding:9px 12px;font-weight:700;cursor:pointer}.table-wrap{overflow:auto}table{width:100%;border-collapse:collapse;min-width:1600px}th,td{padding:14px 15px;border-bottom:1px solid #edf1ee;text-align:left;vertical-align:top}th{background:#fafcf9;color:var(--muted);font-size:10px;text-transform:uppercase;letter-spacing:.05em}td{font-size:12px}.business strong,.owner strong{display:block;font-size:13px}.business small,.owner small,.subtext{display:block;margin-top:4px;color:var(--muted);font-size:10px}.badge{display:inline-flex;align-items:center;padding:6px 9px;border-radius:99px;font-size:10px;font-weight:800}.active,.complimentary,.cost-ok{background:#e8f7df;color:#367048}.trialing{background:#eef4ff;color:#40638d}.attention,.cost-high{background:#fff0e9;color:#994c34}.cost-warning{background:#fff7dc;color:#8a6816}.none{background:#edf0ee;color:#69756f}.package,.cost-value{font-weight:800}.cost-bar{width:120px;height:5px;margin-top:7px;border-radius:99px;background:#edf0ee;overflow:hidden}.cost-bar span{display:block;height:100%;background:#70b58b}.cost-bar.warning span{background:#e4b73c}.cost-bar.high span{background:#d16b4e}.grant-form{display:grid;grid-template-columns:120px 165px auto;gap:6px}.grant-form select,.grant-form input{min-width:0;border:1px solid var(--line);border-radius:8px;padding:8px;font:inherit}.revoke{margin-top:7px;border:0;background:transparent;color:#a14b35;font-size:10px;font-weight:800;cursor:pointer;padding:0}.pagination{padding:15px}.empty{padding:55px;text-align:center;color:var(--muted)}@media(max-width:900px){.metrics{grid-template-columns:repeat(2,1fr)}.shell{padding:16px}.top{align-items:flex-start;flex-wrap:wrap}.actions{margin-left:0}.search{margin-left:0;width:100%}.search input{width:100%}}
        .system-health{display:flex;align-items:flex-start;justify-content:space-between;gap:18px;padding:18px;margin-bottom:18px;border:1px solid #cfe4d5;border-radius:17px;background:#f5fbf5}.system-health.failed{border-color:#efc5b8;background:#fff5f1}.system-health h2{margin:0 0 5px;font:800 18px Manrope}.system-health p{margin:0;color:var(--muted);font-size:11px}.system-health .badge{flex:0 0 auto}.health-panel{margin-bottom:18px}.health-summary{display:flex;justify-content:space-between;gap:18px;align-items:flex-start;padding:18px;border-bottom:1px solid var(--line)}.health-summary h2{margin:0 0 5px;font:800 20px Manrope}.health-summary p{margin:0;color:var(--muted);font-size:11px}.incident{display:grid;grid-template-columns:110px minmax(220px,1fr) 170px;gap:14px;align-items:start;padding:14px 18px;border-bottom:1px solid #edf1ee}.incident:last-child{border-bottom:0}.incident strong{display:block}.incident p{margin:4px 0 0;color:var(--muted);font-size:11px}.incident time{color:var(--muted);font-size:10px;text-align:right}.incident-action{display:inline-flex;margin-top:9px;color:var(--green);font-size:11px;font-weight:800}.severity-critical{background:#ffe5dc;color:#943d26}.severity-error{background:#fff0e9;color:#994c34}.severity-warning{background:#fff7dc;color:#8a6816}.resolved{background:#e8f7df;color:#367048}@media(max-width:700px){.incident{grid-template-columns:1fr}.incident time{text-align:left}}
        .runway-alert{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:15px 18px;margin-bottom:18px;border:1px solid #ecd391;border-radius:14px;background:#fff8e5}.runway-alert.critical{border-color:#efb9aa;background:#fff0ec}.runway-alert strong{display:block;font-size:14px}.runway-alert p{margin:5px 0 0;color:#665d50;font-size:12px}.runway-alert a{white-space:nowrap;color:var(--green);font-size:12px;font-weight:800}@media(max-width:700px){.runway-alert{align-items:flex-start;flex-direction:column}}
        .ai-spend-metric{grid-column:span 2}.ai-history{margin-top:14px;border-top:1px solid var(--line);padding-top:11px}.ai-history summary{width:max-content;max-width:100%;color:var(--green);font-size:11px;font-weight:800;cursor:pointer}.ai-history summary:focus-visible{outline:2px solid var(--green);outline-offset:3px}.ai-history-list{margin-top:10px;max-height:280px;overflow:auto}.ai-history-row{display:flex;justify-content:space-between;gap:12px;padding:7px 0;border-top:1px solid #edf1ee;font-size:11px}.ai-history-row b{font-variant-numeric:tabular-nums}.ai-history-note{margin:8px 0 0;color:var(--muted);font-size:10px}@media(max-width:600px){.ai-spend-metric{grid-column:span 2}}
    </style>
</head>
<body><main class="shell">
    <header class="top"><div class="brand"><span class="mark">L</span>Legatus</div><div><h1>Super Admin</h1><p>Businesses, plans, and payment status</p></div><div class="actions"><a class="btn" href="{{ route('super-admin.support-conversations') }}">Support conversations</a><a class="btn" href="{{ route('onboarding') }}">Workspace →</a><form method="post" action="{{ route('logout') }}">@csrf<button class="btn">Log out</button></form></div></header>
    @if(session('status'))<div class="notice">{{ session('status') }}</div>@endif
    @if($runway['health'] !== 'healthy')
        <section class="runway-alert {{ $runway['health'] === 'critical' ? 'critical' : '' }}" role="alert">
            <div>
                <strong>@if($runway['health'] === 'critical')Runway cannot generate any Reel @elseif($runway['health'] === 'warning')Runway credits are running low @else Runway balance cannot be verified @endif</strong>
                <p>@if($runway['status'] === 'available'){{ number_format($runway['credits']) }} credits remain; the minimum target for a 15-second Reel and outstanding business credits is {{ number_format($runway['backing_required']) }}. Add credits in the Legatus Runway Dev project, not in a business's Reel credit checkout. @else Check the Legatus Runway Dev API project and its connection before accepting new Reel requests. @endif</p>
            </div>
            <a href="https://dev.runway.com" target="_blank" rel="noopener noreferrer">Open Runway Dev ↗</a>
        </section>
    @endif
    <section class="panel health-panel">
        <div class="health-summary"><div><h2>System Health & Alerts</h2><p>AI reliability, queues, scheduler, Meta publishing, catalog sync, Runway capacity, and OpenAI credit. Alerts go only to {{ $platformHealth['notification_email'] ?: 'the configured super-admin email' }}.</p></div><span class="badge {{ $platformHealth['healthy'] ? 'active' : 'attention' }}">{{ $platformHealth['healthy'] ? 'All monitored systems healthy' : $platformHealth['open'].' open · '.$platformHealth['critical'].' critical' }}</span></div>
        @forelse($openHealthIncidents as $incident)
            <div class="incident"><span class="badge severity-{{ $incident->severity }}">{{ strtoupper($incident->severity) }} · {{ str_replace('_', ' ', $incident->category) }}</span><div><strong>{{ $incident->title }}</strong><p>{{ $incident->summary }}</p>@if($incident->incident_key === 'openai.credit_exhausted')<a class="incident-action" href="{{ config('legatus.openai_billing_url') }}" target="_blank" rel="noopener noreferrer">Add OpenAI credits ↗</a>@endif</div><time>Detected {{ $incident->first_detected_at?->diffForHumans() }}<br>Last seen {{ $incident->last_detected_at?->diffForHumans() }}</time></div>
        @empty
            <div class="incident"><span class="badge active">HEALTHY</span><div><strong>No open platform incidents</strong><p>Unchanged checks stay quiet; a new incident triggers an email.</p></div><time>Monitoring active</time></div>
        @endforelse
        @if($resolvedHealthIncidents->isNotEmpty())
            @foreach($resolvedHealthIncidents as $incident)
                <div class="incident"><span class="badge resolved">RESOLVED</span><div><strong>{{ $incident->title }}</strong><p>{{ str_replace('_', ' ', $incident->category) }}</p></div><time>{{ $incident->resolved_at?->diffForHumans() }}</time></div>
            @endforeach
        @endif
    </section>
    @foreach($reliabilityStatuses as $mode => $reliabilityStatus)
        @php
            $failedReliabilityChecks = collect($reliabilityStatus['checks'] ?? [])->where('passed', false)->pluck('name');
        @endphp
        <section class="system-health {{ ($reliabilityStatus['healthy'] ?? false) ? '' : 'failed' }}">
            <div><h2>Platform system health · {{ $mode === 'live' ? 'Live AI' : 'Response contract' }}</h2><p>Last reliability check: {{ $reliabilityStatus['checked_at'] ?? 'unknown time' }}@if($failedReliabilityChecks->isNotEmpty()) · Failed: {{ $failedReliabilityChecks->join(', ') }}@endif</p></div>
            <span class="badge {{ ($reliabilityStatus['healthy'] ?? false) ? 'active' : 'attention' }}">{{ ($reliabilityStatus['healthy'] ?? false) ? 'Healthy' : 'Needs attention' }}</span>
        </section>
    @endforeach
    <section class="metrics">
        <div class="metric"><span>Total businesses</span><strong>{{ number_format($metrics['businesses']) }}</strong></div>
        <div class="metric"><span>New this month</span><strong>{{ number_format($metrics['new_this_month']) }}</strong></div>
        <div class="metric"><span>Active</span><strong>{{ number_format($metrics['active']) }}</strong></div>
        <div class="metric"><span>Trialing</span><strong>{{ number_format($metrics['trialing']) }}</strong></div>
        <div class="metric"><span>Complimentary access</span><strong>{{ number_format($metrics['complimentary']) }}</strong></div>
        <div class="metric"><span>Needs attention</span><strong>{{ number_format($metrics['attention']) }}</strong></div>
        <div class="metric ai-spend-metric"><span>Estimated AI spend · current month (OpenAI API model cost)</span><strong>${{ number_format($metrics['ai_month_usd'], 4) }}</strong><small>Local estimate from recorded Responses API tokens — not the OpenAI credit balance</small>
            <details class="ai-history"><summary>Previous 12 months</summary><div class="ai-history-list">
                @foreach($aiMonthlyHistory as $month)
                    <div class="ai-history-row"><span>{{ $month['label'] }}</span><b>${{ number_format($month['usd'], 4) }}@if($month['unpriced_models'] !== []) * @endif</b></div>
                @endforeach
            </div><p class="ai-history-note">Estimated from recorded chat-model usage only. * Some models have no configured price.</p></details>
        </div>
        <div class="metric"><span>Estimated AI spend · today</span><strong>${{ number_format($metrics['ai_today_usd'], 4) }}</strong><small>Since 00:00 {{ config('app.timezone') }}</small></div>
        <div class="metric"><span>Sol fallback turns · month</span><strong>{{ number_format($metrics['ai_sol_fallbacks']) }}</strong><small>Luna recovered by Sol</small></div>
        <div class="metric">
            <span>Runway balance</span>
            @if($runway['status'] === 'available')
                <strong>{{ number_format($runway['credits']) }}</strong><small>${{ number_format($runway['usd'], 2) }} · checked {{ $runway['checked_at']->timezone(config('app.timezone'))->format('H:i') }}</small>
            @elseif($runway['status'] === 'not_configured')
                <strong>Not configured</strong><small>Add the Runway API key in production</small>
            @else
                <strong>Unavailable</strong><small>Runway could not be reached; refresh later</small>
            @endif
        </div>
        <div class="metric"><span>Runway Reel capacity</span><strong>{{ $runway['product_reels'] === null ? '—' : number_format($runway['product_reels']) }}</strong><small>Estimated 5-second multi-shot Reels</small></div>
        <div class="metric"><span>Business Reel credits</span><strong>{{ number_format($metrics['business_reel_credits']) }}</strong><small>Purchased and currently unused</small></div>
    </section>
    <section class="panel"><div class="toolbar"><h2>Registered businesses</h2><span class="env">{{ $environment }}</span><form class="search" method="get"><input name="search" value="{{ $search }}" placeholder="Business, owner, or email"><button>Search</button></form></div>
        <div class="cost-note"><strong>These figures are not a package or credit balance.</strong> They are local estimates from recorded chat-model tokens. They exclude embeddings, moderation, direct API tests, and unrecorded failed requests. The ${{ number_format((float) config('openai_costs.monthly_target_usd', 5), 2) }} target is only an internal alert threshold; verify the actual prepaid balance in OpenAI Billing. No business is automatically blocked by this dashboard.</div>
        <div class="table-wrap"><table><thead><tr><th>Business</th><th>Owner</th><th>Registered</th><th>Plan</th><th>Status</th><th>AI usage</th><th>Complimentary access</th><th>Trial period</th><th>Payment due</th><th>Paddle</th></tr></thead><tbody>
        @forelse($organizations as $organization)
            @php
                $owner = $organization->users->first(fn($user) => $user->pivot->role === 'owner') ?? $organization->users->first();
                $subscription = $organization->paddleSubscriptions->first();
                $grant = $organization->billingAccessGrants->first();
                $priceId = $subscription?->paddle_price_id;
                $package = !$subscription ? 'Not selected' : match($priceId) {
                    config('paddle.prices.monthly') => '$30 / month', config('paddle.prices.six_months') => '$162 / 6 months',
                    config('paddle.prices.yearly') => '$288 / year', default => 'Unknown price',
                };
                $expired = $subscription && (!in_array($subscription->status, ['active','trialing'], true)
                    || ($subscription->status === 'active' && $subscription->current_period_ends_at?->isPast())
                    || ($subscription->status === 'trialing' && $subscription->trial_ends_at?->isPast()));
                $badge = !$subscription ? 'none' : ($expired ? 'attention' : $subscription->status);
                $statusLabel = !$subscription ? 'No subscription' : ($expired ? 'Expired' : ucfirst(str_replace('_',' ',$subscription->status)));
                $ai = $organization->ai_usage;
                $costPercent = min(100, (int) round(($ai['usd'] / $ai['target_usd']) * 100));
                $warningPercent = (int) config('openai_costs.warning_percent', 70);
                $costState = $ai['usd'] >= $ai['target_usd'] ? 'high' : ($costPercent >= $warningPercent ? 'warning' : 'ok');
            @endphp
            <tr>
                <td class="business"><strong>{{ $organization->name }}</strong><small>{{ $organization->agents->first()?->business_name ?: $organization->slug }}</small></td>
                <td class="owner"><strong>{{ $owner?->name ?? '—' }}</strong><small>{{ $owner?->email ?? '—' }}</small></td>
                <td>{{ $organization->created_at?->timezone('Asia/Tbilisi')->format('d M Y, H:i') }}</td>
                <td><span class="package">{{ $package }}</span></td>
                <td><span class="badge {{ $badge }}">{{ $statusLabel }}</span>@if($subscription?->scheduled_change_action)<span class="subtext">Scheduled: {{ $subscription->scheduled_change_action }}</span>@endif</td>
                <td>
                    <span class="badge cost-{{ $costState }}">${{ number_format($ai['usd'], 4) }} estimated API cost this month</span>
                    <div class="cost-bar {{ $costState }}" aria-label="{{ $costPercent }}% of AI cost target"><span style="width:{{ $costPercent }}%"></span></div>
                    <span class="subtext">${{ number_format($ai['today_usd'], 4) }} estimated today · internal alert at ${{ number_format($ai['target_usd'], 2) }}</span>
                    <span class="subtext">{{ number_format($ai['luna_requests']) }} Luna · {{ number_format($ai['sol_requests']) }} Sol requests · {{ number_format($ai['sol_fallbacks']) }} fallback turns</span>
                    @if($ai['unpriced_models'])<span class="subtext" style="color:#a14b35">Unpriced: {{ implode(', ', $ai['unpriced_models']) }}</span>@endif
                </td>
                <td>
                    @if($grant)
                        <span class="badge complimentary">Complimentary</span><span class="subtext">{{ $grant->expires_at?->timezone('Asia/Tbilisi')->format('d M Y, H:i') ?? 'Lifetime' }}</span>
                        @if($grant->reason)<span class="subtext">{{ $grant->reason }}</span>@endif
                        <form method="post" action="{{ route('super-admin.access.revoke', $organization) }}">@csrf @method('delete')<button class="revoke">Revoke free access</button></form>
                    @else
                        <form class="grant-form" method="post" action="{{ route('super-admin.access.grant', $organization) }}">@csrf
                            <select name="duration" aria-label="Free access duration"><option value="1_month">1 month</option><option value="3_months">3 months</option><option value="6_months">6 months</option><option value="12_months">1 year</option><option value="lifetime">Lifetime</option></select>
                            <input name="reason" maxlength="500" placeholder="Reason (optional)"><button>Grant</button>
                        </form>
                    @endif
                </td>
                <td>{{ $subscription?->trial_ends_at?->timezone('Asia/Tbilisi')->format('d M Y, H:i') ?? '—' }}</td>
                <td>{{ $subscription?->current_period_ends_at?->timezone('Asia/Tbilisi')->format('d M Y, H:i') ?? '—' }}@if($subscription?->current_period_ends_at?->isPast())<span class="subtext" style="color:#a14b35">Expired</span>@endif</td>
                <td><span class="subtext">{{ $subscription?->paddle_subscription_id ?? '—' }}</span></td>
            </tr>
        @empty<tr><td colspan="10" class="empty">No businesses found.</td></tr>@endforelse
        </tbody></table></div><div class="pagination">{{ $organizations->links() }}</div>
    </section>
</main></body></html>
