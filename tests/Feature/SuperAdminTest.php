<?php

namespace Tests\Feature;

use App\Models\AgentRun;
use App\Models\Organization;
use App\Models\PaddleSubscription;
use App\Models\PlatformHealthIncident;
use App\Models\User;
use App\Services\LegatusSupportAssistant;
use App\Services\ReliabilityFixtureManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SuperAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::clear();
    }

    public function test_only_configured_email_can_open_super_admin(): void
    {
        $admin = User::factory()->create(['email' => 'pshamugia@gmail.com']);
        $regular = User::factory()->create(['email' => 'owner@example.com']);

        $this->get(route('super-admin.index'))->assertRedirect(route('login'));
        $this->actingAs($regular)->get(route('super-admin.index'))->assertForbidden();
        $this->actingAs($admin)->get(route('super-admin.index'))->assertOk();
    }

    public function test_platform_reliability_status_is_visible_only_in_super_admin(): void
    {
        $admin = User::factory()->create(['email' => 'pshamugia@gmail.com']);
        Cache::put('legatus:reliability:last:live', [
            'mode' => 'live',
            'healthy' => false,
            'checked_at' => '2026-10-18T12:00:00+04:00',
            'checks' => [
                ['name' => 'Live model evaluation', 'passed' => false],
                ['name' => 'Final response contract', 'passed' => true],
            ],
        ]);

        $this->actingAs($admin)->get(route('super-admin.index'))
            ->assertOk()
            ->assertSee('Platform system health')
            ->assertSee('Needs attention')
            ->assertSee('Live model evaluation')
            ->assertDontSee('Final response contract');
    }

    public function test_open_platform_incidents_are_visible_only_in_super_admin(): void
    {
        $admin = User::factory()->create(['email' => 'pshamugia@gmail.com']);
        PlatformHealthIncident::create([
            'incident_key' => 'meta.agent.42',
            'category' => 'meta_publishing',
            'severity' => 'critical',
            'status' => 'open',
            'title' => 'Meta publishing needs attention · Example Store',
            'summary' => 'One feed delivery requires review.',
            'context' => ['agent_id' => 42],
            'occurrences' => 1,
            'first_detected_at' => now(),
            'last_detected_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get(route('super-admin.index'))
            ->assertOk()
            ->assertSee('Meta publishing needs attention · Example Store')
            ->assertSee('One feed delivery requires review.');
        $this->assertStringContainsString('System Health & Alerts', $response->getContent());

        $regular = User::factory()->create(['email' => 'owner@example.com']);
        $this->actingAs($regular)->get(route('super-admin.index'))->assertForbidden();
    }

    public function test_openai_credit_incident_has_a_direct_billing_action_and_cost_is_labeled_as_an_estimate(): void
    {
        $admin = User::factory()->create(['email' => 'pshamugia@gmail.com']);
        PlatformHealthIncident::create([
            'incident_key' => 'openai.credit_exhausted',
            'category' => 'openai_credit',
            'severity' => 'critical',
            'status' => 'open',
            'title' => 'OpenAI API credit is exhausted',
            'summary' => 'The paying API organization needs credits.',
            'occurrences' => 1,
            'first_detected_at' => now(),
            'last_detected_at' => now(),
        ]);

        $this->actingAs($admin)->get(route('super-admin.index'))
            ->assertOk()
            ->assertSee('Add OpenAI credits')
            ->assertSee(config('legatus.openai_billing_url'), false)
            ->assertSee('not a package or credit balance')
            ->assertSee('internal alert threshold');
    }

    public function test_super_admin_sees_business_owner_package_and_subscription_dates(): void
    {
        config([
            'paddle.environment' => 'live',
            'paddle.prices.yearly' => 'pri_yearly',
        ]);
        $admin = User::factory()->create(['email' => 'pshamugia@gmail.com']);
        $owner = User::factory()->create(['name' => 'Business Owner', 'email' => 'owner@example.com']);
        $organization = Organization::create(['name' => 'Acme Store', 'slug' => 'acme-store']);
        $organization->users()->attach($owner, ['role' => 'owner']);
        PaddleSubscription::create([
            'organization_id' => $organization->id,
            'environment' => 'live',
            'paddle_subscription_id' => 'sub_live_123',
            'paddle_price_id' => 'pri_yearly',
            'status' => 'active',
            'current_period_ends_at' => now()->addYear(),
            'paddle_occurred_at' => now(),
        ]);

        $this->actingAs($admin)->get(route('super-admin.index'))
            ->assertOk()
            ->assertSee('Acme Store')
            ->assertSee('Business Owner')
            ->assertSee('owner@example.com')
            ->assertSee('$288 / year')
            ->assertSee('Active')
            ->assertSee('sub_live_123');
    }

    public function test_super_admin_search_filters_businesses(): void
    {
        $admin = User::factory()->create(['email' => 'pshamugia@gmail.com']);
        Organization::create(['name' => 'Visible Store', 'slug' => 'visible-store']);
        Organization::create(['name' => 'Hidden Store', 'slug' => 'hidden-store']);

        $this->actingAs($admin)->get(route('super-admin.index', ['search' => 'Visible']))
            ->assertOk()
            ->assertSee('Visible Store')
            ->assertDontSee('Hidden Store');
    }

    public function test_platform_reliability_fixture_is_not_counted_or_listed_as_a_business(): void
    {
        $admin = User::factory()->create(['email' => 'pshamugia@gmail.com']);
        Organization::create(['name' => 'Customer Store', 'slug' => 'customer-store']);
        app(ReliabilityFixtureManager::class)->provision();
        app(LegatusSupportAssistant::class)->bootstrap();

        $this->actingAs($admin)->get(route('super-admin.index'))
            ->assertOk()
            ->assertSee('Customer Store')
            ->assertDontSee('Legatus Reliability Fixture')
            ->assertDontSee('Internal Legatus website support workspace.')
            ->assertViewHas('metrics', fn (array $metrics): bool => $metrics['businesses'] === 1);
    }

    public function test_super_admin_sees_tenant_scoped_estimated_ai_spend_and_hybrid_usage(): void
    {
        config(['openai_costs.models' => [
            'gpt-5.6-luna' => ['input' => 0.20, 'cached_input' => 0.02, 'cache_write' => 0.25, 'output' => 1.20],
            'gpt-5.6-sol' => ['input' => 5.00, 'cached_input' => 0.50, 'cache_write' => 6.25, 'output' => 30.00],
        ]]);
        $admin = User::factory()->create(['email' => 'pshamugia@gmail.com']);
        $organization = Organization::create(['name' => 'Measured Store', 'slug' => 'measured-store']);
        $agent = $organization->agents()->create([
            'name' => 'Measured Assistant', 'slug' => 'measured-assistant',
            'business_name' => 'Measured Store', 'channels' => ['web'], 'settings' => [],
        ]);
        AgentRun::create([
            'agent_id' => $agent->id,
            'provider' => 'openai',
            'model' => 'gpt-5.6-sol',
            'status' => 'completed',
            'route' => 'primary_to_fallback',
            'fallback_reason' => 'structured_output_invalid',
            'input_tokens' => 1_100_000,
            'output_tokens' => 110_000,
            'model_usage' => [
                ['model' => 'gpt-5.6-luna', 'requests' => 1, 'input_tokens' => 1_000_000, 'cached_input_tokens' => 200_000, 'cache_write_tokens' => 100_000, 'output_tokens' => 100_000],
                ['model' => 'gpt-5.6-sol', 'requests' => 1, 'input_tokens' => 100_000, 'cached_input_tokens' => 0, 'cache_write_tokens' => 0, 'output_tokens' => 10_000],
            ],
        ]);

        $this->actingAs($admin)->get(route('super-admin.index'))
            ->assertOk()
            ->assertSee('Estimated AI spend')
            ->assertSee('$1.0890')
            ->assertSee('1 Luna · 1 Sol requests · 1 fallback turns')
            ->assertSee('No business is automatically blocked by this dashboard.');
    }

    public function test_super_admin_can_expand_the_previous_twelve_months_of_ai_spend(): void
    {
        config(['openai_costs.models' => [
            'history-model' => ['input' => 1.00, 'cached_input' => 1.00, 'cache_write' => 1.00, 'output' => 1.00],
        ]]);
        $admin = User::factory()->create(['email' => 'pshamugia@gmail.com']);
        $organization = Organization::create(['name' => 'History Store', 'slug' => 'history-store']);
        $agent = $organization->agents()->create([
            'name' => 'History Assistant', 'slug' => 'history-assistant',
            'business_name' => 'History Store', 'channels' => ['web'], 'settings' => [],
        ]);
        $previousMonth = now()->startOfMonth()->subMonthNoOverflow()->addDay();
        AgentRun::create([
            'agent_id' => $agent->id, 'provider' => 'openai', 'model' => 'history-model',
            'status' => 'completed', 'route' => 'primary', 'input_tokens' => 1_000_000,
            'output_tokens' => 0, 'created_at' => $previousMonth,
        ]);
        AgentRun::create([
            'agent_id' => $agent->id, 'provider' => 'openai', 'model' => 'history-model',
            'status' => 'completed', 'route' => 'primary', 'input_tokens' => 2_000_000,
            'output_tokens' => 0,
        ]);
        $supportAgent = $organization->agents()->create([
            'name' => 'Internal Support', 'slug' => 'history-support',
            'business_name' => 'Internal Support', 'channels' => ['web'],
            'settings' => ['assistant_mode' => 'platform_support'],
        ]);
        AgentRun::create([
            'agent_id' => $supportAgent->id, 'provider' => 'openai', 'model' => 'history-model',
            'status' => 'completed', 'route' => 'primary', 'input_tokens' => 10_000_000,
            'output_tokens' => 0, 'created_at' => $previousMonth,
        ]);

        $this->actingAs($admin)->get(route('super-admin.index'))
            ->assertOk()
            ->assertSee('Estimated AI spend · current month')
            ->assertSee('Previous 12 months')
            ->assertSee('<details class="ai-history">', false)
            ->assertSee($previousMonth->format('F Y'))
            ->assertViewHas('metrics', fn (array $metrics): bool => $metrics['ai_month_usd'] === 2.0)
            ->assertViewHas('aiMonthlyHistory', fn (array $history): bool => count($history) === 12
                && $history[0]['usd'] === 1.0
                && $history[1]['usd'] === 0.0);
    }

    public function test_super_admin_can_grant_and_revoke_complimentary_business_access(): void
    {
        config([
            'paddle.billing_enforced' => true,
            'paddle.client_token' => 'live_token',
            'paddle.prices' => ['monthly' => 'pri_1', 'six_months' => 'pri_2', 'yearly' => 'pri_3'],
        ]);
        $admin = User::factory()->create(['email' => 'pshamugia@gmail.com']);
        $owner = User::factory()->create(['email' => 'friend@example.com']);
        $organization = Organization::create(['name' => 'Gift Store', 'slug' => 'gift-store']);
        $organization->users()->attach($owner, ['role' => 'owner']);
        $organization->agents()->create(['name' => 'Gift Assistant', 'slug' => 'gift-assistant', 'business_name' => 'Gift Store', 'channels' => ['web'], 'settings' => []]);

        $this->actingAs($owner)->get('/app')->assertRedirect(route('billing.index'));
        $this->actingAs($admin)->post(route('super-admin.access.grant', $organization), [
            'duration' => '6_months',
            'reason' => 'Gift from Legatus',
        ])->assertRedirect();

        $grant = $organization->billingAccessGrants()->active()->firstOrFail();
        $this->assertSame('Gift from Legatus', $grant->reason);
        $this->assertTrue($grant->expires_at->between(now()->addMonths(6)->subMinute(), now()->addMonths(6)->addMinute()));
        $this->actingAs($owner)->get('/app')->assertOk();
        $this->actingAs($admin)->get(route('super-admin.index'))->assertSee('Gift from Legatus')->assertSee('Complimentary');

        $this->actingAs($admin)->delete(route('super-admin.access.revoke', $organization))->assertRedirect();
        $this->assertNull($organization->billingAccessGrants()->active()->first());
        $this->actingAs($owner)->get('/app')->assertRedirect(route('billing.index'));
    }

    public function test_regular_user_cannot_manage_complimentary_access(): void
    {
        $regular = User::factory()->create(['email' => 'owner@example.com']);
        $organization = Organization::create(['name' => 'Protected Store', 'slug' => 'protected-store']);

        $this->actingAs($regular)->post(route('super-admin.access.grant', $organization), [
            'duration' => 'lifetime',
        ])->assertForbidden();
        $this->assertDatabaseCount('billing_access_grants', 0);
    }

    public function test_super_admin_sees_live_runway_balance_capacity_and_outstanding_business_credits(): void
    {
        config(['services.runway.key' => 'runway-test-key']);
        Http::fake([
            'https://api.dev.runwayml.com/v1/organization' => Http::response([
                'creditBalance' => 850,
                'tier' => [],
                'usage' => [],
            ]),
        ]);
        $admin = User::factory()->create(['email' => 'pshamugia@gmail.com']);
        $organization = Organization::create(['name' => 'Reel Store', 'slug' => 'reel-store']);
        $organization->reelCreditLedger()->create([
            'amount' => 17,
            'type' => 'purchase',
            'reference' => 'paddle:test-runway-dashboard',
        ]);

        $this->actingAs($admin)->get(route('super-admin.index'))
            ->assertOk()
            ->assertSee('Runway balance')
            ->assertSee('850')
            ->assertSee('$8.50')
            ->assertSee('Estimated 5-second multi-shot Reels')
            ->assertSee('13')
            ->assertSee('Business Reel credits')
            ->assertSee('17');

        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && $request->url() === 'https://api.dev.runwayml.com/v1/organization'
            && $request->hasHeader('Authorization', 'Bearer runway-test-key'));
    }

    public function test_runway_failure_does_not_break_super_admin_dashboard(): void
    {
        config(['services.runway.key' => 'runway-test-key']);
        Http::fake([
            'https://api.dev.runwayml.com/v1/organization' => Http::response(['error' => 'temporary'], 503),
        ]);
        $admin = User::factory()->create(['email' => 'pshamugia@gmail.com']);

        $this->actingAs($admin)->get(route('super-admin.index'))
            ->assertOk()
            ->assertSee('Runway balance')
            ->assertSee('Unavailable');
    }

    public function test_super_admin_sees_immediate_critical_runway_warning_with_the_real_balance(): void
    {
        config(['services.runway.key' => 'runway-test-key']);
        Http::fake([
            'https://api.dev.runwayml.com/v1/organization' => Http::response(['creditBalance' => 42]),
        ]);
        $admin = User::factory()->create(['email' => 'pshamugia@gmail.com']);
        $organization = Organization::create(['name' => 'Reel Store', 'slug' => 'reel-store-alert']);
        $organization->reelCreditLedger()->create([
            'amount' => 9,
            'type' => 'purchase',
            'reference' => 'paddle:test-runway-low-balance',
        ]);

        $this->actingAs($admin)->get(route('super-admin.index'))
            ->assertOk()
            ->assertSee('Runway cannot generate any Reel')
            ->assertSee('42 credits remain')
            ->assertSee('585')
            ->assertSee('Legatus Runway Dev project')
            ->assertSee('Runway balance');
    }

    public function test_only_super_admin_can_read_isolated_legatus_support_conversations(): void
    {
        $admin = User::factory()->create(['email' => 'pshamugia@gmail.com']);
        $regular = User::factory()->create(['email' => 'owner@example.com']);
        $support = app(LegatusSupportAssistant::class)->bootstrap();
        $conversation = $support->conversations()->create([
            'visitor_id' => 'private-support-visitor',
            'channel' => 'widget',
            'status' => 'ai',
            'last_message_at' => now(),
        ]);
        $conversation->messages()->create(['role' => 'customer', 'content' => 'How does Legatus pricing work?']);
        $conversation->messages()->create(['role' => 'assistant', 'content' => 'Here are the verified Legatus plans.']);

        $otherOrganization = Organization::create(['name' => 'Other Business', 'slug' => 'other-business']);
        $otherAgent = $otherOrganization->agents()->create([
            'name' => 'Other Assistant', 'slug' => 'other-assistant', 'business_name' => 'Other Business',
            'channels' => ['web'], 'settings' => [],
        ]);
        $otherConversation = $otherAgent->conversations()->create([
            'visitor_id' => 'other-private-visitor', 'channel' => 'widget', 'status' => 'ai', 'last_message_at' => now(),
        ]);
        $otherConversation->messages()->create(['role' => 'customer', 'content' => 'Other tenant secret']);

        $this->get(route('super-admin.support-conversations'))->assertRedirect(route('login'));
        $this->actingAs($regular)->get(route('super-admin.support-conversations'))->assertForbidden();
        $this->actingAs($admin)->get(route('super-admin.index'))
            ->assertOk()
            ->assertSee('Support conversations');
        $this->actingAs($admin)->get(route('super-admin.support-conversations', ['conversation' => $conversation->id]))
            ->assertOk()
            ->assertSee('How does Legatus pricing work?')
            ->assertSee('Here are the verified Legatus plans.')
            ->assertSee('data-scroll-region="conversation-messages"', false)
            ->assertSee('.messages{flex:1;min-height:0;', false)
            ->assertDontSee('Other tenant secret')
            ->assertDontSee('private-support-visitor');
        $this->actingAs($admin)->get(route('super-admin.support-conversations', ['conversation' => $otherConversation->id]))
            ->assertNotFound();
    }
}
