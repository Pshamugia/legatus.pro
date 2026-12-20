<?php

namespace Tests\Feature;

use App\Jobs\PrepareWriterAnniversary;
use App\Jobs\PublishWriterAnniversaryPost;
use App\Models\Organization;
use App\Models\Product;
use App\Models\User;
use App\Services\KnowledgeIngestionService;
use App\Services\LinkedInClient;
use App\Services\MetaGraphClient;
use App\Services\PublicProductAvailabilityVerifier;
use App\Services\ThreadsClient;
use App\Services\WriterAnniversaryCardDesigner;
use App\Services\WriterAnniversaryDiscovery;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class WriterAnniversaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_feature_is_hidden_and_protected_until_granted_to_the_tenant(): void
    {
        [$user, $agent] = $this->tenant('ordinary-shop');

        $this->actingAs($user)->get(route('social-media.index'))->assertOk()->assertDontSee('Today');
        $this->actingAs($user)->put(route('social-media.writer-anniversary.update'), [
            'enabled' => 0, 'posting_time' => '10:00', 'timezone' => 'Asia/Tbilisi',
        ])->assertNotFound();

        $this->artisan('legatus:writer-anniversary-access', ['agent' => $agent->id])->assertSuccessful();
        $this->actingAs($user)->get(route('social-media.index'))->assertOk()->assertSee('Today');

        $agent->writerAnniversarySchedule()->create([
            'enabled' => true,
            'posting_time' => '10:00',
            'timezone' => 'Asia/Tbilisi',
            'last_error' => 'HTTP 503 <!DOCTYPE html> provider-token=must-not-leak',
        ]);
        $this->actingAs($user)->get(route('social-media.index'))->assertOk()
            ->assertSee('Today could not complete its last research attempt. Legatus will try again automatically.')
            ->assertDontSee('DOCTYPE html')
            ->assertDontSee('must-not-leak');
    }

    public function test_entitled_tenant_can_enable_its_own_daily_schedule(): void
    {
        [$user, $agent] = $this->tenant('bukinistebi');
        $this->grant($agent);
        $this->connection($agent, 'facebook');

        $this->actingAs($user)->put(route('social-media.writer-anniversary.update'), [
            'enabled' => 1, 'posting_time' => '09:15', 'timezone' => 'Asia/Tbilisi',
        ])->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas('social_success', 'Today is enabled. A post will be prepared every day at the selected time.');

        $this->assertDatabaseHas('writer_anniversary_schedules', [
            'agent_id' => $agent->id, 'enabled' => true, 'posting_time' => '09:15', 'timezone' => 'Asia/Tbilisi',
        ]);
    }

    public function test_due_dispatch_is_queued_once_per_day(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-17 10:05:00', 'UTC'), function (): void {
            [, $agent] = $this->tenant('bukinistebi-dispatch');
            $this->grant($agent);
            $schedule = $agent->writerAnniversarySchedule()->create([
                'enabled' => true, 'posting_time' => '10:00', 'timezone' => 'UTC',
            ]);
            Queue::fake();

            $this->artisan('legatus:dispatch-writer-anniversaries')->assertSuccessful();
            $this->artisan('legatus:dispatch-writer-anniversaries')->assertSuccessful();

            Queue::assertPushed(PrepareWriterAnniversary::class, 1);
            Queue::assertPushed(fn (PrepareWriterAnniversary $job) => $job->scheduleId === $schedule->id
                && $job->anniversaryDate === '2026-12-17');
        });
    }

    public function test_discovery_accepts_only_a_quote_present_word_for_word_in_a_cited_trusted_source(): void
    {
        [, $agent] = $this->tenant('research');
        $this->product($agent, 'Test Writer', 'Verified Book');
        config()->set('services.openai.key', 'test-key');
        config()->set('services.openai.model', 'test-model');
        $wikidata = ['results' => ['bindings' => [[
                'person' => ['value' => 'http://www.wikidata.org/entity/Q42'],
                'personLabel' => ['value' => 'Test Writer'],
                'birth' => ['value' => '1900-12-17T00:00:00Z'],
                'death' => ['value' => '1980-01-01T00:00:00Z'],
                'isGeorgian' => ['value' => 'false'],
            ]]]];
        Http::fake([
            'https://query.wikidata.org/*' => Http::sequence()
                ->push('<!DOCTYPE html> temporarily unavailable', 503)
                ->push($wikidata)
                ->push($wikidata),
            'https://api.openai.com/v1/responses' => Http::response([
                'output' => [
                    ['type' => 'web_search_call', 'action' => ['sources' => [['url' => 'https://www.gutenberg.org/files/42/42-h/42-h.htm']]]],
                    ['type' => 'message', 'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'quote' => 'A precisely verified sentence.', 'language' => 'en',
                            'source_url' => 'https://www.gutenberg.org/files/42/42-h/42-h.htm',
                            'source_title' => 'Project Gutenberg edition',
                        ]),
                    ]]],
                ],
            ]),
        ]);
        $ingestion = Mockery::mock(KnowledgeIngestionService::class);
        $ingestion->shouldReceive('fetchPublicUrl')->once()->andReturn(
            new Response(new PsrResponse(200, ['Content-Type' => 'text/html'], '<p>A precisely verified sentence.</p>'))
        );

        $result = (new WriterAnniversaryDiscovery($ingestion))->discover($agent, CarbonImmutable::parse('2026-12-17'));

        $this->assertSame('A precisely verified sentence.', $result['quote']);
        $this->assertSame('Verified Book', $result['product_title']);
        $this->assertSame('birth', $result['event_type']);
        $this->assertSame(126, $result['years_ago']);
        $this->assertTrue(data_get($result, 'source_payload.quote_verification.exact_text_match'));
        $this->assertSame(2, collect(Http::recorded())->filter(
            fn (array $pair): bool => str_starts_with($pair[0]->url(), 'https://query.wikidata.org/')
        )->count());
        Http::assertSent(function ($request): bool {
            if (! str_starts_with($request->url(), 'https://query.wikidata.org/')) {
                return false;
            }

            $query = (string) $request['query'];

            return str_contains($query, 'VALUES ?catalogAuthorName') && str_contains($query, 'Test Writer');
        });

        $missingQuote = Mockery::mock(KnowledgeIngestionService::class);
        $missingQuote->shouldReceive('fetchPublicUrl')->once()->andReturn(
            new Response(new PsrResponse(200, ['Content-Type' => 'text/html'], '<p>Different source text.</p>'))
        );
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No candidate had a quote that could be verified word-for-word');
        (new WriterAnniversaryDiscovery($missingQuote))->discover($agent, CarbonImmutable::parse('2026-12-17'));
    }

    public function test_failed_prepare_persists_only_a_safe_error_code(): void
    {
        [, $agent] = $this->tenant('safe-today-failure');
        $this->grant($agent);
        $schedule = $agent->writerAnniversarySchedule()->create([
            'enabled' => true, 'posting_time' => '10:00', 'timezone' => 'UTC',
        ]);

        (new PrepareWriterAnniversary($schedule->id, '2026-12-17'))->failed(
            new \RuntimeException('HTTP 503 <!DOCTYPE html> provider-token=must-not-leak')
        );

        $this->assertSame('writer_research_failed', $schedule->fresh()->last_error);
    }

    public function test_discovery_accepts_a_catalogue_authors_death_anniversary(): void
    {
        [, $agent] = $this->tenant('death-research');
        $this->product($agent, 'Death Writer', 'Remembered Book');
        config()->set('services.openai.key', 'test-key');
        config()->set('services.openai.model', 'test-model');
        Http::fake([
            'https://query.wikidata.org/*' => Http::response(['results' => ['bindings' => [[
                'person' => ['value' => 'http://www.wikidata.org/entity/Q84'],
                'personLabel' => ['value' => 'Death Writer'],
                'birth' => ['value' => '1900-01-01T00:00:00Z'],
                'death' => ['value' => '1980-12-17T00:00:00Z'],
                'isGeorgian' => ['value' => 'false'],
            ]]]]),
            'https://api.openai.com/v1/responses' => Http::response([
                'output' => [
                    ['type' => 'web_search_call', 'action' => ['sources' => [['url' => 'https://www.gutenberg.org/files/84/84-h/84-h.htm']]]],
                    ['type' => 'message', 'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'quote' => 'A remembered verified sentence.', 'language' => 'en',
                            'source_url' => 'https://www.gutenberg.org/files/84/84-h/84-h.htm',
                            'source_title' => 'Project Gutenberg edition',
                        ]),
                    ]]],
                ],
            ]),
        ]);
        $ingestion = Mockery::mock(KnowledgeIngestionService::class);
        $ingestion->shouldReceive('fetchPublicUrl')->once()->andReturn(
            new Response(new PsrResponse(200, ['Content-Type' => 'text/html'], '<p>A remembered verified sentence.</p>'))
        );

        $result = (new WriterAnniversaryDiscovery($ingestion))->discover($agent, CarbonImmutable::parse('2026-12-17'));

        $this->assertSame('death', $result['event_type']);
        $this->assertSame(1980, $result['event_year']);
        $this->assertSame(46, $result['years_ago']);
        Http::assertSent(fn ($request): bool => str_starts_with($request->url(), 'https://query.wikidata.org/')
            && str_contains((string) $request['query'], 'BOUND(?death)'));
    }

    public function test_discovery_does_not_research_the_internet_without_an_in_stock_catalogue_author(): void
    {
        [, $agent] = $this->tenant('empty-catalogue');
        $this->product($agent, 'Test Writer', 'Sold Out Book', 0);
        Http::fake();

        $result = (new WriterAnniversaryDiscovery(Mockery::mock(KnowledgeIngestionService::class)))
            ->discover($agent, CarbonImmutable::parse('2026-12-17'));

        $this->assertSame([], $result);
        Http::assertNothingSent();
    }

    public function test_prepare_creates_one_audited_post_for_every_active_provider(): void
    {
        [, $agent] = $this->tenant('bukinistebi-prepare');
        $this->grant($agent);
        $this->connection($agent, 'facebook');
        $this->connection($agent, 'instagram');
        $schedule = $agent->writerAnniversarySchedule()->create([
            'enabled' => true, 'posting_time' => '10:00', 'timezone' => 'Asia/Tbilisi',
        ]);
        $product = $this->product($agent, 'Test Writer', 'Verified Book');
        $discovery = Mockery::mock(WriterAnniversaryDiscovery::class);
        $discovery->shouldReceive('discover')->once()->andReturn($this->writer($product));
        $cards = Mockery::mock(WriterAnniversaryCardDesigner::class);
        $cards->shouldReceive('render')->once()->andReturn('https://legatus.test/social-media/card.jpg');
        $availability = Mockery::mock(PublicProductAvailabilityVerifier::class);
        $availability->shouldReceive('verify')->once()->withArgs(fn (Product $candidate) => $candidate->is($product))->andReturn(true);
        Queue::fake();

        (new PrepareWriterAnniversary($schedule->id, '2026-12-17'))->handle($discovery, $cards, $availability);

        $this->assertDatabaseCount('writer_anniversary_posts', 2);
        $this->assertDatabaseHas('writer_anniversary_posts', [
            'agent_id' => $agent->id, 'provider' => 'facebook', 'wikidata_id' => 'Q42', 'status' => 'queued',
        ]);
        $caption = $schedule->posts()->firstOrFail()->caption;
        $this->assertStringContainsString('📚 დღეს', $caption);
        $this->assertStringContainsString('ამ რიცხვში 126 წლის წინ დაიბადა Test Writer', $caption);
        $this->assertStringContainsString('Verified Book', $caption);
        $this->assertStringContainsString('https://shop.example/books/verified-book', $caption);
        $this->assertStringNotContainsString('ციტატის წყარო', $caption);
        $this->assertStringNotContainsString('wikidata.org', $caption);
        $this->assertStringNotContainsString('gutenberg.org', $caption);
        Queue::assertPushed(PublishWriterAnniversaryPost::class, 2);
    }

    public function test_prepare_describes_a_death_anniversary_as_years_ago(): void
    {
        [, $agent] = $this->tenant('bukinistebi-death');
        $this->grant($agent);
        $this->connection($agent, 'facebook');
        $schedule = $agent->writerAnniversarySchedule()->create([
            'enabled' => true, 'posting_time' => '10:00', 'timezone' => 'Asia/Tbilisi',
        ]);
        $product = $this->product($agent, 'Test Writer', 'Verified Book');
        $discovery = Mockery::mock(WriterAnniversaryDiscovery::class);
        $discovery->shouldReceive('discover')->once()->andReturn($this->writer($product, 'death'));
        $cards = Mockery::mock(WriterAnniversaryCardDesigner::class);
        $cards->shouldReceive('render')->once()->andReturn('https://legatus.test/social-media/card.jpg');
        $availability = Mockery::mock(PublicProductAvailabilityVerifier::class);
        $availability->shouldReceive('verify')->once()->andReturn(true);
        Queue::fake();

        (new PrepareWriterAnniversary($schedule->id, '2026-12-17'))->handle($discovery, $cards, $availability);

        $post = $schedule->posts()->firstOrFail();
        $this->assertSame('death', $post->event_type);
        $this->assertStringContainsString('ამ რიცხვში 46 წლის წინ გარდაიცვალა Test Writer', $post->caption);
    }

    public function test_prepare_quietly_skips_a_day_without_an_eligible_catalogue_event(): void
    {
        [, $agent] = $this->tenant('no-event-today');
        $this->grant($agent);
        $this->connection($agent, 'facebook');
        $schedule = $agent->writerAnniversarySchedule()->create([
            'enabled' => true, 'posting_time' => '10:00', 'timezone' => 'Asia/Tbilisi',
            'last_error' => 'Old error',
        ]);
        $discovery = Mockery::mock(WriterAnniversaryDiscovery::class);
        $discovery->shouldReceive('discover')->once()->andReturn([]);
        $cards = Mockery::mock(WriterAnniversaryCardDesigner::class);
        $cards->shouldNotReceive('render');
        $availability = Mockery::mock(PublicProductAvailabilityVerifier::class);
        $availability->shouldNotReceive('verify');
        Queue::fake();

        (new PrepareWriterAnniversary($schedule->id, '2026-12-17'))->handle($discovery, $cards, $availability);

        $this->assertDatabaseCount('writer_anniversary_posts', 0);
        $this->assertNull($schedule->fresh()->last_error);
        Queue::assertNothingPushed();
    }

    public function test_publish_job_routes_each_post_to_its_active_provider_client(): void
    {
        [, $agent] = $this->tenant('bukinistebi-publish');
        $this->grant($agent);
        foreach (['facebook', 'instagram', 'threads', 'linkedin'] as $provider) {
            $this->connection($agent, $provider);
        }
        $schedule = $agent->writerAnniversarySchedule()->create([
            'enabled' => true, 'posting_time' => '10:00', 'timezone' => 'UTC',
        ]);
        $product = $this->product($agent, 'Test Writer', 'Verified Book');
        $meta = Mockery::mock(MetaGraphClient::class);
        $meta->shouldReceive('publishFacebookPost')->once()->andReturn(['id' => 'fb-1']);
        $meta->shouldReceive('publishInstagramPost')->once()->andReturn(['id' => 'ig-1']);
        $threads = Mockery::mock(ThreadsClient::class);
        $threads->shouldReceive('publish')->once()->andReturn(['id' => 'th-1']);
        $linkedin = Mockery::mock(LinkedInClient::class);
        $linkedin->shouldReceive('publish')->once()->andReturn(['id' => 'li-1']);
        $availability = Mockery::mock(PublicProductAvailabilityVerifier::class);
        $availability->shouldReceive('verify')->times(4)->andReturn(true);

        foreach (['facebook', 'instagram', 'threads', 'linkedin'] as $provider) {
            $writer = $this->writer($product);
            $post = $schedule->posts()->create([
                ...$writer,
                'agent_id' => $agent->id,
                'anniversary_date' => '2026-12-17',
                'provider' => $provider,
                'status' => 'queued',
                'card_url' => 'https://legatus.test/social-media/card.jpg',
                'caption' => 'Verified writer anniversary post.',
            ]);
            (new PublishWriterAnniversaryPost($post->id))->handle($meta, $threads, $linkedin, $availability);
        }

        $this->assertSame(4, $schedule->posts()->where('status', 'published')->count());
        $this->assertSame(['fb-1', 'ig-1', 'th-1', 'li-1'], $schedule->posts()->orderBy('id')->pluck('provider_post_id')->all());
    }

    public function test_publish_skips_a_post_when_the_offered_book_is_no_longer_in_stock(): void
    {
        [, $agent] = $this->tenant('sold-before-publish');
        $this->grant($agent);
        $this->connection($agent, 'facebook');
        $schedule = $agent->writerAnniversarySchedule()->create([
            'enabled' => true, 'posting_time' => '10:00', 'timezone' => 'UTC',
        ]);
        $product = $this->product($agent, 'Test Writer', 'Last Copy');
        $writer = $this->writer($product);
        $post = $schedule->posts()->create([
            ...$writer, 'agent_id' => $agent->id, 'anniversary_date' => '2026-12-17',
            'provider' => 'facebook', 'status' => 'queued', 'card_url' => 'https://legatus.test/card.jpg',
            'caption' => 'Offer',
        ]);
        $product->update(['stock' => 0]);

        $meta = Mockery::mock(MetaGraphClient::class);
        $meta->shouldNotReceive('publishFacebookPost');
        $availability = Mockery::mock(PublicProductAvailabilityVerifier::class);
        $availability->shouldNotReceive('verify');

        (new PublishWriterAnniversaryPost($post->id))->handle(
            $meta,
            Mockery::mock(ThreadsClient::class),
            Mockery::mock(LinkedInClient::class),
            $availability,
        );

        $this->assertSame('skipped', $post->fresh()->status);
    }

    private function tenant(string $slug): array
    {
        $user = User::factory()->create();
        $organization = Organization::create(['name' => $slug, 'slug' => $slug]);
        $organization->users()->attach($user, ['role' => 'owner']);
        $agent = $organization->agents()->create([
            'name' => 'Assistant', 'slug' => $slug.'-agent', 'business_name' => $slug,
            'channels' => ['web'], 'settings' => [], 'is_active' => true,
        ]);

        return [$user, $agent];
    }

    private function grant($agent): void
    {
        $settings = (array) $agent->settings;
        data_set($settings, 'features.writer_anniversary', true);
        $agent->update(['settings' => $settings]);
    }

    private function connection($agent, string $provider): void
    {
        $agent->channelConnections()->create([
            'provider' => $provider, 'status' => 'active', 'external_account_id' => $provider.'-1',
            'external_account_name' => ucfirst($provider), 'access_token' => 'token', 'connected_at' => now(),
        ]);
    }

    private function writer(Product $product, string $eventType = 'birth'): array
    {
        return [
            'wikidata_id' => 'Q42', 'writer_name' => 'Test Writer', 'birth_year' => 1900, 'death_year' => 1980,
            'event_type' => $eventType,
            'event_year' => $eventType === 'death' ? 1980 : 1900,
            'years_ago' => $eventType === 'death' ? 46 : 126,
            'product_id' => $product->id, 'product_title' => $product->name,
            'product_url' => data_get($product->metadata, 'product_url'),
            'quote' => 'A precisely verified sentence.', 'quote_language' => 'en',
            'quote_source_url' => 'https://www.gutenberg.org/files/42/42-h/42-h.htm',
            'quote_source_title' => 'Project Gutenberg edition',
            'biography_source_url' => 'https://www.wikidata.org/wiki/Q42',
            'image_url' => null, 'image_source_url' => null, 'image_license' => null, 'image_creator' => null,
            'source_payload' => ['quote_verification' => ['exact_text_match' => true]],
        ];
    }

    private function product($agent, string $author, string $title, int $stock = 3): Product
    {
        return $agent->products()->create([
            'name' => $title, 'category' => 'Books', 'description' => 'Verified description.',
            'price' => 25, 'stock' => $stock, 'is_active' => true,
            'metadata' => [
                'author' => $author,
                'product_url' => 'https://shop.example/books/'.str($title)->slug(),
            ],
        ]);
    }
}
