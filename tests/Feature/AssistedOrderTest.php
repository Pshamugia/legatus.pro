<?php

namespace Tests\Feature;

use App\Jobs\SendAssistedOrderRequest;
use App\Models\Agent;
use App\Models\AssistedOrderRequest;
use App\Models\User;
use App\Services\AssistedOrderInterpreter;
use App\Services\AssistedOrderService;
use App\Services\ConversationEngine;
use App\Services\SalesAgentService;
use App\Services\SalesToolbox;
use App\Support\PrivacyRedactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AssistedOrderTest extends TestCase
{
    use RefreshDatabase;

    private Agent $agent;
    private $conversation;
    private $product;
    private array $next = [];
    private float $price = 14;
    private bool $available = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Queue::fake();
        $this->agent = Agent::firstOrFail();
        $this->agent->update(['settings' => array_merge($this->agent->settings ?? [], [
            'order_intake_enabled' => true, 'order_intake_email' => 'business@example.com',
        ])]);
        $this->product = $this->agent->products()->create([
            'name' => 'Verified item', 'sku' => 'ASSISTED-ITEM', 'price' => 14, 'stock' => 8, 'is_active' => true,
            'metadata' => ['product_url' => 'https://shop.example/item'],
        ]);
        $this->conversation = $this->agent->conversations()->create([
            'visitor_id' => 'assisted-customer', 'customer_name' => 'Customer', 'channel' => 'facebook', 'status' => 'ai',
            'context' => ['last_catalog_product_ids' => [$this->product->id]],
        ]);
        $this->mock(AssistedOrderInterpreter::class)->shouldReceive('interpret')->andReturnUsing(fn () => $this->next);
        $this->mock(SalesToolbox::class)->shouldReceive('execute')->withArgs(fn ($name, $args, $agent, $conversation) =>
            $name === 'check_stock' && $agent->id === $this->agent->id && $args['product_id'] === $this->product->id)
            ->andReturnUsing(fn () => ['ok' => true, 'available' => $this->available, 'name' => $this->product->name, 'price' => $this->price]);
    }

    private function turn(string $text, array $decision, bool $storeReply = true): ?array
    {
        $this->next = $decision + ['action' => 'assist', 'evidence' => $text, 'language' => 'en', 'items' => [], 'name' => null, 'email' => null, 'phone' => null, 'address' => null];
        $message = $this->conversation->messages()->create(['role' => 'customer', 'content' => PrivacyRedactor::text($text)]);
        $reply = app(AssistedOrderService::class)->respond($this->agent, $this->conversation, $message, $text);
        if ($storeReply && filled($reply['text'] ?? null)) {
            $this->conversation->messages()->create(['role' => 'assistant', 'content' => PrivacyRedactor::text($reply['text'])]);
        }
        return $reply;
    }

    private function prepare(bool $storeReply = true): array
    {
        return $this->turn('I cannot use checkout. Ana Test, +995555123456, ana@example.com, Tbilisi, Example Street 12.', [
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
            'name' => 'Ana Test', 'phone' => '+995555123456', 'email' => 'ana@example.com', 'address' => 'Tbilisi, Example Street 12',
        ], $storeReply);
    }

    public function test_purchase_first_returns_verified_website_link_without_collecting_or_sending_contacts(): void
    {
        $reply = $this->turn('I want to buy this.', ['action' => 'purchase', 'items' => [['product_id' => $this->product->id, 'quantity' => 1]]]);
        $this->assertStringContainsString('https://shop.example/item', $reply['text']);
        $this->assertStringNotContainsString('phone', $reply['text']);
        Queue::assertNothingPushed();
        $this->assertNull(AssistedOrderRequest::first()->confirmed_at);
    }

    public function test_request_is_encrypted_and_requires_a_separate_confirmation_after_displayed_summary(): void
    {
        $reply = $this->prepare();
        $this->assertStringContainsString('14.00', $reply['text']);
        $this->assertStringContainsString('Do you authorize', $reply['text']);
        $request = AssistedOrderRequest::firstOrFail();
        $raw = DB::table('assisted_order_requests')->value('payload');
        $this->assertStringNotContainsString('ana@example.com', $raw);
        $this->assertStringNotContainsString('Example Street', $raw);
        $this->assertSame('awaiting_confirmation', $request->status);
        Queue::assertNothingPushed();
        $reply = $this->turn('Yes, send my request and details to the business.', ['action' => 'confirm']);
        $this->assertTrue($reply['handoff']);
        $this->assertStringContainsString('not yet a placed order', $reply['text']);
        $this->assertSame('queued', $request->fresh()->status);
        $this->assertSame('human', $this->conversation->fresh()->status);
        Queue::assertPushed(SendAssistedOrderRequest::class, 1);
    }

    public function test_invented_contact_fields_and_missing_customer_evidence_cannot_submit(): void
    {
        $reply = $this->turn('Help me buy this.', [
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
            'email' => 'invented@example.com', 'phone' => '+995555123456', 'name' => 'Invented', 'address' => 'Imaginary Street 1',
        ]);
        $this->assertStringContainsString('Please provide', $reply['text']);
        $this->assertEmpty(AssistedOrderRequest::first()->payload['contact'] ?? []);
        $this->turn('No.', ['action' => 'confirm', 'evidence' => 'Yes, send it.']);
        $this->assertNull(AssistedOrderRequest::first()->confirmed_at);
        Queue::assertNothingPushed();
    }

    public function test_confirmation_without_a_persisted_summary_does_not_submit(): void
    {
        $this->prepare(false);
        $this->turn('Yes, send it.', ['action' => 'confirm']);
        $this->assertSame('awaiting_confirmation', AssistedOrderRequest::first()->status);
        Queue::assertNothingPushed();
    }

    public function test_price_change_requires_an_updated_summary_and_new_confirmation(): void
    {
        $this->prepare();
        $this->price = 18;
        $reply = $this->turn('Yes, send it.', ['action' => 'confirm']);
        $this->assertStringContainsString('18.00', $reply['text']);
        $this->assertSame('awaiting_confirmation', AssistedOrderRequest::first()->status);
        Queue::assertNothingPushed();
        $this->turn('Yes, send the updated request.', ['action' => 'confirm']);
        Queue::assertPushed(SendAssistedOrderRequest::class, 1);
    }

    public function test_unavailable_stock_cancel_and_human_takeover_do_not_send(): void
    {
        $this->prepare();
        $this->available = false;
        $reply = $this->turn('Yes, send it.', ['action' => 'confirm']);
        $this->assertStringContainsString('Nothing was submitted', $reply['text']);
        $this->turn('Cancel the request.', ['action' => 'cancel']);
        $this->assertNull(AssistedOrderRequest::first()->payload);
        $this->conversation->update(['status' => 'human']);
        $reply = $this->turn('Yes, send it.', ['action' => 'confirm']);
        $this->assertTrue($reply['silent']);
        Queue::assertNothingPushed();
    }

    public function test_public_comments_and_other_tenant_products_are_not_accepted(): void
    {
        $reply = $this->turn('Buy this.', ['items' => [['product_id' => 999999, 'quantity' => 1]]]);
        $this->assertStringContainsString('verify', $reply['text']);
        $this->assertEmpty(AssistedOrderRequest::first()->payload['items'] ?? []);
        $this->conversation->update(['channel' => 'facebook_comment']);
        $this->assertNull($this->turn('Help me buy.', ['action' => 'assist']));
        Queue::assertNothingPushed();
    }

    public function test_mail_has_contact_source_and_conversation_link_and_is_sent_at_most_once(): void
    {
        $this->prepare();
        $this->turn('Yes, send my request.', ['action' => 'confirm']);
        $request = AssistedOrderRequest::firstOrFail();
        Mail::shouldReceive('raw')->once()->withArgs(function ($body, $configure): bool {
            $this->assertStringContainsString('ana@example.com', $body);
            $this->assertStringContainsString('Tbilisi, Example Street 12', $body);
            $this->assertStringContainsString('Customer confirmation: Yes, send my request.', $body);
            $this->assertStringContainsString('conversation='.$this->conversation->id, $body);
            $mail = new \Illuminate\Mail\Message(new \Symfony\Component\Mime\Email());
            $configure($mail);
            $this->assertSame('business@example.com', $mail->getSymfonyMessage()->getTo()[0]->getAddress());
            return true;
        })->andReturn(null);
        (new SendAssistedOrderRequest($request->id))->handle();
        (new SendAssistedOrderRequest($request->id))->handle();
        $this->assertSame('sent', $request->fresh()->status);
    }

    public function test_ambiguous_email_failure_is_not_automatically_retried(): void
    {
        $this->prepare();
        $this->turn('Yes, send it.', ['action' => 'confirm']);
        $request = AssistedOrderRequest::firstOrFail();
        Mail::shouldReceive('raw')->once()->andThrow(new \RuntimeException('Connection interrupted'));
        (new SendAssistedOrderRequest($request->id))->handle();
        (new SendAssistedOrderRequest($request->id))->handle();
        $this->assertSame('unknown', $request->fresh()->status);
        $this->actingAs(User::first())->get(route('inbox.index', ['conversation' => $this->conversation->id]))
            ->assertOk()->assertSee('Confirmed order request')->assertSee('ana@example.com')->assertSee('unknown');
    }

    public function test_shared_engine_persists_summary_then_replays_confirmation_without_a_duplicate(): void
    {
        $this->prepare();
        $this->next = ['action' => 'confirm', 'evidence' => 'Yes, send it.', 'language' => 'en', 'items' => []];
        $this->mock(SalesAgentService::class)->shouldNotReceive('reply');
        $engine = app(ConversationEngine::class);
        $id = (string) \Illuminate\Support\Str::uuid();
        $first = $engine->handle($this->agent, 'Yes, send it.', 'facebook', $this->conversation->visitor_id, $id);
        $again = $engine->handle($this->agent, 'Yes, send it.', 'facebook', $this->conversation->visitor_id, $id);
        $this->assertTrue($first['handoff']);
        $this->assertSame($first['text'], $again['text']);
        Queue::assertPushed(SendAssistedOrderRequest::class, 1);
    }

    public function test_expired_contact_payload_is_removed(): void
    {
        $this->prepare();
        AssistedOrderRequest::first()->update(['expires_at' => now()->subMinute()]);
        $this->artisan('legatus:order-intake --dispatch')->assertSuccessful();
        $this->assertNull(AssistedOrderRequest::first()->payload);
        $this->assertSame('expired', AssistedOrderRequest::first()->status);
    }

    public function test_contact_details_can_arrive_in_separate_turns_and_corrections_require_new_confirmation(): void
    {
        $this->turn('Help me buy it. Ana Test, ana@example.com', [
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]], 'name' => 'Ana Test', 'email' => 'ana@example.com',
        ]);
        $reply = $this->turn('+995555123456, Tbilisi, Example Street 12', [
            'action' => 'update', 'phone' => '+995555123456', 'address' => 'Tbilisi, Example Street 12',
        ]);
        $this->assertStringContainsString('Do you authorize', $reply['text']);
        $this->turn('Yes, but send it to Tbilisi, Other Street 99', ['action' => 'confirm', 'address' => 'Tbilisi, Other Street 99']);
        Queue::assertNothingPushed();
        $this->assertSame('Tbilisi, Other Street 99', AssistedOrderRequest::first()->payload['contact']['address']);
        $this->turn('Yes, send the corrected request.', ['action' => 'confirm']);
        Queue::assertPushed(SendAssistedOrderRequest::class, 1);
    }

    public function test_disabled_feature_and_missing_recipient_do_not_collect_data(): void
    {
        $this->agent->update(['settings' => ['order_intake_enabled' => true]]);
        $this->assertNull($this->turn('Help me buy.', []));
        $this->assertDatabaseCount('assisted_order_requests', 0);
        $this->agent->update(['settings' => ['order_intake_enabled' => false, 'order_intake_email' => 'business@example.com']]);
        $this->assertNull($this->turn('Help me buy.', []));
        Queue::assertNothingPushed();
    }

    public function test_customer_request_is_not_visible_in_another_tenants_inbox(): void
    {
        $this->prepare();
        $this->turn('Yes, send it.', ['action' => 'confirm']);
        $other = \App\Models\Organization::create(['name' => 'Other business', 'slug' => 'other-intake']);
        $other->agents()->create(['name' => 'Other assistant', 'slug' => 'other-intake', 'business_name' => 'Other business']);
        $user = User::factory()->create();
        $user->organizations()->attach($other->id, ['role' => 'owner']);
        $this->actingAs($user)->get(route('inbox.index', ['conversation' => $this->conversation->id]))
            ->assertOk()->assertDontSee('ana@example.com')->assertDontSee('Example Street');
    }

    public function test_business_owner_can_configure_intake_without_changing_other_settings(): void
    {
        $this->artisan('legatus:order-intake', ['agent' => $this->agent->id, '--enable' => true, '--email' => 'orders@example.com'])->assertSuccessful();
        $this->assertSame('orders@example.com', data_get($this->agent->fresh()->settings, 'order_intake_email'));
        $this->artisan('legatus:order-intake', ['agent' => $this->agent->id, '--disable' => true])->assertSuccessful();
        $this->assertFalse(data_get($this->agent->fresh()->settings, 'order_intake_enabled'));
        $this->actingAs(User::first())->get('/app/settings')->assertOk()->assertSee('Assisted order requests')->assertSee('Order request recipient');
    }
}
