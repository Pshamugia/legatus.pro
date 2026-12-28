<?php

namespace Tests\Feature;

use App\Jobs\CrawlPublicWebsite;
use App\Models\Agent;
use App\Models\Reservation;
use App\Services\KnowledgeIngestionService;
use App\Services\PublicProductAvailabilityVerifier;
use App\Services\SalesToolbox;
use App\Support\PrivacyRedactor;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SalesToolboxHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_entity_family_search_combines_verified_author_with_product_type_fields(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 1);
        $product->update([
            'name' => 'კონკია და სხვა ზღაპრები',
            'sku' => '2630',
            'search_text' => 'კონკია და სხვა ზღაპრები 2630 შარლ პერო ზღაპარი საბავშვო',
            'metadata' => [
                'author' => 'შარლ პერო',
                'taxonomy' => ['ზღაპარი', 'საბავშვო'],
            ],
        ]);

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'შარლ პეროს ზღაპრები',
            'category' => null,
            'language' => null,
            'match_scope' => 'entity_family',
            'max_price' => null,
            'exclude_product_ids' => [],
        ], $agent, $conversation);

        $this->assertSame([$product->id], collect($result['products'])->pluck('id')->all());
    }

    public function test_entity_family_search_never_expands_a_surname_into_a_longer_unrelated_surname(): void
    {
        [$agent, $correct, $conversation] = $this->context(stock: 3);
        $correct->update([
            'name' => 'საღამოები დიკანკასთან ახლოს',
            'search_text' => 'საღამოები დიკანკასთან ახლოს ნიკოლაი გოგოლი მოთხრობები',
            'metadata' => ['author' => 'ნიკოლაი გოგოლი'],
        ]);
        $unrelated = $agent->products()->create([
            'name' => 'რჩეული მოთხრობები',
            'search_text' => 'რჩეული მოთხრობები ზურაბ გოგოლაშვილი',
            'price' => 18,
            'stock' => 4,
            'is_active' => true,
            'metadata' => ['author' => 'ზურაბ გოგოლაშვილი'],
        ]);

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'გოგოლის',
            'category' => null,
            'language' => null,
            'match_scope' => 'entity_family',
            'max_price' => null,
            'exclude_product_ids' => [],
        ], $agent, $conversation);

        $this->assertSame([$correct->id], collect($result['products'])->pluck('id')->all());
        $this->assertNotContains($unrelated->id, collect($result['products'])->pluck('id')->all());
    }

    public function test_catalog_language_is_a_tenant_scoped_filter_not_part_of_the_product_query(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 4);
        $product->update(['name' => 'A Russian novel', 'category' => 'Fiction', 'search_text' => 'A Russian novel Fiction',
            'metadata' => ['product_language' => 'ru']]);
        $other = $agent->products()->create([
            'name' => 'Russian Forest in translation', 'category' => 'Fiction',
            'search_text' => 'Russian Forest in translation Fiction',
            'price' => 20, 'stock' => 3, 'is_active' => true, 'metadata' => ['product_language' => 'ka'],
        ]);
        $source = $agent->knowledgeSources()->create([
            'type' => 'url', 'source_scope' => 'language', 'taxonomy_label' => 'Russian',
            'name' => 'Russian catalog', 'url' => 'https://shop.example/?lang=ru',
            'status' => 'ready', 'progress' => 100, 'index_version' => 2, 'last_synced_at' => now(),
        ]);
        foreach ([$product, $other] as $sourceProduct) {
            $source->chunks()->create([
                'agent_id' => $agent->id, 'kind' => 'product', 'title' => $sourceProduct->name,
                'content' => $sourceProduct->name, 'content_hash' => hash('sha256', 'russian-locale-product-'.$sourceProduct->id),
                'metadata' => ['product_id' => $sourceProduct->id],
            ]);
        }

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'Fiction', 'category' => null, 'language' => 'ru',
            'match_scope' => 'entity_family', 'max_price' => null, 'exclude_product_ids' => [],
        ], $agent, $conversation);
        $this->assertSame([$product->id], collect($result['products'])->pluck('id')->all());
        $this->assertNotContains($other->id, collect($result['products'])->pluck('id')->all());

        $browse = app(SalesToolbox::class)->execute('search_products', [
            'query' => '', 'category' => null, 'language' => 'ru',
            'match_scope' => 'entity_family', 'max_price' => null, 'exclude_product_ids' => [],
        ], $agent, $conversation);
        $this->assertSame([$product->id], collect($browse['products'])->pluck('id')->all());

        $unknown = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'Fiction', 'category' => null, 'language' => 'Unconfigured',
            'match_scope' => 'entity_family', 'max_price' => null, 'exclude_product_ids' => [],
        ], $agent, $conversation);
        $this->assertSame([], $unknown['products']);
    }

    public function test_tenant_policy_blocks_numeric_identifier_lookup_but_keeps_titles_and_publication_years(): void
    {
        [$agent, $fixture, $conversation] = $this->context(stock: 4);
        $fixture->delete();
        $settings = $agent->settings;
        data_set($settings, 'catalog_search.allow_sku_lookup', false);
        $agent->update(['settings' => $settings]);

        $technicalMatch = $agent->products()->create([
            'id' => 1966,
            'name' => 'Pornography',
            'sku' => '1966',
            'search_text' => 'Pornography 1966',
            'price' => 13,
            'stock' => 3,
            'is_active' => true,
            'metadata' => [
                'external_product_id' => '1966',
                'product_url' => 'https://shop.example/books/pornography/1966',
            ],
        ]);
        $titleMatch = $agent->products()->create([
            'name' => 'World Cup 1966',
            'sku' => 'BOOK-1',
            'price' => 20,
            'stock' => 2,
            'is_active' => true,
        ]);
        $yearMatch = $agent->products()->create([
            'name' => 'Collected Essays',
            'sku' => 'BOOK-2',
            'price' => 18,
            'stock' => 2,
            'is_active' => true,
            'metadata' => ['publication_year' => 1966],
        ]);

        $search = app(SalesToolbox::class)->execute('search_products', [
            'query' => '1966', 'category' => null, 'language' => null,
            'match_scope' => 'exact_identity', 'max_price' => null, 'exclude_product_ids' => [],
        ], $agent->fresh(), $conversation);
        $recommend = app(SalesToolbox::class)->execute('recommend_products', [
            'query' => '1966', 'budget' => null, 'quantity' => null, 'category' => null,
            'mood' => null, 'occasion' => null, 'limit' => 5, 'exclude_product_ids' => [],
        ], $agent->fresh(), $conversation);

        $this->assertEqualsCanonicalizing(
            [$titleMatch->id, $yearMatch->id],
            collect($search['products'])->pluck('id')->all(),
        );
        $this->assertNotContains($technicalMatch->id, collect($search['products'])->pluck('id')->all());
        $this->assertEqualsCanonicalizing(
            [$titleMatch->id, $yearMatch->id],
            collect($recommend['recommendations'])->pluck('id')->all(),
        );
    }

    public function test_other_tenants_keep_numeric_sku_search_by_default(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 4);
        $product->update(['name' => 'Technical Part', 'sku' => '1966', 'search_text' => 'Technical Part']);

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => '1966', 'category' => null, 'language' => null,
            'match_scope' => 'exact_identity', 'max_price' => null, 'exclude_product_ids' => [],
        ], $agent, $conversation);

        $this->assertSame([$product->id], collect($result['products'])->pluck('id')->all());
    }

    public function test_tenant_policy_also_blocks_alphanumeric_sku_lookup(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 4);
        $settings = $agent->settings;
        data_set($settings, 'catalog_search.allow_sku_lookup', false);
        $agent->update(['settings' => $settings]);
        $product->update([
            'name' => 'Unrelated Product',
            'sku' => 'BOOK-1966-X',
            'search_text' => 'Unrelated Product BOOK-1966-X',
        ]);

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'BOOK-1966-X', 'category' => null, 'language' => null,
            'match_scope' => 'exact_identity', 'max_price' => null, 'exclude_product_ids' => [],
        ], $agent->fresh(), $conversation);

        $this->assertSame([], $result['products']);
        $this->assertSame([], $result['unavailable_products']);
    }

    public function test_distinct_language_catalog_membership_fills_missing_product_language_without_treating_translations_as_editions(): void
    {
        [$agent, $english, $conversation] = $this->context(stock: 4);
        $english->update(['metadata' => []]);
        $georgian = $agent->products()->create([
            'name' => 'A second edition', 'price' => 20, 'stock' => 2,
            'is_active' => true, 'metadata' => [],
        ]);
        $shared = $agent->products()->create([
            'name' => 'A translated listing', 'price' => 20, 'stock' => 2,
            'is_active' => true, 'metadata' => [],
        ]);
        $explicitlyGeorgian = $agent->products()->create([
            'name' => 'An edition with known language', 'price' => 20, 'stock' => 2,
            'is_active' => true, 'metadata' => ['product_language' => 'ka'],
        ]);
        $englishSource = $agent->knowledgeSources()->create([
            'type' => 'url', 'source_scope' => 'language', 'taxonomy_label' => 'English',
            'name' => 'English catalog', 'url' => 'https://shop.example/?lang=en',
            'status' => 'ready', 'progress' => 100, 'index_version' => 0,
        ]);
        $georgianSource = $agent->knowledgeSources()->create([
            'type' => 'url', 'source_scope' => 'language', 'taxonomy_label' => 'Georgian',
            'name' => 'Georgian catalog', 'url' => 'https://shop.example/?lang=ka',
            'status' => 'ready', 'progress' => 100, 'index_version' => 2,
        ]);
        foreach ([[$englishSource, $english], [$englishSource, $shared], [$englishSource, $explicitlyGeorgian],
            [$georgianSource, $georgian], [$georgianSource, $shared]] as [$source, $product]) {
            $source->chunks()->create([
                'agent_id' => $agent->id, 'kind' => 'product', 'title' => $product->name,
                'content' => $product->name,
                'content_hash' => hash('sha256', $source->id.'-'.$product->id),
                'metadata' => ['product_id' => $product->id],
            ]);
        }

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => '', 'category' => null, 'language' => 'en',
            'match_scope' => 'entity_family', 'max_price' => null, 'exclude_product_ids' => [],
        ], $agent, $conversation);

        $this->assertSame([$english->id], collect($result['products'])->pluck('id')->all());
        $this->assertSame('en', $result['verified_language']);

        $georgianResult = app(SalesToolbox::class)->execute('search_products', [
            'query' => '', 'category' => null, 'language' => 'ka',
            'match_scope' => 'entity_family', 'max_price' => null, 'exclude_product_ids' => [],
        ], $agent, $conversation);
        $this->assertContains($georgian->id, collect($georgianResult['products'])->pluck('id')->all());
        $this->assertNotContains($shared->id, collect($georgianResult['products'])->pluck('id')->all());
    }

    public function test_delivery_is_calculated_from_tenant_policy_and_server_time(): void
    {
        [$agent, , $conversation] = $this->context();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-20 10:00:00', 'Asia/Tbilisi'));

        $english = app(SalesToolbox::class)->execute('calculate_delivery', ['city' => 'Tbilisi', 'language' => 'en'], $agent, $conversation);
        $georgian = app(SalesToolbox::class)->execute('calculate_delivery', ['city' => 'თბილისი', 'language' => 'ka'], $agent, $conversation);

        $this->assertTrue($english['ok']);
        $this->assertTrue($english['order_before_cutoff']);
        $this->assertSame('Asia/Tbilisi', $english['timezone']);
        $this->assertSame($english['earliest'], $georgian['earliest']);
        $this->assertStringContainsString('Tbilisi', $english['customer_message']);
        $this->assertStringContainsString('თბილისი', $georgian['customer_message']);
    }

    public function test_free_delivery_minimum_is_tenant_scoped_verified_policy(): void
    {
        [$agent, , $conversation] = $this->context();
        $settings = $agent->settings;
        data_set($settings, 'delivery_policy.free_delivery_minimum', 60);
        $agent->update(['settings' => $settings]);
        $otherAgent = $agent->replicate();
        $otherAgent->slug = 'toolbox-hardening-other';
        $otherAgent->settings = array_merge($otherAgent->settings ?? [], [
            'delivery_policy' => array_diff_key(
                data_get($otherAgent->settings, 'delivery_policy', []),
                ['free_delivery_minimum' => true],
            ),
        ]);
        $otherAgent->save();
        $otherConversation = $otherAgent->conversations()->create(['visitor_id' => 'other', 'status' => 'ai']);

        $configured = app(SalesToolbox::class)->execute('calculate_delivery', [
            'city' => 'Tbilisi', 'language' => 'en',
        ], $agent->fresh(), $conversation);
        $other = app(SalesToolbox::class)->execute('calculate_delivery', [
            'city' => 'Tbilisi', 'language' => 'en',
        ], $otherAgent, $otherConversation);

        $this->assertSame(60.0, $configured['free_delivery_minimum']);
        $this->assertStringContainsString('60', $configured['customer_message']);
        $this->assertStringContainsString('Delivery is free', $configured['customer_message']);
        $this->assertArrayNotHasKey('free_delivery_minimum', $other);
        $this->assertStringNotContainsString('Delivery is free', $other['customer_message']);
    }

    public function test_delivery_fails_closed_when_tenant_policy_is_missing(): void
    {
        [$agent, , $conversation] = $this->context();
        $agent->update(['settings' => ['handoff_threshold' => .72, 'discount_limit' => 10]]);

        $result = app(SalesToolbox::class)->execute('calculate_delivery', ['city' => 'Tbilisi', 'language' => 'en'], $agent->fresh(), $conversation);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('not configured', $result['error']);
    }

    public function test_published_website_delivery_policy_overrides_seeded_date_estimates(): void
    {
        [$agent, , $conversation] = $this->context();
        $settings = $agent->settings;
        data_set($settings, 'delivery_policy.free_delivery_minimum', 60);
        $agent->update(['settings' => $settings]);
        $source = $agent->knowledgeSources()->create([
            'type' => 'url',
            'name' => 'Store website',
            'url' => 'https://store.example',
            'status' => 'ready',
        ]);
        $source->chunks()->create([
            'agent_id' => $agent->id,
            'kind' => 'policy',
            'title' => 'მიწოდების პირობები',
            'content' => 'თბილისში მიწოდება სრულდება 2-3 სამუშაო დღეში. ზუსტ დროს ოპერატორი ადასტურებს.',
            'content_hash' => hash('sha256', 'published-delivery-policy'),
            'metadata' => ['url' => 'https://store.example/delivery'],
        ]);

        $result = app(SalesToolbox::class)->execute('calculate_delivery', [
            'city' => 'თბილისი',
            'language' => 'ka',
        ], $agent, $conversation);

        $this->assertTrue($result['ok']);
        $this->assertSame('website_policy', $result['source']['type']);
        $this->assertSame('https://store.example/delivery', $result['source']['url']);
        $this->assertStringContainsString('2-3 სამუშაო დღეში', $result['customer_message']);
        $this->assertArrayNotHasKey('earliest', $result);
        $this->assertStringNotContainsString('2026-', $result['customer_message']);
        $this->assertSame(60.0, $result['free_delivery_minimum']);
        $this->assertStringContainsString('60', $result['customer_message']);
    }

    public function test_manual_delivery_knowledge_has_priority_over_website_policy(): void
    {
        [$agent, , $conversation] = $this->context();
        $website = $agent->knowledgeSources()->create([
            'type' => 'url', 'name' => 'Website', 'url' => 'https://store.example', 'status' => 'ready',
        ]);
        $website->chunks()->create([
            'agent_id' => $agent->id, 'kind' => 'policy', 'title' => 'Delivery',
            'content' => 'Delivery takes 9 days.', 'content_hash' => hash('sha256', 'website-delivery'),
        ]);
        $manual = $agent->knowledgeSources()->create([
            'type' => 'text', 'source_scope' => 'delivery', 'name' => 'Delivery information', 'status' => 'ready',
        ]);
        $manual->chunks()->create([
            'agent_id' => $agent->id, 'kind' => 'policy', 'title' => 'ინფორმაცია მომხმარებლისთვის',
            'content' => 'თბილისის მასშტაბით მომსახურება უფასოა და სრულდება 1-2 სამუშაო დღეში.',
            'content_hash' => hash('sha256', 'manual-delivery'),
        ]);

        $result = app(SalesToolbox::class)->execute('calculate_delivery', [
            'city' => 'თბილისი', 'language' => 'ka',
        ], $agent, $conversation);

        $this->assertTrue($result['ok']);
        $this->assertSame('manual_policy', $result['source']['type']);
        $this->assertStringContainsString('1-2 სამუშაო დღეში', $result['customer_message']);
        $this->assertStringNotContainsString('9 days', $result['customer_message']);
        $this->assertArrayNotHasKey('earliest', $result);
    }

    public function test_manual_delivery_policy_is_not_polluted_by_a_stale_settings_threshold(): void
    {
        [$agent, , $conversation] = $this->context();
        $settings = $agent->settings;
        data_set($settings, 'delivery_policy.free_delivery_minimum', 60);
        $agent->update(['settings' => $settings]);
        $manual = $agent->knowledgeSources()->create([
            'type' => 'text', 'source_scope' => 'delivery', 'name' => 'Delivery policy',
            'status' => 'ready', 'progress' => 100,
        ]);
        $manual->chunks()->create([
            'agent_id' => $agent->id, 'kind' => 'policy', 'title' => 'Delivery policy',
            'content' => 'თბილისი: 6 ლარი / 2 სამუშაო დღე რეგიონი: 9 ლარი / 3-5 სამუშაო დღე უფასო მიწოდება - 70 ლარიდან',
            'content_hash' => hash('sha256', 'manual-delivery-with-current-threshold'),
        ]);

        $result = app(SalesToolbox::class)->execute('calculate_delivery', [
            'city' => 'თბილისი', 'language' => 'ka',
        ], $agent->fresh(), $conversation);

        $this->assertTrue($result['ok']);
        $this->assertSame('manual_policy', $result['source']['type']);
        $this->assertStringContainsString('70 ლარიდან', $result['customer_message']);
        $this->assertStringNotContainsString('60', $result['customer_message']);
        $this->assertArrayNotHasKey('free_delivery_minimum', $result);
    }

    public function test_manual_delivery_policy_returns_the_structured_regional_fee_for_a_named_destination(): void
    {
        [$agent, , $conversation] = $this->context();
        $manual = $agent->knowledgeSources()->create([
            'type' => 'text', 'source_scope' => 'delivery', 'name' => 'Delivery policy',
            'status' => 'ready', 'progress' => 100,
        ]);
        $manual->chunks()->create([
            'agent_id' => $agent->id, 'kind' => 'policy', 'title' => 'Delivery policy',
            'content' => 'თბილისი: 6 ლარი / 2 სამუშაო დღე რეგიონი: 9 ლარი / 3-5 სამუშაო დღე უფასო მიწოდება - 70 ლარიდან',
            'content_hash' => hash('sha256', 'manual-regional-delivery-fee'),
        ]);

        $result = app(SalesToolbox::class)->execute('calculate_delivery', [
            'city' => 'ქუთაისი', 'language' => 'ka',
        ], $agent, $conversation);

        $this->assertTrue($result['ok']);
        $this->assertSame('ქუთაისი', $result['city']);
        $this->assertSame(9.0, $result['fee']);
        $this->assertSame('GEL', $result['currency']);
    }

    public function test_bilingual_delivery_policy_returns_a_natural_single_language_customer_message(): void
    {
        [$agent, , $conversation] = $this->context();
        $source = $agent->knowledgeSources()->create([
            'type' => 'text', 'source_scope' => 'delivery', 'name' => 'Delivery information',
            'status' => 'ready', 'progress' => 100,
        ]);
        $source->chunks()->create([
            'agent_id' => $agent->id, 'kind' => 'policy', 'title' => 'Delivery policy',
            'content' => 'თბილისი: 5 ლარი / 2 სამუშაო დღე რეგიონი: 7 ლარი / 3-5 სამუშაო დღე Tbilisi: 5 GEL / 2 business days Regions: 7 GEL / 3-5 business days',
            'content_hash' => hash('sha256', 'natural-bilingual-delivery'),
        ]);

        $georgian = app(SalesToolbox::class)->execute('calculate_delivery', [
            'city' => 'თბილისი', 'language' => 'ka',
        ], $agent, $conversation);
        $english = app(SalesToolbox::class)->execute('calculate_delivery', [
            'city' => 'Tbilisi', 'language' => 'en',
        ], $agent, $conversation);

        $this->assertStringStartsWith('დიახ, მიტანის სერვისი გვაქვს.', $georgian['customer_message']);
        $this->assertStringNotContainsString('business days', $georgian['customer_message']);
        $this->assertStringNotContainsString('ბიზნესის მიერ მითითებული', $georgian['customer_message']);
        $this->assertStringStartsWith('Yes, we offer delivery.', $english['customer_message']);
        $this->assertStringNotContainsString('სამუშაო დღე', $english['customer_message']);
    }

    public function test_custom_business_delivery_knowledge_is_authoritative_for_delivery_tool(): void
    {
        [$agent, , $conversation] = $this->context();
        $agent->update(['settings' => ['handoff_threshold' => .72, 'discount_limit' => 10]]);
        $source = $agent->knowledgeSources()->create([
            'type' => 'text', 'source_scope' => 'business', 'name' => 'Delivery details',
            'status' => 'ready', 'progress' => 100,
        ]);
        $source->chunks()->create([
            'agent_id' => $agent->id, 'kind' => 'policy', 'title' => 'Delivery details',
            'content' => 'Delivery to Batumi costs 8 GEL and takes 2 business days.',
            'content_hash' => hash('sha256', 'custom-delivery'),
        ]);

        $result = app(SalesToolbox::class)->execute('calculate_delivery', [
            'city' => 'Batumi', 'language' => 'en',
        ], $agent->fresh(), $conversation);

        $this->assertTrue($result['ok']);
        $this->assertSame('manual_policy', $result['source']['type']);
        $this->assertStringContainsString('8 GEL', $result['customer_message']);
    }

    public function test_arbitrary_business_knowledge_is_searchable_and_tenant_scoped(): void
    {
        config(['services.openai.key' => null]);
        [$agent, , $conversation] = $this->context();
        $source = $agent->knowledgeSources()->create([
            'type' => 'text', 'source_scope' => 'business', 'name' => 'Working hours',
            'status' => 'ready', 'progress' => 100,
        ]);
        $source->chunks()->create([
            'agent_id' => $agent->id, 'kind' => 'policy', 'title' => 'Working hours',
            'content' => 'The showroom is open Monday through Friday from 09:00 to 18:00.',
            'content_hash' => hash('sha256', 'working-hours'),
        ]);
        $otherAgent = Agent::create([
            'name' => 'Other assistant', 'slug' => 'other-business-knowledge',
            'business_name' => 'Other Store', 'settings' => [],
        ]);
        $otherAgent->knowledgeSources()->create([
            'type' => 'text', 'source_scope' => 'business', 'name' => 'Secret office',
            'status' => 'ready', 'progress' => 100,
        ])->chunks()->create([
            'agent_id' => $otherAgent->id, 'kind' => 'policy', 'title' => 'Secret office',
            'content' => 'Saturday access code is 9999.', 'content_hash' => hash('sha256', 'other-tenant'),
        ]);

        $result = app(SalesToolbox::class)->execute('search_knowledge', [
            'query' => 'What are the showroom working hours?',
        ], $agent, $conversation);

        $this->assertTrue($result['ok']);
        $this->assertStringContainsString('09:00', $result['results'][0]['excerpt']);
        $this->assertStringNotContainsString('9999', json_encode($result));
    }

    public function test_business_knowledge_is_searchable_across_inflected_customer_wording_without_embeddings(): void
    {
        config(['services.openai.key' => null]);
        [$agent, , $conversation] = $this->context();
        $source = $agent->knowledgeSources()->create([
            'type' => 'text', 'source_scope' => 'business', 'name' => 'წიგნების ჩაბარება',
            'status' => 'ready', 'progress' => 100,
        ]);
        $source->chunks()->create([
            'agent_id' => $agent->id, 'kind' => 'policy', 'title' => 'წიგნების ჩაბარება',
            'content' => 'წიგნების ჩაბარებისთვის რამდენიმე ფოტო და საკონტაქტო ტელეფონი მოგვწერეთ.',
            'content_hash' => hash('sha256', 'book-intake-knowledge'),
        ]);

        $result = app(SalesToolbox::class)->execute('search_knowledge', [
            'query' => "წიგნებს ყიდულობთ?\nვყიდი წიგნებს\nთუ გაინტერესებთ",
            '_source_scope' => 'business',
        ], $agent, $conversation);

        $this->assertTrue($result['ok']);
        $this->assertSame('lexical', $result['method']);
        $this->assertSame('წიგნების ჩაბარება', $result['results'][0]['title']);
        $this->assertStringContainsString('საკონტაქტო ტელეფონი', $result['results'][0]['excerpt']);
    }

    public function test_lead_requires_and_records_server_verified_consent_message(): void
    {
        [$agent, , $conversation] = $this->context();
        $consent = $conversation->messages()->create(['role' => 'customer', 'content' => 'I consent: email me at buyer@example.com and store my contact.']);

        $result = app(SalesToolbox::class)->execute('create_lead', [
            'name' => 'Buyer',
            'email' => 'buyer@example.com',
            'phone' => null,
            'intent' => 'wholesale',
            'notes' => 'Call buyer@example.com',
            'consent' => true,
        ], $agent, $conversation);

        $this->assertTrue($result['ok']);
        $this->assertDatabaseHas('leads', ['conversation_id' => $conversation->id, 'consent_message_id' => $consent->id]);

        $trace = PrivacyRedactor::toolTrace([['name' => 'create_lead', 'arguments' => ['name' => 'Buyer', 'email' => 'buyer@example.com', 'phone' => '+995555123456'], 'result' => $result]]);
        $this->assertSame('[redacted]', $trace[0]['arguments']['name']);
        $this->assertSame('[redacted]', $trace[0]['arguments']['email']);
        $this->assertSame('[redacted]', $trace[0]['arguments']['phone']);
    }

    public function test_privacy_redaction_does_not_mistake_iso_timestamps_for_phone_numbers(): void
    {
        $redacted = PrivacyRedactor::text('Updated 2026-07-20 01:30:20; call +995 555 123 456.');

        $this->assertStringContainsString('2026-07-20 01:30:20', $redacted);
        $this->assertStringContainsString('[phone redacted]', $redacted);
        $this->assertSame([], PrivacyRedactor::contactEvidence('Updated 2026-07-20 01:30:20')['phone_hashes']);
    }

    public function test_offer_rejects_empty_duplicate_overstock_and_inactive_items(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 5);
        $toolbox = app(SalesToolbox::class);

        $this->assertFalse($toolbox->execute('build_offer', ['items' => [], 'discount_percent' => 0], $agent, $conversation)['ok']);
        $duplicates = $toolbox->execute('build_offer', ['items' => [
            ['product_id' => $product->id, 'quantity' => 3],
            ['product_id' => $product->id, 'quantity' => 3],
        ], 'discount_percent' => 0], $agent, $conversation);
        $this->assertFalse($duplicates['ok']);
        $this->assertSame(6, $duplicates['requested']);

        $product->update(['is_active' => false]);
        $inactive = $toolbox->execute('build_offer', ['items' => [['product_id' => $product->id, 'quantity' => 1]], 'discount_percent' => 0], $agent, $conversation);
        $this->assertFalse($inactive['ok']);
    }

    public function test_lead_contact_must_match_the_exact_consent_message(): void
    {
        [$agent, , $conversation] = $this->context();
        $conversation->messages()->create([
            'role' => 'customer',
            'content' => 'I consent to storing buyer@example.com and contacting me there.',
        ]);

        $hallucinated = app(SalesToolbox::class)->execute('create_lead', [
            'name' => 'Buyer',
            'email' => 'different@example.com',
            'phone' => null,
            'intent' => 'wholesale',
            'notes' => null,
            'consent' => true,
        ], $agent, $conversation);
        $invalidPhone = app(SalesToolbox::class)->execute('create_lead', [
            'name' => 'Buyer',
            'email' => null,
            'phone' => '1',
            'intent' => 'wholesale',
            'notes' => null,
            'consent' => true,
        ], $agent, $conversation);

        $this->assertFalse($hallucinated['ok']);
        $this->assertFalse($invalidPhone['ok']);
        $this->assertDatabaseCount('leads', 0);
    }

    public function test_reservations_are_idempotent_and_reduce_available_stock(): void
    {
        [$agent, $product, $first] = $this->context(stock: 5);
        $second = $agent->conversations()->create(['visitor_id' => 'second', 'status' => 'ai']);
        $toolbox = app(SalesToolbox::class);

        $one = $toolbox->execute('reserve_product', ['product_id' => $product->id, 'quantity' => 4], $agent, $first);
        $this->assertTrue($one['ok']);
        $retry = $toolbox->execute('reserve_product', ['product_id' => $product->id, 'quantity' => 3], $agent, $first);
        $this->assertTrue($retry['ok']);
        $this->assertSame(1, Reservation::where('conversation_id', $first->id)->count());

        $blocked = $toolbox->execute('reserve_product', ['product_id' => $product->id, 'quantity' => 3], $agent, $second);
        $this->assertFalse($blocked['ok']);
        $this->assertSame(2, $blocked['available_stock']);

        $secondProduct = $agent->products()->create(['name' => 'Second Hold', 'sku' => 'SAFE-2', 'price' => 15, 'stock' => 2, 'is_active' => true]);
        $laterHold = Reservation::create([
            'conversation_id' => $first->id,
            'product_id' => $secondProduct->id,
            'quantity' => 1,
            'status' => 'pending',
            'expires_at' => now()->addMinutes(5),
        ]);
        Reservation::whereKey($one['reservation_id'])->update(['expires_at' => now()->subMinute()]);
        $this->artisan('legatus:expire-reservations')->assertSuccessful();
        $this->assertDatabaseHas('reservations', ['id' => $one['reservation_id'], 'status' => 'expired']);
        $this->assertSame('pending_reservation', $first->fresh()->outcome);
        $this->assertSame('ai', $first->fresh()->status);

        $laterHold->update(['expires_at' => now()->subMinute()]);
        $this->artisan('legatus:expire-reservations')->assertSuccessful();
        $first->refresh();
        $this->assertSame('reservation_expired', $first->outcome);
        $this->assertSame('0.00', $first->outcome_value);
        $this->assertSame('closed', $first->status);
        $this->assertNotNull($first->resolved_at);
    }

    public function test_search_and_recommendations_use_reservation_aware_stock_but_owner_can_use_its_hold(): void
    {
        [$agent, $product, $owner] = $this->context(stock: 1);
        $shopper = $agent->conversations()->create(['visitor_id' => 'shopper', 'status' => 'ai']);
        $toolbox = app(SalesToolbox::class);

        $this->assertTrue($toolbox->execute('reserve_product', [
            'product_id' => $product->id,
            'quantity' => 1,
        ], $agent, $owner)['ok']);

        $search = $toolbox->execute('search_products', [
            'query' => 'Verified',
            'category' => null,
            'max_price' => null,
        ], $agent, $shopper);
        $recommendations = $toolbox->execute('recommend_products', [
            'query' => 'Verified',
            'budget' => null,
            'category' => null,
            'mood' => null,
            'occasion' => null,
            'limit' => 3,
        ], $agent, $shopper);
        $ownerStock = $toolbox->execute('check_stock', [
            'product_id' => $product->id,
            'quantity' => 1,
        ], $agent, $owner);
        $ownerOffer = $toolbox->execute('build_offer', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'discount_percent' => 0,
        ], $agent, $owner);

        $this->assertSame([], $search['products']);
        $this->assertSame($product->id, $search['unavailable_products'][0]['id']);
        $this->assertFalse($search['unavailable_products'][0]['available']);
        $this->assertSame([], $recommendations['recommendations']);
        $this->assertSame(1, $ownerStock['available_stock']);
        $this->assertTrue($ownerOffer['ok']);
    }

    public function test_product_discovery_is_case_insensitive_for_names_categories_and_ranking(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 4);
        $product->update([
            'category' => 'Premium Books',
            'description' => 'A Quiet Literary Mystery',
        ]);
        $toolbox = app(SalesToolbox::class);

        $search = $toolbox->execute('search_products', [
            'query' => 'verified product',
            'category' => 'premium books',
            'max_price' => null,
        ], $agent, $conversation);
        $recommendations = $toolbox->execute('recommend_products', [
            'query' => 'VERIFIED PRODUCT',
            'budget' => null,
            'category' => 'PREMIUM BOOKS',
            'mood' => null,
            'occasion' => null,
            'limit' => 3,
        ], $agent, $conversation);

        $this->assertSame($product->id, $search['products'][0]['id']);
        $this->assertSame($product->id, $recommendations['recommendations'][0]['id']);
        $this->assertContains('verified', $recommendations['recommendations'][0]['matched_signals']);
    }

    public function test_product_search_matches_common_georgian_author_inflections(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 4);
        $product->update([
            'name' => 'ქართველი ერის ისტორია',
            'description' => 'ივანე ჯავახიშვილი',
        ]);
        $agent->products()->create([
            'name' => 'თარგმანები',
            'description' => 'ივანე მაჩაბელი',
            'price' => 15,
            'stock' => 2,
            'is_active' => true,
        ]);
        $toolbox = app(SalesToolbox::class);

        foreach (['ივანე ჯავახიშვილს', 'ივანე ჯავახიშვილის'] as $query) {
            $result = $toolbox->execute('search_products', [
                'query' => $query,
                'category' => null,
                'max_price' => null,
            ], $agent, $conversation);

            $this->assertSame([$product->id], collect($result['products'])->pluck('id')->all());
        }
    }

    public function test_product_search_restores_vowel_final_surname_from_colloquial_genitive(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 4);
        $product->update([
            'name' => 'არასრულწლოვანი',
            'description' => 'პაატა შამუგიას პოეზია',
            'search_text' => 'არასრულწლოვანი პაატა შამუგია პოეზია',
            'metadata' => ['author' => 'პაატა შამუგია'],
        ]);

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'შამუგიასი რა გაქვთ?',
            'category' => null,
            'max_price' => null,
        ], $agent, $conversation);

        $this->assertSame([$product->id], collect($result['products'])->pluck('id')->all());
        $this->assertNull($result['did_you_mean']);
    }

    public function test_exact_search_discards_conversational_words_around_a_verified_catalog_author(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 4);
        $product->update([
            'name' => 'ლიტერატურული წრეები და სალონები საქართველოში',
            'description' => 'იაკობ ბალახაშვილი',
            'search_text' => 'ლიტერატურული წრეები და სალონები საქართველოში იაკობ ბალახაშვილი',
            'metadata' => ['author' => 'იაკობ ბალახაშვილი'],
        ]);

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'გამარჯობა, მინდა ბალახაშვილის წიგნის შეძენა',
            'category' => null,
            'max_price' => null,
            '_identity_match' => true,
        ], $agent, $conversation);

        $this->assertSame([$product->id], collect($result['products'])->pluck('id')->all());
        $this->assertNull($result['did_you_mean']);
    }

    public function test_exact_title_search_recovers_georgian_plural_genitive_without_matching_an_unrelated_title(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 4);
        $product->update([
            'name' => 'არტისტული ყვავილები',
            'search_text' => 'არტისტული ყვავილები გალაკტიონ ტაბიძე',
            'metadata' => ['author' => 'გალაკტიონ ტაბიძე'],
        ]);
        $unrelated = $agent->products()->create([
            'name' => 'ჰანა არენდტი: სიცოცხლე ნარატივია',
            'search_text' => 'ჰანა არენდტი: სიცოცხლე ნარატივია',
            'price' => 6, 'stock' => 2, 'is_active' => true,
        ]);

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'გალაკტიონის არტისტული ყვავილების შეძენა მინდა',
            'category' => null, 'max_price' => null, '_identity_match' => true,
        ], $agent, $conversation);

        $this->assertSame([$product->id], collect($result['products'])->pluck('id')->all());
        $this->assertNotContains($unrelated->id, collect($result['products'])->pluck('id')->all());
    }

    public function test_exact_lookup_never_projects_to_a_generic_final_word_from_an_unrelated_title(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 4);
        $product->update([
            'name' => 'წმინდა წიგნი ყურანი და მისი შინაარსობრივი თარგმანი',
            'search_text' => 'წმინდა წიგნი ყურანი და მისი შინაარსობრივი თარგმანი',
        ]);
        $agent->products()->create([
            'name' => 'თარგმანის თეორია და პრაქტიკა',
            'search_text' => 'თარგმანის თეორია და პრაქტიკა',
            'price' => 20,
            'stock' => 2,
            'is_active' => true,
        ]);

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'პინდაროსის ოდები — ნანა ტონიას თარგმანი',
            'category' => null,
            'max_price' => null,
            '_identity_match' => true,
        ], $agent, $conversation);

        $this->assertSame([], $result['products']);
        $this->assertSame([], $result['unavailable_products']);
        $this->assertSame([], $result['related_products']);
        $this->assertNull($result['did_you_mean']);
    }

    public function test_exact_title_search_treats_arabic_and_roman_volume_numbers_as_the_same_identity(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 240);
        $product->update([
            'name' => 'მესხური ფოლკლორი (II)',
            'description' => 'მეორე ტომი',
            'search_text' => 'მესხური ფოლკლორი II მეორე ტომი',
            'metadata' => ['author' => 'ავტორთა ჯგუფი'],
        ]);

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'მესხური ფოლკლორი 2',
            'category' => null,
            'max_price' => null,
            '_identity_match' => true,
        ], $agent, $conversation);

        $this->assertSame([$product->id], collect($result['products'])->pluck('id')->all());
        $this->assertSame([], $result['unavailable_products']);
        $this->assertNull($result['did_you_mean']);

        $product->update(['stock' => 0]);
        $soldOutResult = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'მესხური ფოლკლორი 2',
            'category' => null,
            'max_price' => null,
            '_identity_match' => true,
        ], $agent, $conversation);

        $this->assertSame([], $soldOutResult['products']);
        $this->assertSame([$product->id], collect($soldOutResult['unavailable_products'])->pluck('id')->all());
        $this->assertNull($soldOutResult['did_you_mean']);
    }

    public function test_product_search_suggests_the_nearest_tenant_catalog_author_for_a_real_typo(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 4);
        $product->update([
            'name' => 'არასრულწლოვანი',
            'description' => 'პაატა შამუგიას პოეზია',
            'search_text' => 'არასრულწლოვანი პაატა შამუგია პოეზია',
            'metadata' => ['author' => 'პაატა შამუგია'],
        ]);

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'შამუგიასს რა გაქვთ?',
            'category' => null,
            'max_price' => null,
        ], $agent, $conversation);

        $this->assertSame([], $result['products']);
        $this->assertSame('პაატა შამუგია', $result['did_you_mean']);
        $this->assertTrue($result['suggestion_requires_confirmation']);
    }

    public function test_product_search_never_suggests_an_unrelated_title_from_one_similar_first_name(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 4);
        $product->update([
            'name' => 'იოანე ბატონიშვილი',
            'description' => 'საქართველოს ისტორიის შესახებ',
            'search_text' => 'იოანე ბატონიშვილი საქართველოს ისტორია',
        ]);

        foreach ([
            'კაზიმერ ვალიშევსკის ივანე მრისხანე გაქვთ?',
            'რუსეთის მოსკოვის მეფეების ბიოგრაფიები და ისტორია მინდა',
        ] as $query) {
            $result = app(SalesToolbox::class)->execute('search_products', [
                'query' => $query, 'category' => null, 'max_price' => null,
            ], $agent, $conversation);

            $this->assertSame([], $result['products']);
            $this->assertNull($result['did_you_mean'], $query);
            $this->assertFalse($result['suggestion_requires_confirmation']);
        }
    }

    public function test_multi_word_title_never_suggests_another_title_from_repeated_pronoun_similarity(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 4);
        $product->update([
            'name' => 'ჩემო ელ-შადაი, ჩემო ადონაი',
            'description' => 'სრულიად სხვა წიგნი',
            'search_text' => 'ჩემო ელ-შადაი ჩემო ადონაი',
        ]);

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'ჩემი სიცოცხლე თქვენი სიცოცხლეა',
            'category' => null,
            'max_price' => null,
            '_identity_match' => true,
        ], $agent, $conversation);

        $this->assertSame([], $result['products']);
        $this->assertNull($result['did_you_mean']);
        $this->assertFalse($result['suggestion_requires_confirmation']);
    }

    public function test_multi_word_product_lookup_never_suggests_an_unrelated_person_from_one_similar_word(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 2);
        $product->update([
            'name' => 'სხვა გამოცემა',
            'search_text' => 'რეზო ადამია სხვა გამოცემა',
            'metadata' => ['author' => 'რეზო ადამია'],
        ]);

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'კობო აბეს ადამიან ყუთს ვეძებ',
            'category' => null,
            'max_price' => null,
            '_identity_match' => true,
        ], $agent, $conversation);

        $this->assertSame([], $result['products']);
        $this->assertNull($result['did_you_mean']);
    }

    public function test_product_search_suggests_a_long_georgian_title_with_one_inserted_letter(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 4);
        $product->update([
            'name' => 'ვეფხისტყაოსანი',
            'description' => 'შოთა რუსთაველის პოემა',
            'search_text' => 'ვეფხისტყაოსანი შოთა რუსთაველი',
            'metadata' => ['author' => 'შოთა რუსთაველი'],
        ]);
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/search/suggest')) {
                return Http::response(['items' => [], 'didYouMean' => 'ვეფხისტყაოსნის საკითხები']);
            }

            return Http::response('<html><body>No matching products</body></html>');
        });

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'ვეფხვისტყაოსანი გაქვთ?',
            'category' => null,
            'max_price' => null,
        ], $agent, $conversation);

        $this->assertSame([], $result['products']);
        $this->assertSame('ვეფხისტყაოსანი', $result['did_you_mean']);
        $this->assertTrue($result['suggestion_requires_confirmation']);

        $recommendation = app(SalesToolbox::class)->execute('recommend_products', [
            'query' => 'ვეფხვისტყაოსანი',
            'budget' => null,
            'category' => null,
            'mood' => null,
            'occasion' => null,
            'limit' => 3,
        ], $agent, $conversation);

        $this->assertSame([], $recommendation['recommendations']);
        $this->assertSame('ვეფხისტყაოსანი', $recommendation['did_you_mean']);
        $this->assertTrue($recommendation['suggestion_requires_confirmation']);
    }

    public function test_local_typo_suggestions_are_near_match_only_and_tenant_isolated(): void
    {
        [$agent, , $conversation] = $this->context(stock: 4);
        $other = Agent::create([
            'name' => 'Other assistant',
            'slug' => 'other-local-suggestion',
            'business_name' => 'Other Store',
        ]);
        $other->products()->create([
            'name' => 'არასრულწლოვანი',
            'search_text' => 'პაატა შამუგია',
            'price' => 8,
            'stock' => 1,
            'is_active' => true,
            'metadata' => ['author' => 'პაატა შამუგია'],
        ]);

        $isolated = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'შამუგიასს რა გაქვთ?',
            'category' => null,
            'max_price' => null,
        ], $agent, $conversation);
        $unrelated = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'სრულიადუცნობი',
            'category' => null,
            'max_price' => null,
        ], $agent, $conversation);

        $this->assertNull($isolated['did_you_mean']);
        $this->assertNull($unrelated['did_you_mean']);
    }

    public function test_product_search_restores_e_stem_georgian_surnames_without_a_typo_prompt(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 5);
        $product->update([
            'name' => 'ქართული წიგნის ისტორია',
            'description' => 'გურამ ინასარიძე',
            'search_text' => 'ქართული წიგნის ისტორია გურამ ინასარიძე ბიბლიოგრაფია',
        ]);

        foreach (['ინასარიძის რა გაქვთ?', 'ინასარიძეს რა აქვს გამოცემული?', 'ინასარიძემ რა დაწერა?'] as $query) {
            $result = app(SalesToolbox::class)->execute('search_products', [
                'query' => $query,
                'category' => null,
                'max_price' => null,
            ], $agent, $conversation);

            $this->assertSame([$product->id], collect($result['products'])->pluck('id')->all(), $query);
            $this->assertNull($result['did_you_mean'], $query);
        }
    }

    public function test_availability_only_catalog_never_exposes_its_internal_sentinel_as_exact_stock(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 1);
        $product->update(['metadata' => ['stock_precision' => 'availability_only']]);

        $search = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'Verified Product',
            'category' => null,
            'max_price' => null,
        ], $agent, $conversation);
        $check = app(SalesToolbox::class)->execute('check_stock', [
            'product_id' => $product->id,
            'quantity' => 1,
        ], $agent, $conversation);

        $this->assertTrue(data_get($search, 'products.0.available'));
        $this->assertSame('availability_only', data_get($search, 'products.0.stock_precision'));
        $this->assertArrayNotHasKey('stock', $search['products'][0]);
        $this->assertArrayNotHasKey('available_stock', $search['products'][0]);
        $this->assertTrue($check['available']);
        $this->assertSame('availability_only', $check['stock_precision']);
        $this->assertArrayNotHasKey('stock', $check);
        $this->assertArrayNotHasKey('available_stock', $check);
        $this->assertArrayNotHasKey('catalog_stock', $check);
    }

    public function test_public_catalog_stock_uses_the_live_product_page_and_fails_closed_when_it_cannot_be_checked(): void
    {
        [$agent, $available, $conversation] = $this->context(stock: 0);
        $source = $agent->knowledgeSources()->create([
            'type' => 'url', 'source_scope' => 'catalog', 'name' => 'Public catalog',
            'url' => 'https://shop.example/catalog', 'status' => 'ready', 'progress' => 100,
        ]);
        $available->update(['metadata' => [
            'source_id' => $source->id, 'product_url' => 'https://shop.example/products/1',
        ]]);
        $soldOut = $agent->products()->create([
            'name' => 'Second item', 'price' => 20, 'stock' => 5, 'is_active' => true,
            'metadata' => ['source_id' => $source->id, 'product_url' => 'https://shop.example/products/2'],
        ]);
        $unknown = $agent->products()->create([
            'name' => 'Third item', 'price' => 20, 'stock' => 2, 'is_active' => true,
            'metadata' => ['source_id' => $source->id, 'product_url' => 'https://shop.example/products/3'],
        ]);

        $verifier = \Mockery::mock(PublicProductAvailabilityVerifier::class);
        $verifier->shouldReceive('verify')->times(3)->andReturnUsing(function ($product) use ($available, $soldOut): ?bool {
            if ($product->id === $available->id) {
                $product->update(['stock' => 1, 'metadata' => array_merge($product->metadata, ['stock_precision' => 'availability_only'])]);

                return true;
            }
            if ($product->id === $soldOut->id) {
                $product->update(['stock' => 0, 'metadata' => array_merge($product->metadata, ['stock_precision' => 'availability_only'])]);

                return false;
            }

            return null;
        });
        app()->instance(PublicProductAvailabilityVerifier::class, $verifier);
        $toolbox = app(SalesToolbox::class);
        $live = $toolbox->execute('check_stock', ['product_id' => $available->id, 'quantity' => 1], $agent, $conversation);
        $empty = $toolbox->execute('check_stock', ['product_id' => $soldOut->id, 'quantity' => 1], $agent, $conversation);
        $unverified = $toolbox->execute('check_stock', ['product_id' => $unknown->id, 'quantity' => 1], $agent, $conversation);

        $this->assertTrue($live['available']);
        $this->assertSame('public_product_page', $live['source']['type']);
        $this->assertFalse($empty['available']);
        $this->assertFalse($unverified['ok']);
    }

    public function test_public_product_page_exact_quantity_overrides_stale_catalog_stock(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 0);
        $source = $agent->knowledgeSources()->create([
            'type' => 'url', 'source_scope' => 'catalog', 'name' => 'Public catalog',
            'url' => 'https://example.com/catalog', 'status' => 'ready', 'progress' => 100,
        ]);
        $url = 'https://example.com/products/1';
        $product->update(['metadata' => ['source_id' => $source->id, 'product_url' => $url]]);
        Http::fake([$url => Http::response(
            '<html><body><script>const maxQuantity = 74; // product inventory</script>'
            .'<script type="application/ld+json">'.json_encode([
                '@context' => 'https://schema.org', '@type' => 'Product', 'name' => $product->name,
                'offers' => ['@type' => 'Offer', 'url' => $url, 'availability' => 'https://schema.org/InStock'],
            ]).'</script></body></html>', 200, ['Content-Type' => 'text/html'],
        )]);

        $result = app(SalesToolbox::class)->execute('check_stock', ['product_id' => $product->id, 'quantity' => 4], $agent, $conversation);

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['available']);
        $this->assertSame('exact', $result['stock_precision']);
        $this->assertSame(74, $result['available_stock']);
        $this->assertSame(74, $product->fresh()->stock);
    }

    public function test_public_product_page_identity_mismatch_fails_closed_before_borrowing_stock_or_description(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 3);
        $source = $agent->knowledgeSources()->create([
            'type' => 'url', 'source_scope' => 'catalog', 'name' => 'Public catalog',
            'url' => 'https://example.com/catalog', 'status' => 'ready', 'progress' => 100,
        ]);
        $url = 'https://example.com/books/pornography/1966';
        $product->update([
            'name' => 'Pornography',
            'description' => 'Original verified description',
            'metadata' => ['source_id' => $source->id, 'product_url' => $url],
        ]);
        Http::fake([$url => Http::response(
            '<html><body><meta name="description" content="Description of another product">'
            .'<script>const maxQuantity = 99;</script>'
            .'<script type="application/ld+json">'.json_encode([
                '@context' => 'https://schema.org', '@type' => 'Product', 'name' => "Someone Else's Class",
                'offers' => ['@type' => 'Offer', 'url' => $url, 'availability' => 'https://schema.org/InStock'],
            ]).'</script></body></html>', 200, ['Content-Type' => 'text/html'],
        )]);

        $result = app(SalesToolbox::class)->execute('check_stock', [
            'product_id' => $product->id, 'quantity' => 1,
        ], $agent, $conversation);

        $this->assertFalse($result['ok']);
        $this->assertSame(3, $product->fresh()->stock);
        $this->assertSame('Original verified description', $product->fresh()->description);
    }

    public function test_public_page_with_only_in_stock_cannot_disprove_a_multi_item_order(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 1);
        $source = $agent->knowledgeSources()->create([
            'type' => 'url', 'source_scope' => 'catalog', 'name' => 'Public catalog',
            'url' => 'https://example.com/catalog', 'status' => 'ready', 'progress' => 100,
        ]);
        $url = 'https://example.com/products/1';
        $product->update(['metadata' => ['source_id' => $source->id, 'product_url' => $url]]);
        Http::fake([$url => Http::response(
            '<html><body><script type="application/ld+json">'.json_encode([
                '@context' => 'https://schema.org', '@type' => 'Product', 'name' => $product->name,
                'offers' => ['@type' => 'Offer', 'url' => $url, 'availability' => 'https://schema.org/InStock'],
            ]).'</script></body></html>', 200, ['Content-Type' => 'text/html'],
        )]);

        $result = app(SalesToolbox::class)->execute('check_stock', ['product_id' => $product->id, 'quantity' => 4], $agent, $conversation);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('not the requested quantity', $result['error']);
        $this->assertSame('availability_only', data_get($product->fresh()->metadata, 'stock_precision'));
    }

    public function test_recommendations_require_real_thematic_relevance_and_understand_georgian_adjectives(): void
    {
        [$agent, $philosophy, $conversation] = $this->context(stock: 5);
        $philosophy->update([
            'name' => 'ფილოსოფიური ეტიუდები',
            'category' => 'ფილოსოფია',
            'description' => 'ეთიკისა და აზროვნების ისტორია',
            'search_text' => 'ფილოსოფიური ეტიუდები ფილოსოფია ეთიკა აზროვნება',
        ]);
        $irrelevant = $agent->products()->create([
            'name' => 'სამზარეულოს რეცეპტები',
            'category' => 'კულინარია',
            'description' => 'ტრადიციული კერძები',
            'price' => 12,
            'stock' => 4,
            'is_active' => true,
        ]);

        $result = app(SalesToolbox::class)->execute('recommend_products', [
            'query' => 'ფილოსოფიური წიგნები მირჩიე',
            'budget' => null,
            'category' => null,
            'mood' => null,
            'occasion' => null,
            'limit' => 5,
        ], $agent, $conversation);

        $this->assertSame([$philosophy->id], collect($result['recommendations'])->pluck('id')->all());
        $this->assertNotContains($irrelevant->id, collect($result['recommendations'])->pluck('id')->all());
        $this->assertContains('ფილოსოფიური', $result['recommendations'][0]['matched_signals']);
    }

    public function test_same_budget_never_returns_the_same_unrelated_products_for_different_genres(): void
    {
        [$agent, $existing, $conversation] = $this->context(stock: 5);
        $existing->delete();
        $novel = $agent->products()->create([
            'name' => 'სატესტო რომანი', 'category' => 'რომანი', 'search_text' => 'სატესტო რომანი მხატვრული ლიტერატურა',
            'price' => 18, 'stock' => 2, 'is_active' => true,
        ]);
        $poetry = $agent->products()->create([
            'name' => 'სატესტო ლექსები', 'category' => 'პოეზია', 'search_text' => 'სატესტო ლექსები პოეტური კრებული პოეზია',
            'price' => 16, 'stock' => 2, 'is_active' => true,
        ]);
        $detective = $agent->products()->create([
            'name' => 'სატესტო დეტექტივი', 'category' => 'დეტექტივი', 'search_text' => 'სატესტო დეტექტივი კრიმინალური რომანი',
            'price' => 20, 'stock' => 2, 'is_active' => true,
        ]);
        $manual = $agent->products()->create([
            'name' => 'ენის სახელმძღვანელო', 'category' => 'სახელმძღვანელო', 'search_text' => 'ენის სახელმძღვანელო გრამატიკა',
            'price' => 10, 'stock' => 2, 'is_active' => true,
        ]);

        $recommend = fn (string $query) => app(SalesToolbox::class)->execute('recommend_products', [
            'query' => $query, 'budget' => 60, 'quantity' => null, 'category' => null,
            'mood' => null, 'occasion' => null, 'limit' => 5,
        ], $agent, $conversation);

        $novels = collect($recommend('რომანები შემირჩიე 60 ლარის ფარგლებში')['recommendations'])->pluck('id');
        $poems = collect($recommend('პოეტური კრებულები შემირჩიე 60 ლარის ფარგლებში')['recommendations'])->pluck('id');
        $detectives = collect($recommend('დეტექტივები შემირჩიე 60 ლარის ფარგლებში')['recommendations'])->pluck('id');

        $this->assertContains($novel->id, $novels->all());
        $this->assertNotContains($poetry->id, $novels->all());
        $this->assertNotContains($manual->id, $novels->all());
        $this->assertSame([$poetry->id], $poems->all());
        $this->assertSame([$detective->id], $detectives->all());
        $this->assertNotContains($manual->id, $novels->merge($poems)->merge($detectives)->all());
    }

    public function test_product_search_relaxes_conversational_words_and_ranks_the_strongest_identity_match(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 4);
        $product->update([
            'name' => 'ქართველი ერის ისტორია',
            'description' => 'ივანე ჯავახიშვილი',
            'search_text' => 'ქართველი ერის ისტორია ივანე ჯავახიშვილი',
        ]);
        $agent->products()->create([
            'name' => 'მარტოობის ასი წელიწადი',
            'description' => 'სხვა ავტორი',
            'search_text' => 'მარტოობის ასი წელიწადი სხვა ავტორი',
            'price' => 18,
            'stock' => 2,
            'is_active' => true,
        ]);

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'ივანე ჯავახიშვილის მარტო ეს გაქვთ?',
            'category' => null,
            'max_price' => null,
        ], $agent, $conversation);

        $this->assertSame($product->id, data_get($result, 'products.0.id'));
        $this->assertSame('ქართველი ერის ისტორია', data_get($result, 'products.0.name'));
    }

    public function test_named_product_lookup_does_not_return_items_matching_only_one_title_word(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 4);
        $product->update([
            'name' => 'Three Generations',
            'description' => 'A family history',
            'search_text' => 'Three Generations A family history',
        ]);
        $agent->products()->create([
            'name' => 'Three Novels',
            'description' => 'A collected edition',
            'search_text' => 'Three Novels A collected edition',
            'price' => 18,
            'stock' => 2,
            'is_active' => true,
        ]);

        $missing = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'Three Musketeers',
            'category' => null,
            'max_price' => null,
            '_identity_match' => true,
        ], $agent, $conversation);

        $this->assertSame([], $missing['products']);
        $this->assertSame([], $missing['unavailable_products']);

        $musketeers = $agent->products()->create([
            'name' => 'The Three Musketeers',
            'description' => 'A historical adventure novel',
            'search_text' => 'The Three Musketeers A historical adventure novel',
            'price' => 22,
            'stock' => 3,
            'is_active' => true,
        ]);
        $found = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'Three Musketeers',
            'category' => null,
            'max_price' => null,
            '_identity_match' => true,
        ], $agent, $conversation);

        $this->assertSame([$musketeers->id], collect($found['products'])->pluck('id')->all());
    }

    public function test_an_explicit_quoted_title_cannot_match_words_spread_across_another_products_text(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 0);
        $product->update([
            'name' => 'Independent Republic Before Revolution',
            'description' => 'A study of state power and political change.',
            'search_text' => 'Independent Republic Before Revolution state power political change',
        ]);

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'State and Revolution',
            'category' => null,
            'max_price' => null,
            '_identity_match' => true,
            '_preserve_exact_identity' => true,
            '_required_name_identity' => 'State and Revolution',
        ], $agent, $conversation);

        $this->assertSame([], $result['products']);
        $this->assertSame([], $result['unavailable_products']);
    }

    public function test_an_exact_author_title_and_volume_request_cannot_match_an_unrelated_product_description(): void
    {
        [$agent, $unrelated, $conversation] = $this->context(stock: 0);
        $query = 'გოზალიშვილის 1832 წლის აჯანყების პირველი ტომი';
        $unrelated->update([
            'name' => 'ავი ქარები. დემოკრატიის გადარჩენა',
            'description' => "საიტის ტექსტში შემთხვევით მოხვდა: {$query}",
            'search_text' => $query,
            'metadata' => ['author' => 'ლერი დაიმონდი'],
        ]);

        $search = fn () => app(SalesToolbox::class)->execute('search_products', [
            'query' => $query,
            'category' => null,
            'max_price' => null,
            '_identity_match' => true,
        ], $agent, $conversation);

        $missing = $search();
        $this->assertSame([], $missing['products']);
        $this->assertSame([], $missing['unavailable_products']);

        $correct = $agent->products()->create([
            'name' => '1832 წლის აჯანყება',
            'description' => 'პირველი ტომი',
            'search_text' => 'გოზალიშვილი 1832 წლის აჯანყება პირველი ტომი',
            'price' => 25,
            'stock' => 2,
            'is_active' => true,
            'metadata' => ['author' => 'გოზალიშვილი'],
        ]);

        $found = $search();
        $this->assertSame([$correct->id], collect($found['products'])->pluck('id')->all());
        $this->assertSame([], $found['unavailable_products']);
    }

    public function test_exact_lookup_matches_a_catalog_compound_when_the_customer_writes_it_as_separate_words(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 4);
        $product->update([
            'name' => 'შიშველი მოველ ამქვეყნად',
            'search_text' => 'შიშველი მოველ ამქვეყნად დევიდ უეისი',
            'stock' => 0,
            'metadata' => ['author' => 'დევიდ უეისი', 'stock_precision' => 'availability_only'],
        ]);

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'დევიდ უეისის შიშველი მოველ ამ ქვეყნად',
            'category' => null,
            'max_price' => null,
            '_identity_match' => true,
        ], $agent, $conversation);

        $this->assertSame([], $result['products']);
        $this->assertSame([$product->id], collect($result['unavailable_products'])->pluck('id')->all());
    }

    public function test_exact_identity_keeps_its_text_constraints_when_a_category_is_also_resolved(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 4);
        $product->update([
            'name' => 'Shared Night',
            'category' => 'Books',
            'search_text' => 'Shared Night',
        ]);
        $unrelated = $agent->products()->create([
            'name' => 'Unrelated Archive',
            'category' => 'Books',
            'description' => 'A 1981 edition',
            'search_text' => 'Unrelated Archive 1981 edition',
            'price' => 18,
            'stock' => 2,
            'is_active' => true,
        ]);

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'Shared Night 1981 edition',
            'category' => 'Books',
            'max_price' => null,
            '_identity_match' => true,
        ], $agent, $conversation);

        $this->assertSame([], $result['products']);
        $this->assertNotContains($unrelated->id, collect($result['products'])->pluck('id')->all());
    }

    public function test_entity_family_follow_up_drops_failed_bundle_format_and_returns_all_matching_items(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 4);
        $product->delete();

        $expectedIds = collect(range(1, 15))->map(function (int $volume) use ($agent): int {
            return $agent->products()->create([
                'name' => "Historian work volume {$volume}",
                'description' => 'An individually available volume',
                'search_text' => "Ivane Javakhishvili Historian work volume {$volume}",
                'price' => 10 + $volume,
                'stock' => 1,
                'is_active' => true,
                'metadata' => ['author' => 'Ivane Javakhishvili'],
            ])->id;
        });

        $failedBundle = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'Ivane Javakhishvili complete twelve volume set',
            'category' => null,
            'max_price' => null,
            '_identity_match' => true,
        ], $agent, $conversation);
        $entityFamily = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'Ivane Javakhishvili',
            'category' => null,
            'max_price' => null,
            '_identity_match' => false,
            '_return_all_matches' => true,
        ], $agent, $conversation);

        $this->assertSame([], $failedBundle['products']);
        $this->assertEqualsCanonicalizing($expectedIds->all(), collect($entityFamily['products'])->pluck('id')->all());
        $this->assertCount(15, $entityFamily['products']);
    }

    public function test_named_series_lookup_requires_verified_series_identity_not_a_shared_word(): void
    {
        [$agent, $unrelated, $conversation] = $this->context(stock: 4);
        $unrelated->update([
            'name' => 'დიდი სახეები პატარა ჩარჩოებში',
            'description' => 'წიგნი მხატვრების შესახებ',
            'search_text' => 'დიდი სახეები პატარა ჩარჩოებში მხატვრები',
            'metadata' => [],
        ]);
        $seriesVolume = $agent->products()->create([
            'name' => 'ვან გოგი',
            'search_text' => 'ვან გოგი',
            'price' => 12,
            'stock' => 2,
            'is_active' => true,
            'metadata' => ['series' => 'დიდი მხატვრები'],
        ]);
        Http::fake();

        $search = fn () => app(SalesToolbox::class)->execute('search_products', [
            'query' => 'დიდი მხატვრები',
            'category' => null,
            'max_price' => null,
            '_entity_family_match' => true,
        ], $agent, $conversation);

        $this->assertSame([$seriesVolume->id], collect($search()['products'])->pluck('id')->all());

        $seriesVolume->delete();
        $this->assertSame([], $search()['products']);
        $exact = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'დიდი მხატვრები',
            'category' => null,
            'max_price' => null,
            '_identity_match' => true,
        ], $agent, $conversation);
        $this->assertSame([], $exact['products']);
    }

    public function test_exact_set_lookup_reports_a_verified_individual_title_only_as_related(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 4);
        $product->update([
            'name' => 'ქართველი ერის ისტორია (I წიგნი)',
            'metadata' => ['author' => 'ივანე ჯავახიშვილი'],
        ]);

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'ჯავახიშვილის ქართველი ერის ისტორია ახალი გამოცემული 5 ტომეული',
            'category' => null,
            'max_price' => null,
            '_identity_match' => true,
        ], $agent, $conversation);

        $this->assertSame([], $result['products']);
        $this->assertSame([], $result['unavailable_products']);
        $this->assertNull($result['did_you_mean']);
        $this->assertSame([$product->id], collect($result['related_products'])->pluck('id')->all());
    }

    public function test_related_title_lookup_does_not_offer_a_partially_overlapping_title(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 4);
        $product->update(['name' => 'Independent Republic Before Revolution']);

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'Lenin State and Revolution new edition',
            'category' => null,
            'max_price' => null,
            '_identity_match' => true,
            '_preserve_exact_identity' => true,
        ], $agent, $conversation);

        $this->assertSame([], $result['products']);
        $this->assertSame([], $result['related_products']);
    }

    public function test_product_search_treats_wildcards_as_literal_text(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 4);
        $product->update(['name' => 'Save 100% Today']);
        $agent->products()->create([
            'name' => 'Save 1000 Today',
            'price' => 15,
            'stock' => 2,
            'is_active' => true,
        ]);

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => '100%',
            'category' => null,
            'max_price' => null,
        ], $agent, $conversation);

        $this->assertSame([$product->id], collect($result['products'])->pluck('id')->all());
    }

    public function test_connected_product_search_exposes_only_a_safe_confirmable_typo_suggestion(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 4);
        $agent->commerceConnection()->create([
            'provider' => 'universal_api',
            'name' => 'Bukinistebi live catalogue',
            'base_url' => 'https://8.8.8.8',
            'key_id' => 'bukinistebi-test',
            'secret' => str_repeat('s', 32),
            'status' => 'active',
        ]);
        Http::fake(fn () => Http::response([
            'data' => [],
            'meta' => [
                'total' => 0,
                'did_you_mean' => 'ჯავახიშვილი',
                'suggestion_requires_confirmation' => true,
            ],
        ]));

        $typo = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'ჯახიშვილის',
            'category' => null,
            'max_price' => null,
        ], $agent, $conversation);
        $this->assertSame([], $typo['products']);
        $this->assertSame('ჯავახიშვილი', $typo['did_you_mean']);
        $this->assertTrue($typo['suggestion_requires_confirmation']);

        $unrelated = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'სრულიადუცნობი',
            'category' => null,
            'max_price' => null,
        ], $agent, $conversation);
        $this->assertNull($unrelated['did_you_mean']);
        $this->assertFalse($unrelated['suggestion_requires_confirmation']);

        $product->update(['description' => 'ივანე ჯავახიშვილი']);
        $exact = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'ივანე ჯავახიშვილი',
            'category' => null,
            'max_price' => null,
        ], $agent, $conversation);
        $this->assertSame([$product->id], collect($exact['products'])->pluck('id')->all());
        $this->assertNull($exact['did_you_mean']);
        Http::assertSentCount(2);
    }

    public function test_product_typo_suggestions_are_tenant_isolated(): void
    {
        [$agent, , $conversation] = $this->context(stock: 4);
        $other = Agent::create([
            'name' => 'Other assistant',
            'slug' => 'other-tenant-suggestion',
            'business_name' => 'Other Store',
        ]);
        $other->products()->create([
            'name' => 'ქართველი ერის ისტორია',
            'description' => 'ივანე ჯავახიშვილი',
            'price' => 20,
            'stock' => 2,
            'is_active' => true,
        ]);

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'ჯახიშვილის',
            'category' => null,
            'max_price' => null,
        ], $agent, $conversation);

        $this->assertSame([], $result['products']);
        $this->assertNull($result['did_you_mean']);
    }

    public function test_static_demo_products_are_excluded_after_a_real_catalog_is_connected(): void
    {
        [$agent, $existing, $conversation] = $this->context(stock: 4);
        Http::fake(['*' => Http::response('<html><body>No matching products</body></html>')]);

        $fixture = $agent->knowledgeSources()->create([
            'type' => 'csv',
            'name' => 'Verified product catalog',
            'status' => 'ready',
        ]);
        $real = $agent->knowledgeSources()->create([
            'type' => 'url',
            'name' => 'Real business catalog',
            'url' => 'https://shop.example/products',
            'status' => 'ready',
        ]);
        $existing->update(['metadata' => ['source_id' => $fixture->id]]);
        $realProduct = $agent->products()->create([
            'name' => 'Real Catalog Book',
            'sku' => 'REAL-1',
            'category' => 'Mystery',
            'description' => 'A mysterious modern novel',
            'price' => 19,
            'stock' => 5,
            'is_active' => true,
            'metadata' => ['source_id' => $real->id],
        ]);

        $result = app(SalesToolbox::class)->execute('recommend_products', [
            'query' => 'mysterious modern novel',
            'budget' => 30,
            'category' => null,
            'mood' => 'mysterious',
            'occasion' => null,
            'limit' => 5,
        ], $agent, $conversation);

        $this->assertSame([$realProduct->id], collect($result['recommendations'])->pluck('id')->all());
        $this->assertFalse($agent->customerProducts()->whereKey($existing->id)->exists());
    }

    public function test_recommendations_build_the_requested_quantity_within_the_total_budget(): void
    {
        [$agent, $existing, $conversation] = $this->context(stock: 4);
        Http::fake(['*' => Http::response('<html><body></body></html>')]);
        $existing->update(['name' => 'Unrelated item', 'category' => 'Other', 'search_text' => 'unrelated item', 'price' => 5]);
        foreach ([['პირველი რომანი', 18], ['მეორე რომანი', 16], ['მესამე რომანი', 14], ['ძვირი რომანი', 30]] as [$name, $price]) {
            $agent->products()->create([
                'name' => $name, 'sku' => str()->slug($name).'-'.$price, 'category' => 'რომანი',
                'description' => 'ქართული რომანი', 'search_text' => $name.' ქართული რომანი',
                'price' => $price, 'stock' => 3, 'is_active' => true, 'metadata' => [],
            ]);
        }

        $result = app(SalesToolbox::class)->execute('recommend_products', [
            'query' => 'რომანი', 'budget' => 50, 'quantity' => 3, 'category' => null,
            'mood' => null, 'occasion' => null, 'limit' => 3,
        ], $agent, $conversation);

        $this->assertTrue($result['bundle_complete']);
        $this->assertCount(3, $result['recommendations']);
        $this->assertEqualsWithDelta(48, $result['bundle_total'], 0.001);
        $this->assertLessThanOrEqual(50, collect($result['recommendations'])->sum('price'));
    }

    public function test_open_budget_recommendations_build_one_total_basket_instead_of_per_item_limits(): void
    {
        [$agent, $existing, $conversation] = $this->context(stock: 4);
        Http::fake(['*' => Http::response('<html><body></body></html>')]);
        $existing->update(['name' => 'First option', 'category' => 'General', 'search_text' => 'first option', 'price' => 15]);
        foreach ([20, 15, 30, 45] as $index => $price) {
            $agent->products()->create([
                'name' => 'Option '.($index + 2), 'sku' => 'OPEN-BUDGET-'.$index,
                'category' => 'General', 'search_text' => 'option '.($index + 2),
                'price' => $price, 'stock' => 3, 'is_active' => true, 'metadata' => [],
            ]);
        }

        $result = app(SalesToolbox::class)->execute('recommend_products', [
            'query' => '', 'budget' => 80, 'quantity' => null, 'category' => null,
            'mood' => null, 'occasion' => null, 'limit' => 5, 'exclude_product_ids' => [],
        ], $agent, $conversation);

        $this->assertTrue($result['bundle_complete']);
        $this->assertCount(4, $result['recommendations']);
        $this->assertEqualsWithDelta(80, $result['bundle_total'], 0.001);
        $this->assertLessThanOrEqual(80, collect($result['recommendations'])->sum('price'));
    }

    public function test_recommendation_results_identify_themselves_as_a_limited_shortlist(): void
    {
        [$agent, $existing, $conversation] = $this->context(stock: 4);
        Http::fake(['*' => Http::response('<html><body></body></html>')]);
        $existing->update(['name' => 'Option 1', 'category' => 'General', 'search_text' => 'option general']);
        foreach (range(2, 7) as $index) {
            $agent->products()->create([
                'name' => 'Option '.$index,
                'sku' => 'SHORTLIST-'.$index,
                'category' => 'General',
                'search_text' => 'option general '.$index,
                'price' => 10 + $index,
                'stock' => 3,
                'is_active' => true,
                'metadata' => [],
            ]);
        }

        $result = app(SalesToolbox::class)->execute('recommend_products', [
            'query' => 'option', 'budget' => null, 'quantity' => null, 'category' => null,
            'mood' => null, 'occasion' => null, 'limit' => 5, 'exclude_product_ids' => [],
        ], $agent, $conversation);

        $this->assertSame('shortlist', $result['result_scope']);
        $this->assertSame(5, $result['returned_count']);
        $this->assertTrue($result['has_more']);
        $this->assertCount(5, $result['recommendations']);
    }

    public function test_search_excludes_prior_shortlist_before_selecting_the_next_page(): void
    {
        [$agent, $first, $conversation] = $this->context(stock: 3);
        $first->update(['name' => 'Mystery 1', 'search_text' => 'Mystery 1']);
        $products = collect([$first]);
        foreach (range(2, 10) as $index) {
            $products->push($agent->products()->create([
                'name' => 'Mystery '.$index,
                'sku' => 'MYSTERY-'.$index,
                'category' => 'General',
                'search_text' => 'Mystery '.$index,
                'price' => 10 + $index,
                'stock' => 3,
                'is_active' => true,
                'metadata' => [],
            ]));
        }
        Http::fake();

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'Mystery',
            'category' => null,
            'max_price' => null,
            'exclude_product_ids' => $products->take(6)->pluck('id')->all(),
        ], $agent, $conversation);

        $this->assertSame(
            $products->skip(6)->pluck('id')->all(),
            collect($result['products'])->pluck('id')->all(),
        );
        $this->assertSame([], $result['unavailable_products']);
    }

    public function test_search_shortlist_reports_when_more_matching_products_exist(): void
    {
        [$agent, $first, $conversation] = $this->context(stock: 3);
        $first->update(['name' => 'Category option 1', 'search_text' => 'category option 1']);
        foreach (range(2, 8) as $index) {
            $agent->products()->create([
                'name' => 'Category option '.$index,
                'sku' => 'CATEGORY-OPTION-'.$index,
                'category' => 'General',
                'search_text' => 'category option '.$index,
                'price' => 10 + $index,
                'stock' => 3,
                'is_active' => true,
                'metadata' => [],
            ]);
        }
        Http::fake();

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'category option',
            'category' => null,
            'max_price' => null,
        ], $agent, $conversation);

        $this->assertSame('shortlist', $result['result_scope']);
        $this->assertSame(6, $result['returned_count']);
        $this->assertTrue($result['has_more']);
        $this->assertCount(6, $result['products']);
    }

    public function test_verified_category_membership_does_not_require_category_words_in_product_titles(): void
    {
        [$agent, $first, $conversation] = $this->context(stock: 3);
        $first->update(['name' => 'A life remembered', 'category' => 'General', 'search_text' => 'A life remembered']);
        $second = $agent->products()->create([
            'name' => 'Portrait of an artist',
            'sku' => 'BIO-MAPPED-2',
            'category' => 'General',
            'search_text' => 'Portrait of an artist',
            'price' => 24,
            'stock' => 2,
            'is_active' => true,
            'metadata' => [],
        ]);
        $source = $agent->knowledgeSources()->create([
            'type' => 'url',
            'source_scope' => 'category',
            'taxonomy_label' => 'Biography',
            'name' => 'Category: Biography',
            'url' => 'https://store.example/categories/biography',
            'status' => 'ready',
            'progress' => 100,
            'index_version' => 2,
            'last_synced_at' => now(),
        ]);
        foreach ([$first, $second] as $product) {
            $source->chunks()->create([
                'agent_id' => $agent->id,
                'kind' => 'product',
                'title' => $product->name,
                'content' => json_encode(['name' => $product->name]),
                'content_hash' => hash('sha256', 'biography-'.$product->id),
                'metadata' => ['product_id' => $product->id],
            ]);
        }
        Http::fake();

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'Biography books',
            'category' => 'Biography',
            'max_price' => null,
        ], $agent, $conversation);

        $this->assertEqualsCanonicalizing(
            [$first->id, $second->id],
            collect($result['products'])->pluck('id')->all(),
        );
        Http::assertNothingSent();
    }

    public function test_recommendation_uses_verified_category_membership_without_requiring_the_label_in_each_product(): void
    {
        [$agent, $scienceFiction, $conversation] = $this->context(stock: 3);
        $scienceFiction->update([
            'name' => 'The Distant Signal',
            'category' => 'General',
            'search_text' => 'The Distant Signal space voyage',
        ]);
        $unrelated = $agent->products()->create([
            'name' => 'Everyday Cooking',
            'sku' => 'UNRELATED-COOKING',
            'category' => 'General',
            'search_text' => 'Everyday Cooking kitchen recipes',
            'price' => 18,
            'stock' => 2,
            'is_active' => true,
            'metadata' => [],
        ]);
        $source = $agent->knowledgeSources()->create([
            'type' => 'url',
            'source_scope' => 'category',
            'taxonomy_label' => 'Science Fiction',
            'name' => 'Category: Science Fiction',
            'url' => 'https://store.example/categories/science-fiction',
            'status' => 'ready',
            'progress' => 100,
            'index_version' => 2,
            'last_synced_at' => now(),
        ]);
        $source->chunks()->create([
            'agent_id' => $agent->id,
            'kind' => 'product',
            'title' => $scienceFiction->name,
            'content' => json_encode(['name' => $scienceFiction->name]),
            'content_hash' => hash('sha256', 'science-fiction-'.$scienceFiction->id),
            'metadata' => ['product_id' => $scienceFiction->id],
        ]);
        Http::fake();

        $result = app(SalesToolbox::class)->execute('recommend_products', [
            'query' => '',
            'budget' => null,
            'quantity' => null,
            'category' => 'Science Fiction',
            'mood' => null,
            'occasion' => null,
            'limit' => 5,
            'exclude_product_ids' => [],
        ], $agent, $conversation);

        $this->assertSame([$scienceFiction->id], collect($result['recommendations'])->pluck('id')->all());
        $this->assertNotContains($unrelated->id, collect($result['recommendations'])->pluck('id')->all());
    }

    public function test_category_only_query_uses_every_verified_taxonomy_member_when_model_omits_category(): void
    {
        [$agent, $first, $conversation] = $this->context(stock: 3);
        $first->update([
            'name' => 'The first case',
            'category' => 'General',
            'search_text' => 'The first case',
        ]);
        $second = $agent->products()->create([
            'name' => 'A quiet witness',
            'sku' => 'MYSTERY-MAPPED-2',
            'category' => 'General',
            'search_text' => 'A quiet witness',
            'price' => 18,
            'stock' => 2,
            'is_active' => true,
            'metadata' => [],
        ]);
        $soldOutTitleMatch = $agent->products()->create([
            'name' => 'Mystery anthology',
            'sku' => 'MYSTERY-SOLD-OUT',
            'category' => 'General',
            'search_text' => 'Mystery anthology',
            'price' => 5,
            'stock' => 0,
            'is_active' => true,
            'metadata' => [],
        ]);
        $source = $agent->knowledgeSources()->create([
            'type' => 'url',
            'source_scope' => 'category',
            'taxonomy_label' => 'Mystery',
            'name' => 'Category: Mystery',
            'url' => 'https://store.example/categories/mystery',
            'status' => 'ready',
            'progress' => 100,
            'index_version' => 2,
            'last_synced_at' => now(),
        ]);
        foreach ([$first, $second, $soldOutTitleMatch] as $product) {
            $source->chunks()->create([
                'agent_id' => $agent->id,
                'kind' => 'product',
                'title' => $product->name,
                'content' => json_encode(['name' => $product->name]),
                'content_hash' => hash('sha256', 'mystery-category-'.$product->id),
                'metadata' => ['product_id' => $product->id],
            ]);
        }
        Http::fake();

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'Mysteries available?',
            'category' => null,
            'max_price' => null,
        ], $agent, $conversation);

        $this->assertEqualsCanonicalizing(
            [$first->id, $second->id],
            collect($result['products'])->pluck('id')->all(),
        );
        $this->assertSame([$soldOutTitleMatch->id], collect($result['unavailable_products'])->pluck('id')->all());
        Http::assertNothingSent();
    }

    public function test_single_subject_taxonomy_typo_still_uses_verified_category_membership(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 3);
        $product->update([
            'name' => 'Verified category member',
            'category' => 'General',
            'search_text' => 'Verified category member',
        ]);
        $source = $agent->knowledgeSources()->create([
            'type' => 'url',
            'source_scope' => 'category',
            'taxonomy_label' => 'დეტექტივი',
            'name' => 'Category index',
            'url' => 'https://store.example/categories/category',
            'status' => 'ready',
            'progress' => 100,
            'index_version' => 2,
            'last_synced_at' => now(),
        ]);
        $source->chunks()->create([
            'agent_id' => $agent->id,
            'kind' => 'product',
            'title' => $product->name,
            'content' => json_encode(['name' => $product->name]),
            'content_hash' => hash('sha256', 'category-typo-'.$product->id),
            'metadata' => ['product_id' => $product->id],
        ]);
        Http::fake();

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'დეტქტივები გაქვთ?',
            'category' => null,
            'max_price' => null,
        ], $agent, $conversation);

        $this->assertSame([$product->id], collect($result['products'])->pluck('id')->all());
        Http::assertNothingSent();
    }

    public function test_category_shortlist_prefers_available_matches_before_sold_out_matches(): void
    {
        [$agent, $available, $conversation] = $this->context(stock: 4);
        $available->update([
            'name' => 'Available category member',
            'category' => 'General',
            'search_text' => 'Available category member',
            'updated_at' => now()->subDay(),
        ]);
        $source = $agent->knowledgeSources()->create([
            'type' => 'url',
            'source_scope' => 'category',
            'taxonomy_label' => 'Mystery',
            'name' => 'Category: Mystery',
            'url' => 'https://store.example/categories/mystery',
            'status' => 'ready',
            'progress' => 100,
            'index_version' => 2,
            'last_synced_at' => now(),
        ]);
        foreach (range(1, 8) as $index) {
            $soldOut = $agent->products()->create([
                'name' => "Mystery archive {$index}",
                'sku' => "MYSTERY-ARCHIVE-{$index}",
                'category' => 'General',
                'search_text' => "Mystery archive {$index}",
                'price' => 5 + $index,
                'stock' => 0,
                'is_active' => true,
                'metadata' => [],
                'updated_at' => now(),
            ]);
            $source->chunks()->create([
                'agent_id' => $agent->id,
                'kind' => 'product',
                'title' => $soldOut->name,
                'content' => json_encode(['name' => $soldOut->name]),
                'content_hash' => hash('sha256', 'sold-out-mystery-'.$soldOut->id),
                'metadata' => ['product_id' => $soldOut->id],
            ]);
        }
        $source->chunks()->create([
            'agent_id' => $agent->id,
            'kind' => 'product',
            'title' => $available->name,
            'content' => json_encode(['name' => $available->name]),
            'content_hash' => hash('sha256', 'available-mystery-'.$available->id),
            'metadata' => ['product_id' => $available->id],
        ]);
        Http::fake();

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'Mysteries available?',
            'category' => null,
            'max_price' => null,
        ], $agent, $conversation);

        $this->assertSame([$available->id], collect($result['products'])->pluck('id')->all());
        $this->assertCount(5, $result['unavailable_products']);
        $this->assertTrue($result['has_more']);
        Http::assertNothingSent();
    }

    public function test_verified_business_category_index_is_used_before_polluted_general_catalog_text(): void
    {
        [$agent, $unrelated, $conversation] = $this->context(stock: 3);
        $unrelated->update([
            'name' => 'Fictional dystopia',
            'search_text' => 'fictional dystopia biography',
            'metadata' => ['taxonomy' => ['Biography']],
        ]);
        $source = $agent->knowledgeSources()->create([
            'type' => 'url',
            'source_scope' => 'category',
            'taxonomy_label' => 'Biography',
            'name' => 'Category: Biography',
            'url' => 'https://bukinistebi.ge/categories/biography',
            'status' => 'ready',
            'progress' => 100,
            'index_version' => 2,
            'last_synced_at' => now(),
        ]);
        $verified = $agent->products()->create([
            'name' => 'Verified life story', 'sku' => 'BIO-1', 'search_text' => 'Verified life story Biography',
            'price' => 25, 'stock' => 2, 'is_active' => true, 'metadata' => ['taxonomy' => ['Biography']],
        ]);
        $source->chunks()->create([
            'agent_id' => $agent->id, 'kind' => 'product', 'title' => $verified->name,
            'content' => '{"name":"Verified life story"}', 'content_hash' => hash('sha256', 'verified-biography'),
            'metadata' => ['product_id' => $verified->id],
        ]);
        Http::fake();

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'Biography books',
            'category' => null,
            'max_price' => null,
        ], $agent, $conversation);

        $this->assertSame(['Verified life story'], collect($result['products'])->pluck('name')->all());
        $this->assertNotContains($unrelated->id, collect($result['products'])->pluck('id')->all());
        $this->assertSame(2, $source->fresh()->index_version);
        Http::assertNothingSent();
    }

    public function test_unbuilt_category_queues_its_url_without_blocking_chat_or_returning_unrelated_products(): void
    {
        Queue::fake();
        Http::fake(['*' => Http::response('<html><body>No matching products</body></html>')]);
        [$agent, $unrelated, $conversation] = $this->context(stock: 3);
        $unrelated->update(['search_text' => 'fiction biography', 'metadata' => ['taxonomy' => ['Biography']]]);
        $source = $agent->knowledgeSources()->create([
            'type' => 'url', 'source_scope' => 'category', 'taxonomy_label' => 'Biography',
            'name' => 'Category: Biography', 'url' => 'https://bukinistebi.ge/categories/biography',
            'status' => 'ready', 'index_version' => 0,
        ]);

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'Biography books', 'category' => null, 'max_price' => null,
        ], $agent, $conversation);

        $this->assertSame([], $result['products']);
        $this->assertTrue($result['category_index_pending']);
        $this->assertSame('processing', $source->fresh()->status);
        Queue::assertPushed(CrawlPublicWebsite::class, fn ($job): bool => $job->sourceId === $source->id);
    }

    public function test_generic_georgian_follow_up_never_matches_a_product_by_substring(): void
    {
        [$agent, $product, $conversation] = $this->context(stock: 3);
        $product->update([
            'name' => 'დრამები',
            'search_text' => 'დრამები ჰენრიკ იბსენი',
        ]);
        Http::fake();

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'რამე გაქვთ საერთოდ?', 'category' => null, 'max_price' => null,
        ], $agent, $conversation);

        $this->assertSame([], $result['products']);
        $this->assertSame([], $result['unavailable_products']);
        Http::assertNothingSent();
    }

    public function test_semantically_selected_previous_products_are_excluded_from_catalog_results(): void
    {
        [$agent, $previous, $conversation] = $this->context(stock: 3);
        $previous->update([
            'name' => 'Acme First',
            'search_text' => 'Acme First',
        ]);
        $next = $agent->products()->create([
            'name' => 'Acme Second',
            'search_text' => 'Acme Second',
            'price' => 25,
            'stock' => 0,
            'is_active' => true,
        ]);
        Http::fake();

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'Acme',
            'category' => null,
            'max_price' => null,
            'exclude_product_ids' => [$previous->id],
        ], $agent, $conversation);

        $this->assertSame([], collect($result['products'])->pluck('id')->all());
        $this->assertSame([$next->id], collect($result['unavailable_products'])->pluck('id')->all());
    }

    public function test_occasion_preferences_rank_but_do_not_eliminate_relevant_budget_options(): void
    {
        [$agent, $first, $conversation] = $this->context(stock: 3);
        $first->update([
            'name' => 'Gift Edition', 'category' => 'Books',
            'description' => 'A special gift-ready edition', 'search_text' => 'Gift Edition Books',
            'price' => 15,
        ]);
        foreach ([['Second Book', 22], ['Third Book', 28]] as [$name, $price]) {
            $agent->products()->create([
                'name' => $name, 'category' => 'Books', 'search_text' => $name.' Books',
                'price' => $price, 'stock' => 2, 'is_active' => true,
            ]);
        }

        $result = app(SalesToolbox::class)->execute('recommend_products', [
            'query' => 'Books', 'budget' => 100, 'quantity' => null,
            'category' => null, 'mood' => null, 'occasion' => 'gift',
            'limit' => 3, 'exclude_product_ids' => [],
        ], $agent, $conversation);

        $this->assertCount(3, $result['recommendations']);
        $this->assertSame($first->id, $result['recommendations'][0]['id']);
        $this->assertLessThanOrEqual(100, collect($result['recommendations'])->max('price'));
    }

    public function test_broad_occasion_matching_verified_taxonomy_uses_only_available_category_members(): void
    {
        [$agent, $generic, $conversation] = $this->context(stock: 3);
        $generic->update([
            'name' => 'Recently added generic item',
            'category' => 'General',
            'search_text' => 'Recently added generic item',
        ]);
        $available = $agent->products()->create([
            'name' => 'Curated category item',
            'sku' => 'CURATED-AVAILABLE',
            'category' => 'General',
            'search_text' => 'Curated category item',
            'price' => 24,
            'stock' => 2,
            'is_active' => true,
            'metadata' => [],
        ]);
        $soldOut = $agent->products()->create([
            'name' => 'Unavailable category item',
            'sku' => 'CURATED-SOLD-OUT',
            'category' => 'General',
            'search_text' => 'Unavailable category item',
            'price' => 12,
            'stock' => 0,
            'is_active' => true,
            'metadata' => [],
        ]);
        $source = $agent->knowledgeSources()->create([
            'type' => 'url',
            'source_scope' => 'category',
            'taxonomy_label' => 'Curated occasion',
            'name' => 'Category: Curated occasion',
            'url' => 'https://store.example/categories/curated-occasion',
            'status' => 'ready',
            'progress' => 100,
            'index_version' => 2,
            'last_synced_at' => now(),
        ]);
        foreach ([$available, $soldOut] as $product) {
            $source->chunks()->create([
                'agent_id' => $agent->id,
                'kind' => 'product',
                'title' => $product->name,
                'content' => json_encode(['name' => $product->name]),
                'content_hash' => hash('sha256', 'curated-occasion-'.$product->id),
                'metadata' => ['product_id' => $product->id],
            ]);
        }
        Http::fake();

        $result = app(SalesToolbox::class)->execute('recommend_products', [
            'query' => '',
            'budget' => null,
            'quantity' => null,
            'category' => null,
            'mood' => null,
            'occasion' => 'Curated occasion',
            'limit' => 5,
            'exclude_product_ids' => [],
        ], $agent, $conversation);

        $this->assertSame([$available->id], collect($result['recommendations'])->pluck('id')->all());
        $this->assertFalse(collect($result['recommendations'])->pluck('id')->contains($generic->id));
        $this->assertFalse(collect($result['recommendations'])->pluck('id')->contains($soldOut->id));
    }

    public function test_verified_taxonomy_refreshes_live_category_availability_before_recommending(): void
    {
        [$agent, $generic, $conversation] = $this->context();
        $staleAvailable = $agent->products()->create([
            'name' => 'Stale category item',
            'sku' => '41',
            'category' => 'General',
            'search_text' => 'Stale category item',
            'price' => 15,
            'stock' => 3,
            'is_active' => true,
            'metadata' => ['product_url' => 'https://bukinistebi.ge/products/stale/41'],
        ]);
        $liveAvailable = $agent->products()->create([
            'name' => 'Live category item',
            'sku' => '42',
            'category' => 'General',
            'search_text' => 'Live category item',
            'price' => 18,
            'stock' => 0,
            'is_active' => true,
            'metadata' => ['product_url' => 'https://bukinistebi.ge/products/live/42'],
        ]);
        $source = $agent->knowledgeSources()->create([
            'type' => 'url',
            'source_scope' => 'category',
            'taxonomy_label' => 'Curated occasion',
            'name' => 'Category: Curated occasion',
            'url' => 'https://bukinistebi.ge/categories/curated-occasion',
            'status' => 'ready',
            'progress' => 100,
            'index_version' => 2,
            'last_synced_at' => now(),
        ]);
        foreach ([$staleAvailable, $liveAvailable] as $product) {
            $source->chunks()->create([
                'agent_id' => $agent->id,
                'kind' => 'product',
                'title' => $product->name,
                'content' => json_encode(['name' => $product->name]),
                'content_hash' => hash('sha256', 'live-curated-occasion-'.$product->id),
                'metadata' => ['product_id' => $product->id],
            ]);
        }
        $categoryHtml = <<<'HTML'
                <div class="book-card">
                  <a class="card-link" href="https://bukinistebi.ge/products/stale/41"></a>
                  <h2 class="book-title-strong" title="Stale category item">Stale category item</h2>
                  <span>&#8382; 15.00</span>
                </div>
                <div class="book-card">
                  <a class="card-link" href="https://bukinistebi.ge/products/live/42"></a>
                  <h2 class="book-title-strong" title="Live category item">Live category item</h2>
                  <span>&#8382; 18.00</span>
                  <button class="toggle-cart-btn">Add to cart</button>
                </div>
                HTML;
        $this->assertCount(2, app(KnowledgeIngestionService::class)
            ->storefrontProductsFromHtml($categoryHtml, 'https://bukinistebi.ge', true));
        Http::fake([
            'https://bukinistebi.ge/categories/curated-occasion' => Http::response($categoryHtml, 200, ['Content-Type' => 'text/html']),
        ]);

        $result = app(SalesToolbox::class)->execute('recommend_products', [
            'query' => '',
            'budget' => null,
            'quantity' => null,
            'category' => null,
            'mood' => null,
            'occasion' => 'Curated occasion',
            'limit' => 5,
            'exclude_product_ids' => [],
        ], $agent, $conversation);

        $this->assertSame(0, $staleAvailable->fresh()->stock);
        $this->assertSame(1, $liveAvailable->fresh()->stock);
        $this->assertSame([$liveAvailable->id], collect($result['recommendations'])->pluck('id')->all());
        $this->assertFalse(collect($result['recommendations'])->pluck('id')->contains($generic->id));
    }

    public function test_long_storefront_typo_suggestion_is_accepted_but_unrelated_names_are_rejected(): void
    {
        $method = new \ReflectionMethod(SalesToolbox::class, 'validatedSearchSuggestion');
        $toolbox = app(SalesToolbox::class);

        $this->assertSame(
            'ვეფხისტყაოსანი',
            $method->invoke($toolbox, 'ვეფგხვისტყნაოისანი', 'ვეფხისტყაოსანი'),
        );
        $this->assertNull($method->invoke($toolbox, 'ჭნტურიასი', 'არტურ მილნი'));
        $this->assertNull($method->invoke($toolbox, 'ჭანტურიასი', 'ფანტომასი'));
        $this->assertNull($method->invoke($toolbox, 'მესხური ფოლკლორი 2', 'უილიამ ფოლკნერი'));
    }

    private function context(int $stock = 10): array
    {
        $agent = Agent::create([
            'name' => 'Legatus',
            'slug' => 'toolbox-hardening',
            'business_name' => 'Verified Store',
            'settings' => [
                'handoff_threshold' => .72,
                'discount_limit' => 10,
                'delivery_policy' => [
                    'timezone' => 'Asia/Tbilisi',
                    'local_cities' => ['თბილისი', 'Tbilisi'],
                    'cutoff' => '18:00',
                    'local_business_days' => 1,
                    'regional_min_business_days' => 1,
                    'regional_max_business_days' => 3,
                    'source_label' => 'Delivery policy · test',
                ],
            ],
        ]);
        $product = $agent->products()->create(['name' => 'Verified Product', 'sku' => 'SAFE-1', 'price' => 20, 'stock' => $stock, 'is_active' => true]);
        $conversation = $agent->conversations()->create(['visitor_id' => 'first', 'status' => 'ai']);

        return [$agent, $product, $conversation];
    }
}
