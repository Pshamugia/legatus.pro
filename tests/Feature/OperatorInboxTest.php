<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\PlatformHealthIncident;
use App\Models\User;
use App\Services\ConversationEngine;
use App\Services\SalesAgentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OperatorInboxTest extends TestCase
{
    use RefreshDatabase;

    private function conversation()
    {
        $this->seed();
        $this->actingAs(User::first());
        $agent = Agent::firstOrFail();
        $c = $agent->conversations()->create(['visitor_id' => 'handoff', 'customer_name' => 'Ana', 'channel' => 'instagram', 'status' => 'human', 'priority' => 'high', 'handoff_reason' => 'Discount approval', 'handoff_summary' => 'Customer wants ten copies and a custom discount.']);
        $c->messages()->create(['role' => 'customer', 'content' => 'Can I get a discount?']);

        return $c;
    }

    public function test_openai_credit_action_is_visible_in_inbox_only_to_the_super_admin(): void
    {
        $conversation = $this->conversation();
        $admin = User::factory()->create(['email' => 'pshamugia@gmail.com']);
        $admin->organizations()->attach($conversation->agent->organization_id, ['role' => 'owner']);
        PlatformHealthIncident::create([
            'incident_key' => 'openai.credit_exhausted',
            'category' => 'openai_credit',
            'severity' => 'critical',
            'status' => 'open',
            'title' => 'OpenAI API credit is exhausted',
            'occurrences' => 1,
            'first_detected_at' => now(),
            'last_detected_at' => now(),
        ]);

        $this->actingAs($admin)->get(route('inbox.index', ['conversation' => $conversation->id]))
            ->assertOk()
            ->assertSee('Add OpenAI credits')
            ->assertSee(config('legatus.openai_billing_url'), false);

        $regular = User::factory()->create(['email' => 'owner@example.com']);
        $regular->organizations()->attach($conversation->agent->organization_id, ['role' => 'owner']);
        $this->actingAs($regular)->get(route('inbox.index', ['conversation' => $conversation->id]))
            ->assertOk()
            ->assertDontSee('Add OpenAI credits');
    }

    public function test_operator_reply_automatically_returns_the_conversation_to_ai(): void
    {
        $c = $this->conversation();
        $c->update(['channel' => 'web']);
        $this->get('/app/inbox?conversation='.$c->id)->assertOk()->assertSee('Discount approval');
        $this->post("/app/inbox/{$c->id}/take-over")->assertRedirect();
        $this->assertDatabaseHas('conversations', ['id' => $c->id, 'assigned_to' => 'Demo Owner']);
        $this->post("/app/inbox/{$c->id}/reply", ['message' => 'I can prepare a custom offer.'])->assertRedirect();
        $this->assertDatabaseHas('messages', ['conversation_id' => $c->id, 'role' => 'human']);
        $humanMessage = $c->messages()->where('role', 'human')->latest()->firstOrFail();
        $this->assertSame('Human operator', $humanMessage->metadata['operator_label']);
        $this->assertArrayNotHasKey('operator', $humanMessage->metadata);
        $this->assertDatabaseHas('conversations', ['id' => $c->id, 'status' => 'ai', 'assigned_to' => null]);
        $this->assertDatabaseHas('messages', [
            'conversation_id' => $c->id,
            'role' => 'system',
            'content' => 'Conversation returned to Legatus.',
        ]);
    }

    public function test_operator_reply_keeps_ai_paused_when_the_external_channel_is_not_connected(): void
    {
        $c = $this->conversation();

        $this->post("/app/inbox/{$c->id}/reply", ['message' => 'I can prepare a custom offer.'])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertDatabaseHas('conversations', [
            'id' => $c->id,
            'status' => 'human',
            'assigned_to' => 'Demo Owner',
        ]);
        $this->assertDatabaseMissing('messages', [
            'conversation_id' => $c->id,
            'role' => 'system',
            'content' => 'Conversation returned to Legatus.',
        ]);
    }

    public function test_next_customer_request_is_processed_after_an_operator_reply(): void
    {
        $c = $this->conversation();
        $c->update(['channel' => 'web']);

        $this->post("/app/inbox/{$c->id}/reply", ['message' => 'I have answered the current question.'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $salesAgent = \Mockery::mock(SalesAgentService::class);
        $salesAgent->shouldReceive('reply')
            ->once()
            ->withArgs(fn ($agent, $text, $conversation): bool => $agent->is($c->agent)
                && $text === 'Please check these two products.'
                && $conversation->is($c))
            ->andReturn([
                'text' => 'I checked the new request.',
                'intent' => 'catalog_search',
                'confidence' => 1,
                'handoff' => false,
                'products' => [],
                'sources' => [],
                'tools_used' => ['search_products'],
            ]);
        $reply = (new ConversationEngine($salesAgent))->handle(
            $c->agent,
            'Please check these two products.',
            'web',
            $c->visitor_id,
        );

        $this->assertSame('I checked the new request.', $reply['text']);
        $this->assertDatabaseHas('messages', [
            'conversation_id' => $c->id,
            'role' => 'assistant',
            'content' => 'I checked the new request.',
        ]);
        $this->assertSame('ai', $c->fresh()->status);
    }

    public function test_resuming_ai_waits_for_the_customers_next_message(): void
    {
        $c = $this->conversation();
        $this->get('/app/inbox?conversation='.$c->id)
            ->assertOk()
            ->assertSee('AI paused')
            ->assertSee('Resume AI')
            ->assertSee('min-width:150px', false);
        $c->messages()->create(['role' => 'human', 'content' => 'The operator has answered the question.']);
        $assistantCount = $c->messages()->where('role', 'assistant')->count();

        $this->post("/app/inbox/{$c->id}/release")->assertRedirect();

        $this->assertSame('ai', $c->fresh()->status);
        $this->assertSame($assistantCount, $c->messages()->where('role', 'assistant')->count());
        $this->assertDatabaseHas('messages', [
            'conversation_id' => $c->id,
            'role' => 'system',
            'content' => 'Conversation returned to Legatus.',
        ]);
    }

    public function test_opening_a_conversation_does_not_pause_ai(): void
    {
        $c = $this->conversation();
        $c->update([
            'status' => 'ai',
            'assigned_to' => null,
            'handoff_reason' => null,
            'outcome' => null,
        ]);

        $this->get('/app/inbox?conversation='.$c->id)->assertOk();

        $this->assertDatabaseHas('conversations', [
            'id' => $c->id,
            'status' => 'ai',
            'assigned_to' => null,
            'handoff_reason' => null,
        ]);
    }

    public function test_operator_takeover_during_model_call_discards_the_ai_reply(): void
    {
        $c = $this->conversation();
        $c->update([
            'status' => 'ai',
            'assigned_to' => null,
            'handoff_reason' => null,
            'outcome' => null,
        ]);
        $agent = $c->agent;

        $service = \Mockery::mock(SalesAgentService::class);
        $service->shouldReceive('reply')->once()->andReturnUsing(function ($receivedAgent, $text, $conversation): array {
            $conversation->update([
                'status' => 'human',
                'assigned_to' => 'Demo Owner',
                'handoff_reason' => 'Manual operator takeover.',
            ]);

            return [
                'text' => 'This AI draft must never reach the customer.',
                'intent' => 'support',
                'confidence' => 1,
                'handoff' => false,
                'products' => [],
                'sources' => [],
                'tools_used' => [],
            ];
        });

        $result = (new ConversationEngine($service))->handle(
            $agent,
            'Can someone check this for me?',
            $c->channel,
            $c->visitor_id,
        );

        $this->assertTrue($result['handoff']);
        $this->assertSame(['human_queue'], $result['tools_used']);
        $this->assertNull($result['text']);
        $this->assertSame('human', $c->fresh()->status);
        $this->assertDatabaseMissing('messages', [
            'conversation_id' => $c->id,
            'role' => 'assistant',
            'content' => 'This AI draft must never reach the customer.',
        ]);
    }

    public function test_leaving_a_human_conversation_returns_it_to_ai_without_generating_a_reply(): void
    {
        $c = $this->conversation();
        $assistantCount = $c->messages()->where('role', 'assistant')->count();

        $this->post("/app/inbox/{$c->id}/close")->assertRedirect(route('inbox.index'));

        $this->assertDatabaseHas('conversations', [
            'id' => $c->id,
            'status' => 'ai',
            'assigned_to' => null,
        ]);
        $this->assertSame($assistantCount, $c->messages()->where('role', 'assistant')->count());
        $this->assertDatabaseHas('messages', [
            'conversation_id' => $c->id,
            'role' => 'system',
            'content' => 'Conversation returned to Legatus.',
        ]);
    }

    public function test_human_inbox_registers_automatic_ai_release_when_the_operator_leaves(): void
    {
        $c = $this->conversation();

        $this->get('/app/inbox?conversation='.$c->id)
            ->assertOk()
            ->assertSee('Close & resume AI', false)
            ->assertSee('const automaticReleaseUrl', false)
            ->assertSee("window.addEventListener('pagehide'", false)
            ->assertSee('navigator.sendBeacon(automaticReleaseUrl, data)', false);
    }

    public function test_reply_composer_is_rendered_immediately_after_the_message_list(): void
    {
        $c = $this->conversation();
        $content = $this->get('/app/inbox?conversation='.$c->id)->assertOk()->getContent();

        $this->assertGreaterThan(strpos($content, 'id="operator-message-list"'), strpos($content, 'id="operator-composer"'));
        $this->assertStringContainsString('id="operator-messages" style="flex:1;min-height:0;overflow:auto', $content);
        $this->assertStringContainsString('id="operator-composer" style="flex:0 0 auto', $content);
        $this->assertStringContainsString('grid-template-rows:minmax(0,1fr)', $content);
        $this->assertStringContainsString('id="conversation-workspace"', $content);
        $this->assertStringContainsString('style="min-width:0;min-height:0;overflow:hidden', $content);
    }

    public function test_operator_inbox_exposes_the_exact_products_linked_by_an_assistant_reply(): void
    {
        $c = $this->conversation();
        $message = $c->messages()->create([
            'role' => 'assistant',
            'content' => 'I selected this product.',
            'metadata' => ['products' => [[
                'id' => 77,
                'name' => 'Verified novel',
                'price' => 19.5,
                'url' => 'https://shop.example/products/verified-novel',
            ]]],
        ]);

        $response = $this->getJson("/app/inbox/{$c->id}/poll")->assertOk();
        $product = collect($response->json('messages'))->firstWhere('id', $message->id)['products'][0];

        $this->assertSame('Verified novel', $product['name']);
        $this->assertSame(19.5, $product['price']);
        $this->assertSame('https://shop.example/products/verified-novel', $product['url']);
        $this->get('/app/inbox?conversation='.$c->id)
            ->assertOk()
            ->assertSee('Open product ↗');
    }

    public function test_operator_inbox_shows_feedback_on_the_exact_assistant_reply_and_in_polling(): void
    {
        $conversation = $this->conversation();
        $helpful = $conversation->messages()->create([
            'role' => 'assistant',
            'content' => 'This reply was useful.',
            'feedback' => 'helpful',
        ]);
        $unhelpful = $conversation->messages()->create([
            'role' => 'assistant',
            'content' => 'This reply needs review.',
            'feedback' => 'unhelpful',
        ]);

        $this->get('/app/inbox?conversation='.$conversation->id)
            ->assertOk()
            ->assertSee('Customer marked this helpful')
            ->assertSee('Customer marked this unhelpful');

        $messages = collect($this->getJson("/app/inbox/{$conversation->id}/poll")
            ->assertOk()
            ->json('messages'));

        $this->assertSame('helpful', $messages->firstWhere('id', $helpful->id)['feedback']);
        $this->assertSame('unhelpful', $messages->firstWhere('id', $unhelpful->id)['feedback']);
    }

    public function test_meta_comment_replies_are_visibly_separate_from_private_chat_replies(): void
    {
        $privateConversation = $this->conversation();
        $agent = $privateConversation->agent;
        $commentConversation = $agent->conversations()->create([
            'visitor_id' => 'meta-comment:facebook:1:customer',
            'customer_name' => 'Facebook customer',
            'channel' => 'facebook_comment',
            'status' => 'ai',
            'intent' => 'product_search',
            'context' => [
                'source_type' => 'social_comment',
                'provider' => 'facebook',
                'reply_mode' => 'public_comment',
            ],
            'last_message_at' => now()->addSecond(),
        ]);
        $commentConversation->messages()->create([
            'role' => 'customer',
            'content' => 'Is this product available?',
        ]);
        $assistant = $commentConversation->messages()->create([
            'role' => 'assistant',
            'content' => 'Yes, this product is currently available.',
        ]);

        $this->get('/app/inbox?conversation='.$commentConversation->id)
            ->assertOk()
            ->assertSee('Meta comments')
            ->assertSee('Facebook · public Meta comment thread')
            ->assertSee('Facebook commenter · public comment')
            ->assertSee('Legatus · public reply on Facebook')
            ->assertSee('public-comment-bubble', false);

        $pollMessage = collect($this->getJson("/app/inbox/{$commentConversation->id}/poll")
            ->assertOk()
            ->assertJsonPath('public_comment', true)
            ->assertJsonPath('provider', 'facebook')
            ->json('messages'))
            ->firstWhere('id', $assistant->id);
        $this->assertSame('Legatus · public reply on Facebook', $pollMessage['display_role']);
        $this->assertTrue($pollMessage['public_comment']);

        $filtered = $this->get('/app/inbox?source=meta_comments')->assertOk();
        $filteredConversations = $filtered->viewData('conversations');
        $this->assertCount(1, $filteredConversations);
        $this->assertSame($commentConversation->id, $filteredConversations->first()->id);
    }
}
