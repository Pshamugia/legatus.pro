@extends('layouts.app')
@section('body')
<main style="max-width:900px;margin:30px auto;padding:20px">
    <h1>Gmail settings and Google approvals</h1>
    <p><a href="{{ route('onboarding') }}#gmail-channel">Back to channels</a> · <a href="{{ route('inbox.index') }}">Open Inbox</a></p>
    @if(session('success'))<p role="status">{{ session('success') }}</p>@endif
    @if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
    @if($account)
        <p>Mailbox: {{ $account->connection->external_account_name }}</p>
        @if($account->connection->last_error)<p role="alert">{{ $account->connection->last_error }}</p>@endif
        <p>Permissions are controlled by Google. Choose a persistent permission only if you want future matching actions to run automatically. Never approve an unexpected recipient or action.</p>
        @forelse($calls as $call)
            <section class="panel" style="padding:20px;margin:16px 0;overflow-wrap:anywhere">
                <h2>Google Gmail · {{ $call->tool }} · {{ $call->status }}</h2>
                @if($call->status === 'approval')
                    @php($form = data_get($call->payload, 'challenge.inputRequests.approval_choice.params', []))
                    <div style="white-space:pre-wrap">{{ $form['message'] ?? 'Review the operation in Gmail before approving.' }}</div>
                    @php($choice = data_get($form, 'requestedSchema.properties.approval_choice', []))
                    <form method="POST" action="{{ route('channels.gmail.approve', $call) }}" data-gmail-form>@csrf
                        <label for="choice-{{ $call->id }}">{{ $choice['title'] ?? 'Your decision' }}</label>
                        <select required name="choice" id="choice-{{ $call->id }}"><option value="">Choose a decision</option>@foreach($choice['enum'] ?? [] as $index => $value)<option value="{{ $value }}">{{ $choice['enumNames'][$index] ?? $value }}</option>@endforeach</select>
                        <button type="submit" class="btn">Save decision</button><span role="status" aria-live="polite"></span>
                    </form>
                @else
                    @if($call->tool === 'reply')
                        <p>Not confirmed as delivered. Check the original Gmail thread before any manual resend. Legatus will not automatically repeat an uncertain send.</p>
                    @else
                        <p>Google could not complete this mailbox read. Check the message directly in Gmail. No email is sent by this operation.</p>
                    @endif
                @endif
            </section>
        @empty<p>No Google approvals or uncertain operations are pending.</p>@endforelse
        <form method="POST" action="{{ route('channels.gmail.disconnect', $account) }}" data-gmail-form>@csrf @method('DELETE')
            <p>Disconnecting stops email automation and removes imported Gmail history and credentials from Legatus. It does not delete your messages in Gmail.</p>
            <label><input type="checkbox" name="confirm" value="1" required> I want to disconnect this mailbox and remove its imported history.</label>
            <button type="submit" class="btn">Disconnect Gmail</button><span role="status" aria-live="polite"></span>
        </form>
    @else<p>No Gmail mailbox is connected.</p>@endif
</main>
<script nonce="{{ request()->attributes->get('csp_nonce') }}">
document.querySelectorAll('[data-gmail-form]').forEach(form=>form.addEventListener('submit',event=>{if(form.dataset.busy){event.preventDefault();return}form.dataset.busy='1';form.setAttribute('aria-busy','true');form.querySelector('button').disabled=true;form.querySelector('[role=status]').textContent='Processing…'}));
</script>
@endsection
