@extends('layouts.app')
@section('title','Inbox · Legatus')
@section('body')
@php($isCommentOpportunity = data_get($selected?->context, 'source_type') === 'social_comment')
@php($selectedCommentProvider = $isCommentOpportunity ? ucfirst(str_replace('_comment', '', $selected->channel)) : null)
@if($selected?->channel === 'gmail')
<div role="status" style="padding:12px 20px;background:#fff7e8">
    Gmail delivery: {{ $gmailEvent?->status === 'sent' ? 'Google confirmed sending' : 'Not confirmed as sent — review Gmail settings' }}.
    <a href="{{ route('channels.gmail.manage') }}">Settings and approvals</a> ·
    <a href="https://mail.google.com/mail/u/?authuser={{ urlencode($selected->channelConnection?->external_account_name ?? '') }}#all/{{ rawurlencode(data_get($selected->context, 'gmail_thread_id', '')) }}" target="_blank" rel="noopener noreferrer">Open original Gmail thread</a>.
    Reply directly in Gmail; native human replies keep AI paused until you resume it.
</div>
<style nonce="{{ request()->attributes->get('csp_nonce') }}">#operator-composer .operator-reply-form{display:none!important}</style>
@endif
<style nonce="{{ request()->attributes->get('csp_nonce') }}">
.inbox-mobile-back{display:none}.inbox-thread{min-width:0}.inbox-thread>div{gap:12px}.inbox-thread strong,.inbox-thread p{overflow:hidden;text-overflow:ellipsis}.inbox-thread .channel{flex:0 0 auto;white-space:nowrap}.inbox-context{min-width:0;overflow:auto}.inbox-conversation-identity{min-width:0}.inbox-conversation-identity .channel{overflow-wrap:anywhere}.inbox-conversation-actions{align-items:center;flex-wrap:wrap;justify-content:flex-end}.inbox-conversation-actions form{margin:0}.operator-reply-form input{min-width:0}.customer-feedback{display:table;margin-top:9px;padding:5px 8px;border-radius:9px;font-size:11px;font-weight:800}.customer-feedback--helpful{background:#eaf6df;color:#326d20}.customer-feedback--unhelpful{background:#fff0e8;color:#9a4327}.public-comment-badge{display:inline-flex;align-items:center;gap:5px;margin-top:6px;padding:4px 8px;border-radius:999px;background:#eef2ff;color:#3f4a8a;font-size:11px;font-weight:800}.public-comment-bubble{box-shadow:inset 0 0 0 1px #dfe4ff}.public-comment-bubble>small:first-child{color:#5260a8!important;font-weight:800}.openai-credit-alert{display:flex;align-items:center;justify-content:space-between;gap:16px;margin:14px 0;padding:14px 16px;border:1px solid #efb9aa;border-radius:14px;background:#fff0ec;color:#6f2f20}.openai-credit-alert strong{display:block}.openai-credit-alert p{margin:4px 0 0;font-size:12px;line-height:1.45}.openai-credit-alert .btn{flex:0 0 auto;background:#6f2f20;color:#fff;border-color:#6f2f20}
@media(max-width:1050px) and (min-width:851px){.inbox-layout{grid-template-columns:290px minmax(0,1fr)!important}.inbox-context{display:none}}
@media(max-width:850px){
    .inbox-main{padding:18px 14px 0!important;overflow:hidden}.inbox-topline{display:block}.inbox-topline h1{font-size:clamp(27px,8vw,34px)}.inbox-filters{max-width:100%;overflow-x:auto;padding:2px 0 5px;scrollbar-width:none}.inbox-filters::-webkit-scrollbar{display:none}.inbox-filters .tag{flex:0 0 auto}
    .inbox-layout{display:block!important;height:auto!important;min-height:0!important;margin-top:14px!important;border-radius:16px!important;background:white!important}.inbox-list{max-height:none;overflow:visible!important}.inbox-workspace,.inbox-context{display:none!important}.inbox-layout.has-mobile-selection .inbox-list{display:none}.inbox-layout.has-mobile-selection .inbox-workspace{display:flex!important;height:calc(100dvh - 148px);min-height:480px}.inbox-layout.has-mobile-selection .inbox-context{display:block!important;border-top:1px solid var(--line)}
    .inbox-mobile-back{display:block;flex:0 0 auto;padding:11px 16px;border-bottom:1px solid var(--line);background:white;color:var(--green);font-size:12px;font-weight:800}.inbox-conversation-header{align-items:flex-start!important;flex-direction:column;gap:12px;padding:13px 16px!important}.inbox-conversation-actions{width:100%;justify-content:flex-start!important}.inbox-conversation-actions .btn{padding:9px 12px}.inbox-conversation-actions #conversation-state{max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.inbox-workspace #operator-messages{padding:14px!important}.inbox-workspace .bubble{max-width:92%}.operator-composer{padding:10px!important}.operator-reply-form{align-items:stretch}.operator-reply-form .btn{flex:0 0 auto;padding-inline:14px}
}
@media(max-width:390px){.operator-reply-form{flex-direction:column}.operator-reply-form .btn{width:100%}.inbox-layout.has-mobile-selection .inbox-workspace{height:auto;min-height:calc(100dvh - 148px)}}
@media(max-width:650px){.openai-credit-alert{align-items:flex-start;flex-direction:column}.openai-credit-alert .btn{width:100%;justify-content:center}}
</style>
<div class="dash-shell">
@include('partials.workspace-navigation', ['active' => 'inbox'])
<main class="main inbox-main" style="padding-bottom:0"><div class="topline inbox-topline"><div><span class="eyebrow">Omnichannel workspace</span><h1>Conversation inbox</h1></div><div class="inbox-filters" style="display:flex;gap:8px"><a class="tag" href="{{ route('inbox.index') }}">All</a><a class="tag" href="{{ route('inbox.index',['status'=>'human']) }}">Needs human</a><a class="tag" href="{{ route('inbox.index',['status'=>'ai']) }}">AI handling</a><a class="tag" href="{{ route('inbox.index',['source'=>'meta_comments']) }}">Meta comments</a></div></div>
@if(session('success'))<div class="panel" style="margin:14px 0;color:#267244;padding:12px">✓ {{ session('success') }}</div>@endif
@if(session('error'))<div class="panel" style="margin:14px 0;color:#9a3d25;background:#fff2ed;padding:12px">{{ session('error') }}</div>@endif
@if($openAiCreditIncident)
<section class="openai-credit-alert" role="alert">
    <div><strong>OpenAI API credit is exhausted</strong><p>Legatus cannot generate new AI replies until the paying OpenAI organization is funded. This control is visible only to the platform super-admin.</p></div>
    <a class="btn" href="{{ config('legatus.openai_billing_url') }}" target="_blank" rel="noopener noreferrer">Add OpenAI credits ↗</a>
</section>
@endif
<div class="inbox-layout{{ request()->filled('conversation') ? ' has-mobile-selection' : '' }}" style="display:grid;grid-template-columns:340px minmax(0,1fr) 300px;grid-template-rows:minmax(0,1fr);gap:1px;background:var(--line);border:1px solid var(--line);border-radius:18px 18px 0 0;overflow:hidden;height:calc(100vh - 150px);min-height:600px;margin-top:20px">
<section class="inbox-list" style="background:white;padding:12px;overflow:auto">@forelse($conversations as $conversation)@php($threadIsComment = data_get($conversation->context, 'source_type') === 'social_comment')@php($threadProvider = ucfirst(str_replace('_comment', '', $conversation->channel)))<a class="inbox-thread" href="{{ route('inbox.index',['conversation'=>$conversation->id,'status'=>$status,'source'=>$source]) }}" style="display:block;padding:14px;border-radius:13px;background:{{ $selected?->id===$conversation->id?'#f0f5ee':'white' }};margin-bottom:4px"><div style="display:flex;justify-content:space-between"><strong>{{ $conversation->customer_name ?? 'Visitor' }}</strong><span class="channel">{{ $conversation->last_message_at?->diffForHumans() }}</span></div>@if($threadIsComment)<span class="public-comment-badge">{{ $threadProvider }} · public comment</span>@endif<p style="font-size:12px;color:var(--muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $conversation->messages->last()?->content }}</p><span class="pill">{{ $conversation->status==='human' ? 'Needs human' : ($conversation->status==='ai' ? ($threadIsComment ? 'Public reply active' : 'Legatus handling') : 'Closed') }}</span> @unless($threadIsComment)<span class="channel">· {{ ucfirst(str_replace('_', ' ', $conversation->channel)) }}</span>@endunless @if(str_starts_with($conversation->visitor_id, 'demo-'))<span class="tag" style="padding:3px 6px">Simulated demo</span>@endif</a>@empty<div style="padding:30px;text-align:center;color:var(--muted)">No customer conversations in this view.</div>@endforelse</section>
<section class="inbox-workspace" id="conversation-workspace" data-status="{{ $selected?->status }}" data-assigned="{{ $selected?->assigned_to }}" style="min-width:0;min-height:0;overflow:hidden;background:#f7f8f5;display:flex;flex-direction:column">@if($selected)<a class="inbox-mobile-back" href="{{ route('inbox.index',['status'=>$status,'source'=>$source]) }}">← All conversations</a><header class="inbox-conversation-header" style="flex:0 0 auto;background:white;padding:16px 20px;border-bottom:1px solid var(--line);display:flex;justify-content:space-between;align-items:center"><div class="inbox-conversation-identity"><strong>{{ $selected->customer_name ?? 'Visitor' }}</strong>@if($isCommentOpportunity)<div><span class="public-comment-badge">{{ $selectedCommentProvider }} · public Meta comment thread</span></div>@endif<div class="channel">{{ $isCommentOpportunity ? $selectedCommentProvider.' public comment' : ucfirst($selected->channel) }} · {{ $selected->intent ?? 'Discovering intent' }} @if(str_starts_with($selected->visitor_id, 'demo-'))· <span class="tag" style="padding:3px 6px">Simulated demo</span>@endif</div></div><div class="inbox-conversation-actions" style="display:flex;gap:7px">@if($selected->status!=='human')<form method="post" action="{{ route('inbox.take-over',$selected) }}">@csrf<button class="btn">Pause AI & take over</button></form>@else<span class="tag" id="conversation-state"><span class="dot"></span>AI paused · {{ $selected->assigned_to ?? 'Waiting for operator' }}</span>@endif<form method="post" action="{{ route('inbox.close',$selected) }}">@csrf<button class="btn ghost">Close & resume AI</button></form></div></header>
<div id="operator-messages" style="flex:1;min-height:0;overflow:auto;padding:24px"><div id="operator-message-list">@foreach($selected->messages as $message)@php($deliveryStatus = $message->channelMessage?->direction === 'outbound' ? $message->channelMessage->status : null)@php($displayRole = $isCommentOpportunity ? match($message->role) { 'customer' => $selectedCommentProvider.' commenter · public comment', 'assistant' => 'Legatus · public reply on '.$selectedCommentProvider, 'human' => 'Human operator · public reply on '.$selectedCommentProvider, default => ucfirst($message->role).' · '.$selectedCommentProvider.' comment thread' } : ($message->role==='human' ? 'Human operator' : ucfirst($message->role)))<div class="bubble {{ $message->role==='customer'?'user':'ai' }}{{ $isCommentOpportunity ? ' public-comment-bubble' : '' }}" data-message-id="{{ $message->id }}" @if($message->role==='human') style="border-left:3px solid var(--lime)" @endif><small style="display:block;color:var(--muted);margin-bottom:4px">{{ $displayRole }} @if($message->confidence)· {{ round($message->confidence*100) }}% confidence @endif</small>{{ $message->content }}@if($message->role==='assistant' && count($message->metadata['sources'] ?? []))<div style="display:flex;gap:5px;flex-wrap:wrap;margin-top:8px">@foreach($message->metadata['sources'] as $source)<span class="tag" style="padding:4px 7px">{{ $source['label'] ?? 'Verified source' }}</span>@endforeach</div>@endif @if($message->role==='assistant' && $message->feedback)<small class="customer-feedback customer-feedback--{{ $message->feedback }}" data-customer-feedback="{{ $message->feedback }}">{!! $message->feedback === 'helpful' ? '&#128077; Customer marked this helpful' : '&#128078; Customer marked this unhelpful' !!}</small>@endif @if($deliveryStatus)<small class="delivery-state" data-delivery-status="{{ $deliveryStatus }}" style="display:block;color:var(--muted);margin-top:7px">{{ ['queued'=>'Queued','sending'=>'Sending','retrying'=>'Retry scheduled','sent'=>'Sent','delivered'=>'Delivered','read'=>'Read','failed'=>'Not delivered','delivery_unknown'=>'Delivery uncertain'][$deliveryStatus] ?? ucfirst(str_replace('_',' ',$deliveryStatus)) }}</small>@if($deliveryStatus==='failed' || $deliveryStatus==='delivery_unknown')<small class="delivery-warning" style="display:block;color:#9a5a12;margin-top:4px">{{ $deliveryStatus==='failed' ? 'Not delivered. Verify the channel connection before replying again.' : 'Delivery is uncertain. Check the native Meta inbox before resending.' }}</small>@endif @endif</div>@endforeach</div></div>
<footer class="operator-composer" id="operator-composer" style="flex:0 0 auto;background:white;padding:14px;border-top:1px solid var(--line)">@if($selected->status==='human')<form class="operator-reply-form" method="post" action="{{ route('inbox.reply',$selected) }}" style="display:flex;gap:8px">@csrf<input id="operator-reply" name="message" required @if($isCommentOpportunity) maxlength="1000" @endif placeholder="{{ $isCommentOpportunity ? 'Reply publicly to this comment...' : 'Reply as a human operator...' }}"><button class="btn">Send ↑</button></form><form method="post" action="{{ route('inbox.release',$selected) }}" style="display:flex;justify-content:center;margin-top:10px">@csrf<button class="btn" style="min-width:150px">↻ Resume AI</button></form>@elseif($isCommentOpportunity)<div style="text-align:center;color:var(--muted);font-size:13px"><b style="display:block;color:var(--ink);margin-bottom:4px">Automatic public replies are active</b>Legatus replies with verified business information. Pause AI if you want to answer this comment yourself.</div>@else<div style="text-align:center;color:var(--muted);font-size:13px">Legatus is handling this conversation. Pause AI to reply yourself.</div>@endif</footer>
@else<div style="display:grid;place-items:center;height:100%;color:var(--muted)">Select a conversation</div>@endif</section>
<aside class="inbox-context" style="background:white;padding:20px">@if($selected)<span class="eyebrow">Handoff brief</span><h3 style="margin-bottom:8px">What you need to know</h3><p style="font-size:13px;color:var(--muted);line-height:1.6">{{ $selected->handoff_summary ?? 'Legatus is still handling this conversation. A concise brief appears here when human judgment is needed.' }}</p>@if($selected->handoff_reason)<div class="panel" style="padding:12px;background:#fff7e8;font-size:12px"><b>Escalation reason</b><br>{{ $selected->handoff_reason }}</div>@endif
@if($selected->suggested_reply)<div class="panel" style="padding:12px;background:#f2f5ff;font-size:12px;margin-top:10px"><b>Suggested reply</b><p id="suggested-copy" style="line-height:1.5">{{ $selected->suggested_reply }}</p>@if($selected->status==='human')<button class="btn ghost" id="use-suggested-reply" type="button" style="padding:7px 10px">Use reply</button>@endif</div>@endif
@if($assistedOrder ?? null)
<details open style="margin-top:18px;overflow-wrap:anywhere">
    <summary><b>Confirmed order request #{{ $assistedOrder->id }}</b></summary>
    <p class="channel">Email status: {{ $assistedOrder->status }} · Manual processing required</p>
    <p class="channel">Not a placed order. Verify delivery, total and payment terms with the customer.</p>
    @foreach(data_get($assistedOrder->payload, 'verified_items', []) as $item)
        <p>{{ $item['name'] }} × {{ $item['quantity'] }} — {{ number_format($item['price'] * $item['quantity'], 2) }} {{ data_get($assistedOrder->payload, 'currency') }}</p>
    @endforeach
    <dl>@foreach(data_get($assistedOrder->payload, 'contact', []) as $field => $value)<dt>{{ ucfirst($field) }}</dt><dd style="margin-left:0">{{ $value }}</dd>@endforeach</dl>
    <p class="channel">Confirmed {{ $assistedOrder->confirmed_at }} · Customer message #{{ $assistedOrder->confirmation_message_id }}</p>
</details>
@endif
<h3 style="margin-top:25px">Customer context</h3>@if($selected->lead)<p class="channel">Consented contact · retained until {{ $selected->lead->retention_until?->toDateString() }}</p><b>{{ $selected->lead->name ?? 'Lead' }}</b><div style="font-size:12px;color:var(--muted)">{{ $selected->lead->email ?? $selected->lead->phone ?? 'No contact field' }}</div>@endif<p class="channel">Intent</p><b>{{ $selected->intent ?? 'Unknown' }}</b><p class="channel">Outcome</p><b>{{ $selected->outcome ? str_replace('_',' ',$selected->outcome) : 'In progress' }}</b>@if($selected->outcome_value>0)<span class="channel"> · {{ number_format($selected->outcome_value,2) }} ₾</span>@endif<p class="channel">Priority</p><b>{{ ucfirst($selected->priority) }}</b><p class="channel">Messages</p><b>{{ $selected->messages->count() }}</b><h3 style="margin-top:25px">AI trace</h3>@foreach(($selected->messages->where('role','assistant')->last()?->metadata['tools_used']??[]) as $tool)<span class="tag" style="margin:3px">{{ $tool }}</span>@endforeach
@endif</aside></div></main></div>
@if($selected)
<script nonce="{{ request()->attributes->get('csp_nonce') }}">
    document.querySelector('#use-suggested-reply')?.addEventListener('click', () => {
        const reply = document.querySelector('#operator-reply');
        reply.value = document.querySelector('#suggested-copy').textContent;
        reply.focus();
    });
    const messagePane = document.querySelector('#operator-messages');
    const messageList = document.querySelector('#operator-message-list');
    const workspace = document.querySelector('#conversation-workspace');
    const pollUrl = @json(route('inbox.poll', $selected));
    const automaticReleaseUrl = @json(route('inbox.close', $selected));
    let suppressAutomaticRelease = false;
    let automaticReleaseSent = false;
    const deliveryLabels = {queued: 'Queued', sending: 'Sending', retrying: 'Retry scheduled', sent: 'Sent', delivered: 'Delivered', read: 'Read', failed: 'Not delivered', delivery_unknown: 'Delivery uncertain'};

    document.querySelectorAll('#conversation-workspace form').forEach((form) => {
        form.addEventListener('submit', () => { suppressAutomaticRelease = true; });
    });
    window.addEventListener('pagehide', () => {
        if (workspace.dataset.status !== 'human' || suppressAutomaticRelease || automaticReleaseSent) return;
        automaticReleaseSent = true;
        const data = new FormData();
        data.append('_token', document.querySelector('meta[name="csrf-token"]').content);
        navigator.sendBeacon(automaticReleaseUrl, data);
    });

    const updateProducts = (bubble, message) => {
        bubble.querySelector('.linked-products')?.remove();
        if (message.role !== 'assistant' || !Array.isArray(message.products) || !message.products.length) return;
        const products = document.createElement('div');
        products.className = 'linked-products';
        products.style.cssText = 'display:grid;gap:6px;margin-top:10px';
        message.products.forEach((product) => {
            const card = document.createElement('div');
            card.style.cssText = 'border:1px solid var(--line);border-radius:10px;padding:8px 10px;background:white';
            const name = document.createElement('strong');
            name.style.display = 'block';
            name.textContent = product.name || 'Product';
            card.append(name);
            if (Number.isFinite(Number(product.price))) {
                const price = document.createElement('span');
                price.style.cssText = 'font-size:12px;color:var(--muted)';
                price.textContent = `${Number(product.price).toFixed(2)} ₾`;
                card.append(price);
            }
            try {
                const url = new URL(product.url);
                if (url.protocol === 'https:' || url.protocol === 'http:') {
                    const link = document.createElement('a');
                    link.href = url.href;
                    link.target = '_blank';
                    link.rel = 'noopener noreferrer';
                    link.textContent = 'Open product ↗';
                    link.style.cssText = 'display:inline-block;margin-left:8px;font-size:12px;color:var(--green);font-weight:700';
                    card.append(link);
                }
            } catch (_) {}
            products.append(card);
        });
        bubble.append(products);
    };

    const updateDelivery = (bubble, message) => {
        let state = bubble.querySelector('.delivery-state');
        let warning = bubble.querySelector('.delivery-warning');
        if (!message.delivery_status) {
            state?.remove();
            warning?.remove();
            return;
        }
        if (!state) {
            state = document.createElement('small');
            state.className = 'delivery-state';
            state.style.cssText = 'display:block;color:var(--muted);margin-top:7px';
            bubble.append(state);
        }
        state.dataset.deliveryStatus = message.delivery_status;
        state.textContent = deliveryLabels[message.delivery_status] || message.delivery_status.replaceAll('_', ' ');
        if (message.delivery_warning) {
            if (!warning) {
                warning = document.createElement('small');
                warning.className = 'delivery-warning';
                warning.style.cssText = 'display:block;color:#9a5a12;margin-top:4px';
                bubble.append(warning);
            }
            warning.textContent = message.delivery_warning;
        } else {
            warning?.remove();
        }
    };

    const updateFeedback = (bubble, message) => {
        let feedback = bubble.querySelector('.customer-feedback');
        if (message.role !== 'assistant' || !message.feedback) {
            feedback?.remove();
            return;
        }
        if (!feedback) {
            feedback = document.createElement('small');
            bubble.append(feedback);
        }
        feedback.className = `customer-feedback customer-feedback--${message.feedback}`;
        feedback.dataset.customerFeedback = message.feedback;
        feedback.textContent = message.feedback === 'helpful'
            ? '\u{1F44D} Customer marked this helpful'
            : '\u{1F44E} Customer marked this unhelpful';
    };

    const addMessage = (message) => {
        const existing = messageList.querySelector(`[data-message-id="${message.id}"]`);
        if (existing) {
            updateProducts(existing, message);
            updateFeedback(existing, message);
            updateDelivery(existing, message);
            return false;
        }
        const bubble = document.createElement('div');
        bubble.className = `bubble ${message.role === 'customer' ? 'user' : 'ai'}${message.public_comment ? ' public-comment-bubble' : ''}`;
        bubble.dataset.messageId = message.id;
        if (message.role === 'human') bubble.style.borderLeft = '3px solid var(--lime)';

        const byline = document.createElement('small');
        byline.style.cssText = 'display:block;color:var(--muted);margin-bottom:4px';
        const role = message.display_role || (message.role === 'human' ? 'Human operator' : message.role.charAt(0).toUpperCase() + message.role.slice(1));
        byline.textContent = role + (message.confidence ? ` · ${Math.round(message.confidence * 100)}% confidence` : '');
        bubble.append(byline, document.createTextNode(message.content));
        updateProducts(bubble, message);

        if (message.role === 'assistant' && Array.isArray(message.sources) && message.sources.length) {
            const sources = document.createElement('div');
            sources.style.cssText = 'display:flex;gap:5px;flex-wrap:wrap;margin-top:8px';
            message.sources.forEach((source) => {
                const tag = document.createElement('span');
                tag.className = 'tag';
                tag.style.padding = '4px 7px';
                tag.textContent = source.label || 'Verified source';
                sources.append(tag);
            });
            bubble.append(sources);
        }

        updateFeedback(bubble, message);
        updateDelivery(bubble, message);
        messageList.append(bubble);
        return true;
    };

    const pollConversation = async () => {
        if (document.hidden) return;
        try {
            const response = await fetch(pollUrl, {headers: {'Accept': 'application/json'}});
            if (!response.ok) return;
            const data = await response.json();
            if (workspace.dataset.status !== data.status || workspace.dataset.assigned !== (data.assigned_to || '')) {
                window.location.reload();
                return;
            }
            let added = false;
            data.messages.forEach((message) => { added = addMessage(message) || added; });
            if (added) messagePane.scrollTop = messagePane.scrollHeight;
            document.title = (data.status === 'human' ? '● ' : '') + 'Inbox · Legatus';
        } catch (_) {
            // A transient polling failure must never interrupt the operator's reply.
        }
    };

    messagePane.scrollTop = messagePane.scrollHeight;
    pollConversation();
    setInterval(pollConversation, 5000);
</script>
@endif
@endsection
