<?php

namespace Tests\Feature;

use App\Jobs\ProcessGmailThread;
use App\Jobs\SyncGmailMailbox;
use App\Models\Agent;
use App\Models\Conversation;
use App\Models\GmailAccount;
use App\Models\User;
use App\Services\ConversationEngine;
use App\Services\GmailClient;
use App\Services\GmailMessageSafety;
use App\Services\GmailPaused;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class GmailChannelTest extends TestCase
{
    use RefreshDatabase;
    private Agent $agent;
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Queue::fake();
        config(['gmail.enabled' => true, 'gmail.client_id' => 'test-client', 'gmail.client_secret' => 'test-secret', 'paddle.billing_enforced' => false]);
        $this->agent = Agent::firstOrFail();
        Http::preventStrayRequests();
    }
    private function account(): GmailAccount
    {
        $connection = $this->agent->channelConnections()->create(['provider' => 'gmail', 'status' => 'active', 'external_account_id' => 'google-1', 'external_account_name' => 'business@example.com', 'access_token' => '']);
        return GmailAccount::create(['channel_connection_id' => $connection->id, 'google_subject' => 'google-1', 'credentials' => ['access_token' => 'secret-access', 'refresh_token' => 'secret-refresh', 'expires_at' => time() + 3600], 'enabled_at' => now()->subMinute()]);
    }
    private function mail(string $id = 'm1'): array
    {
        return ['id' => $id, 'threadId' => 't1', 'sender' => 'customer@example.com', 'toRecipients' => ['business@example.com'], 'labelIds' => ['INBOX'], 'date' => now()->toISOString(), 'plaintextBody' => 'Do you have the blue shoes?'];
    }
    private function raw(): string
    {
        return "Authentication-Results: mx.google.com; dmarc=pass header.from=example.com\r\nFrom: customer@example.com\r\nMessage-ID: <test@example.com>\r\n\r\nDo you have the blue shoes?";
    }
    private function provider(array $messages, ?\Closure $onReply = null): void
    {
        Http::fake(function ($request) use ($messages, $onReply) {
            $tool = $request['params']['name'];
            $out = match ($tool) {
                'get_thread' => ['id' => 't1', 'messages' => $messages],
                'get_message' => ['raw' => $this->raw()],
                'reply' => $onReply ? $onReply($request) : ['id' => 'sent-1', 'threadId' => 't1'],
                default => ['threads' => [['id' => 't1']]],
            };
            return Http::response(['jsonrpc' => '2.0', 'id' => $request['id'], 'result' => ['resultType' => 'complete', 'structuredContent' => $out]]);
        });
    }
    private function process(GmailAccount $account): void { app()->call([new ProcessGmailThread($account->id, 't1'), 'handle']); }

    public function test_every_gmail_tool_mirrors_protocol_method_and_name_in_http_headers(): void
    {
        $account = $this->account();
        Http::fake(function ($request) {
            if (! $request->hasHeader('MCP-Protocol-Version', $request['params']['_meta']['io.modelcontextprotocol/protocolVersion'])
                || ! $request->hasHeader('Mcp-Method', $request['method'])
                || ! $request->hasHeader('Mcp-Name', $request['params']['name'])) {
                return Http::response(['error' => ['code' => -32020, 'message' => 'HeaderMismatch']], 400);
            }
            return Http::response(['result' => ['resultType' => 'complete', 'structuredContent' => ['id' => 'result-1']]]);
        });
        $tools = [
            'search_threads' => ['pageSize' => 1, 'view' => 'THREAD_VIEW_IDS_ONLY'],
            'get_thread' => ['threadId' => 't1', 'messageFormat' => 'PLAIN_TEXT'],
            'get_message' => ['messageId' => 'm1', 'messageFormat' => 'RAW'],
            'reply' => ['messageId' => 'm1', 'body' => 'Test reply'],
        ];
        foreach ($tools as $tool => $arguments) {
            $this->assertSame('result-1', app(GmailClient::class)->call($account, $tool, $arguments)['id']);
        }
        Http::assertSentCount(4);
    }

    public function test_connect_callback_encrypts_tokens_and_rejects_replay(): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'secret-access', 'refresh_token' => 'secret-refresh', 'scope' => implode(' ', config('gmail.scopes')), 'expires_in' => 3600]),
            'openidconnect.googleapis.com/v1/userinfo' => Http::response(['sub' => 'google-1', 'email' => 'business@example.com', 'email_verified' => true]),
        ]);
        $response = $this->actingAs(User::first())->get(route('channels.gmail.connect'))->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertSame('offline', $query['access_type']);
        $url = route('channels.gmail.callback', ['state' => $query['state'], 'code' => 'test-code']);
        $this->get($url)->assertRedirect()->assertSessionHas('channel_success');
        $account = GmailAccount::firstOrFail();
        $this->assertStringNotContainsString('secret-refresh', $account->getRawOriginal('credentials'));
        $this->assertStringNotContainsString('secret-access', $account->toJson());
        $this->get($url)->assertForbidden();
        $this->get(route('channels.gmail.manage'))->assertOk()->assertSee('business@example.com');
    }

    public function test_forged_state_is_rejected_without_google_request(): void
    {
        $this->actingAs(User::first())->get(route('channels.gmail.callback', ['state' => 'forged', 'code' => 'test']))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_verified_customer_email_uses_shared_engine_and_replies_only_once_in_same_thread(): void
    {
        $account = $this->account();
        $this->provider([$this->mail()]);
        $this->mock(ConversationEngine::class)->shouldReceive('handle')->once()->withArgs(fn ($agent, $text, $channel, $visitor) => $agent->id === $this->agent->id && $channel === 'gmail' && $visitor === 'gmail:'.$account->id.':t1')->andReturn(['text' => 'Verified response.']);
        $this->process($account); $this->process($account);
        $this->assertSame('sent', $account->events()->first()->status);
        Http::assertSent(fn ($r) => $r['params']['name'] === 'reply' && $r['params']['arguments']['messageId'] === 'm1' && $r['params']['arguments']['to'] === ['customer@example.com'] && ! $r['params']['arguments']['replyAll']);
        $this->assertSame(1, Http::recorded(fn ($r) => $r['params']['name'] === 'reply')->count());
        $this->actingAs(User::first())->get(route('inbox.index'))->assertOk()->assertSee('Gmail customer');
    }

    public function test_native_human_reply_keeps_ai_paused_for_later_customer_mail(): void
    {
        $account = $this->account();
        $human = array_replace($this->mail('h1'), ['sender' => 'business@example.com', 'labelIds' => ['SENT'], 'plaintextBody' => 'Human answer.']);
        $this->provider([$this->mail(), $human, $this->mail('m2')]);
        $this->mock(ConversationEngine::class)->shouldNotReceive('handle');
        $this->process($account);
        $conversation = Conversation::where('channel', 'gmail')->firstOrFail();
        $this->assertSame('human', $conversation->status);
        $this->assertTrue($conversation->messages()->where('role', 'human')->exists());
        Http::assertNotSent(fn ($r) => $r['params']['name'] === 'reply');
    }

    public function test_mail_safety_rejects_automatic_mail_attachments_groups_and_unverified_sender(): void
    {
        $safety = new GmailMessageSafety;
        $this->assertTrue($safety->allows($this->mail(), 'business@example.com', $this->raw()));
        foreach (["Auto-Submitted: auto-replied\r\n", "List-ID: list.example.com\r\n", "Return-Path: <>\r\n"] as $header) {
            $this->assertFalse($safety->allows($this->mail(), 'business@example.com', $header.$this->raw()));
        }
        foreach ([['attachmentIds' => ['a1']], ['ccRecipients' => ['other@example.com']], ['labelIds' => ['SPAM']], ['sender' => 'no-reply@example.com']] as $change) {
            $this->assertFalse($safety->allows(array_replace($this->mail(), $change), 'business@example.com', $this->raw()));
        }
        $this->assertFalse($safety->allows($this->mail(), 'business@example.com', str_replace('dmarc=pass', 'dmarc=fail', $this->raw())));
    }

    public function test_sending_failure_is_never_retried_automatically(): void
    {
        $account = $this->account();
        Http::fake(fn () => Http::response('', 503));
        $client = app(GmailClient::class);
        for ($i = 0; $i < 2; $i++) {
            try { $client->call($account, 'reply', ['messageId' => 'm1', 'body' => 'Reply']); } catch (GmailPaused) {}
        }
        $this->assertSame('unknown', $account->calls()->first()->status);
        Http::assertSentCount(1);
    }

    public function test_google_approval_never_accepts_itself_and_owner_can_choose_only_offered_options(): void
    {
        $account = $this->account();
        $challenge = ['resultType' => 'input_required', 'requestState' => 'opaque-state', 'inputRequests' => ['approval_choice' => ['method' => 'elicitation/create', 'params' => ['mode' => 'form', 'message' => 'Review this recipient', 'requestedSchema' => ['properties' => ['approval_choice' => ['enum' => ['ALLOW_ONCE', 'DENY_ONCE'], 'enumNames' => ['Allow once', 'Do not allow']]]]]]]];
        Http::fake(fn ($r) => Http::response(['id' => $r['id'], 'result' => isset($r['params']['inputResponses']) ? ['structuredContent' => ['id' => 'sent-1']] : $challenge]));
        for ($i = 0; $i < 2; $i++) { try { app(GmailClient::class)->call($account, 'reply', ['messageId' => 'm1', 'body' => 'Reply']); } catch (GmailPaused) {} }
        Http::assertSentCount(1);
        $call = $account->calls()->first();
        $this->actingAs(User::first())->get(route('channels.gmail.manage'))->assertOk()->assertSee('Review this recipient')->assertSee('Allow once');
        $this->post(route('channels.gmail.approve', $call), ['choice' => 'ALLOW_TOOL_ALWAYS'])->assertSessionHasErrors('choice');
        $this->post(route('channels.gmail.approve', $call), ['choice' => 'ALLOW_ONCE'])->assertSessionHas('success');
        $this->assertSame('ALLOW_ONCE', $call->fresh()->payload['choice']);
        app(GmailClient::class)->call($account, 'reply', ['messageId' => 'm1', 'body' => 'Reply']);
        Http::assertSent(fn ($r) => data_get($r->data(), 'params.requestState') === 'opaque-state' && data_get($r->data(), 'params.inputResponses.approval_choice.content.approval_choice') === 'ALLOW_ONCE');
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            $this->assertTrue($request->hasHeader('MCP-Protocol-Version', '2026-07-28'));
            $this->assertTrue($request->hasHeader('Mcp-Method', 'tools/call'));
            $this->assertTrue($request->hasHeader('Mcp-Name', 'reply'));
        }
    }

    public function test_disconnected_mailbox_never_calls_provider_and_cannot_be_viewed_by_another_tenant(): void
    {
        $account = $this->account();
        $account->connection->update(['status' => 'disconnected']);
        $this->process($account); Http::assertNothingSent();
        $other = User::factory()->create();
        $organization = \App\Models\Organization::create(['name' => 'Other', 'slug' => 'other']);
        $organization->users()->attach($other, ['role' => 'owner']);
        $organization->agents()->create(['name' => 'Other', 'slug' => 'other-agent', 'business_name' => 'Other', 'is_active' => true]);
        $this->actingAs($other)->withSession([\App\Services\TenantContext::SESSION_KEY => $organization->id])->delete(route('channels.gmail.disconnect', $account))->assertNotFound();
    }

    public function test_sync_preserves_pagination_and_queues_thread_processing(): void
    {
        $account = $this->account();
        Http::fake(fn () => Http::response(['result' => ['structuredContent' => ['threads' => [['id' => 't1']], 'nextPageToken' => 'next-page']]]));
        app()->call([new SyncGmailMailbox($account->id), 'handle']);
        Queue::assertPushed(ProcessGmailThread::class, fn ($j) => $j->threadId === 't1' && $j->accountId === $account->id);
        $this->assertSame('next-page', $account->fresh()->cursor['page']);
    }

    public function test_human_takeover_during_generation_suppresses_prepared_email(): void
    {
        $account = $this->account();
        $this->provider([$this->mail()]);
        $this->mock(ConversationEngine::class)->shouldReceive('handle')->once()->andReturnUsing(function () {
            Conversation::where('channel', 'gmail')->update(['status' => 'human']);
            return ['text' => 'Late assistant response'];
        });
        $this->process($account);
        $this->assertSame('suppressed', $account->events()->first()->status);
        Http::assertNotSent(fn ($r) => $r['params']['name'] === 'reply');
    }

    public function test_new_native_reply_between_generation_and_send_suppresses_email(): void
    {
        $account = $this->account();
        $human = array_replace($this->mail('h1'), ['sender' => 'business@example.com', 'labelIds' => ['SENT']]);
        Http::fake(function ($request) use ($human) {
            $args = $request['params']['arguments'];
            $out = $request['params']['name'] === 'get_message' ? ['raw' => $this->raw()] : ['messages' => ($args['messageFormat'] ?? '') === 'METADATA_ONLY' ? [$this->mail(), $human] : [$this->mail()]];
            return Http::response(['result' => ['structuredContent' => $out]]);
        });
        $this->mock(ConversationEngine::class)->shouldReceive('handle')->once()->andReturn(['text' => 'Late response']);
        $this->process($account);
        $this->assertSame('suppressed', $account->events()->first()->status);
        Http::assertNotSent(fn ($r) => $r['params']['name'] === 'reply');
    }

    public function test_real_shared_engine_persists_customer_and_assistant_in_inbox(): void
    {
        $account = $this->account();
        $this->provider([$this->mail()]);
        $this->mock(\App\Services\SalesAgentService::class)->shouldReceive('reply')->once()->andReturn([
            'text' => 'Verified business response', 'intent' => 'conversation', 'confidence' => 1, 'handoff' => false, 'products' => [], 'sources' => [], 'tools_used' => [],
        ]);
        $this->process($account);
        $this->assertSame('sent', $account->events()->first()->status);
        $conversation = Conversation::where('channel', 'gmail')->first();
        $this->assertSame(2, $conversation->messages()->count());
        $this->actingAs(User::first())->get(route('inbox.index', ['conversation' => $conversation->id]))->assertOk()->assertSee('Google confirmed sending')->assertSee('Verified business response');
    }

    public function test_old_mail_is_not_answered_and_paused_native_thread_is_not_restarted(): void
    {
        $account = $this->account();
        $old = array_replace($this->mail(), ['date' => now()->subDay()->toISOString()]);
        $this->provider([$old]);
        $this->mock(ConversationEngine::class)->shouldNotReceive('handle');
        $this->process($account);
        $this->assertSame(0, $account->events()->count());
        Http::assertNotSent(fn ($r) => $r['params']['name'] === 'reply');
    }

    public function test_refresh_token_is_used_and_remains_encrypted(): void
    {
        $account = $this->account();
        $credentials = $account->credentials;
        $credentials['expires_at'] = time() - 1;
        $account->update(['credentials' => $credentials]);
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['access_token' => 'new-secret', 'expires_in' => 3600])]);
        $this->assertSame('new-secret', app(GmailClient::class)->token($account));
        $this->assertStringNotContainsString('new-secret', $account->fresh()->getRawOriginal('credentials'));
        Http::assertSent(fn ($r) => $r['grant_type'] === 'refresh_token');
    }

    public function test_unsupported_raw_mail_is_visible_for_human_review(): void
    {
        $account = $this->account();
        Http::fake(fn ($r) => Http::response(['result' => $r['params']['name'] === 'get_message'
            ? ['isError' => true] : ['structuredContent' => ['messages' => [$this->mail()]]]]));
        $this->mock(ConversationEngine::class)->shouldNotReceive('handle');
        $this->process($account);
        $conversation = Conversation::where('channel', 'gmail')->firstOrFail();
        $this->assertSame('human', $conversation->status);
        $this->assertSame(1, $conversation->messages()->count());
        $this->assertSame('suppressed', $account->events()->first()->status);
        Http::assertNotSent(fn ($r) => $r['params']['name'] === 'reply');
    }

    public function test_history_cleanup_preserves_human_takeover(): void
    {
        $account = $this->account();
        $conversation = $this->agent->conversations()->create(['visitor_id' => 'gmail:'.$account->id.':t1', 'channel' => 'gmail',
            'channel_connection_id' => $account->channel_connection_id, 'status' => 'human', 'context' => ['old' => 'private']]);
        $conversation->messages()->create(['role' => 'human', 'content' => 'Old reply']);
        $conversation->update(['updated_at' => now()->subDays(31)]);
        app(\App\Services\GmailDataPurger::class)->purge($account);
        $this->assertSame('human', $conversation->fresh()->status);
        $this->assertNull($conversation->fresh()->context);
        $this->assertSame(0, $conversation->messages()->count());
        $this->provider([$this->mail()]);
        $this->mock(ConversationEngine::class)->shouldNotReceive('handle');
        $this->process($account);
        Http::assertNotSent(fn ($r) => $r['params']['name'] === 'reply');
    }

    public function test_expired_approval_requests_fresh_consent_without_replaying_old_choice(): void
    {
        $account = $this->account();
        $arguments = ['threadId' => 't1', 'messageFormat' => 'PLAIN_TEXT'];
        $account->calls()->create(['call_key' => hash('sha256', json_encode(['get_thread', $arguments])),
            'tool' => 'get_thread', 'status' => 'approval', 'payload' => ['arguments' => $arguments, 'challenge' => ['requestState' => 'expired']],
            'created_at' => now()->subDays(7), 'updated_at' => now()->subDays(7)]);
        $this->provider([$this->mail()]);
        $result = app(GmailClient::class)->call($account, 'get_thread', $arguments);
        $this->assertSame('t1', $result['id']);
        Http::assertSent(fn ($r) => ! isset($r['params']['requestState']) && ! isset($r['params']['inputResponses']));
    }

    public function test_disconnect_removes_google_data_and_does_not_change_other_channels(): void
    {
        $account = $this->account();
        $conversation = $this->agent->conversations()->create(['visitor_id' => 'gmail-test', 'channel' => 'gmail', 'channel_connection_id' => $account->channel_connection_id, 'status' => 'human']);
        $conversation->messages()->create(['role' => 'customer', 'content' => 'Private email']);
        $lead = \App\Models\Lead::create(['agent_id' => $this->agent->id, 'conversation_id' => $conversation->id, 'email' => 'private@example.com']);
        $web = $this->agent->conversations()->create(['visitor_id' => 'web-test', 'channel' => 'web', 'status' => 'ai']);
        Http::fake(['oauth2.googleapis.com/revoke' => Http::response([])]);
        $this->actingAs(User::first())->delete(route('channels.gmail.disconnect', $account), ['confirm' => '1'])->assertRedirect()->assertSessionHas('channel_success');
        $this->assertNull(GmailAccount::find($account->id));
        $this->assertNull(Conversation::find($conversation->id));
        $this->assertNull(\App\Models\Lead::find($lead->id));
        $this->assertNotNull(Conversation::find($web->id));
    }
}
