<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\Conversation;
use App\Services\KnowledgeIngestionService;
use App\Services\PublicStorefrontCatalog;
use App\Services\SalesAgentService;
use App\Services\SalesToolbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PublicStorefrontCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'legatus.semantic_orchestration_enabled' => false,
            'services.openai.key' => null,
        ]);
    }

    public function test_catalog_url_ingestion_accepts_public_product_cards_with_prices(): void
    {
        [$agent] = $this->context();
        $source = $agent->knowledgeSources()->firstOrFail();
        Http::fake([
            'https://bukinistebi.ge/books' => Http::response($this->searchCardsHtml(), 200, ['Content-Type' => 'text/html']),
        ]);

        app(KnowledgeIngestionService::class)->ingest($source);

        $this->assertSame('ready', $source->fresh()->status);
        $this->assertSame(1, $source->fresh()->items_found);
        $this->assertDatabaseHas('products', [
            'agent_id' => $agent->id,
            'name' => 'საიუბილეო საარქივო გამოცემა',
            'price' => 14,
            'stock' => 1,
            'is_active' => true,
        ]);
    }

    public function test_named_taxonomy_source_enriches_every_imported_product_for_category_search(): void
    {
        [$agent] = $this->context();
        $source = $agent->knowledgeSources()->firstOrFail();
        $source->update(['name' => 'ჟანრი: თრილერი, მისტიკა']);
        Http::fake([
            'https://bukinistebi.ge/books' => Http::response($this->searchCardsHtml(), 200, ['Content-Type' => 'text/html']),
        ]);

        app(KnowledgeIngestionService::class)->ingest($source);

        $product = $agent->products()->firstOrFail();
        $this->assertSame([], data_get($product->metadata, 'genres'));
        $this->assertSame(['თრილერი', 'მისტიკა'], data_get($product->metadata, 'taxonomy'));
        $this->assertStringContainsString('თრილერი', $product->search_text);
        $this->assertStringContainsString('მისტიკა', $product->search_text);

        $categorySource = $agent->knowledgeSources()->create([
            'type' => 'url',
            'name' => 'კატეგორია: ცომეული',
            'url' => 'https://bukinistebi.ge/books',
            'status' => 'ready',
        ]);
        app(KnowledgeIngestionService::class)->ingest($categorySource);

        $this->assertEqualsCanonicalizing(
            ['თრილერი', 'მისტიკა', 'ცომეული'],
            data_get($product->fresh()->metadata, 'taxonomy'),
        );
    }

    public function test_public_storefront_url_discovers_and_verifies_a_product_without_store_code(): void
    {
        [$agent, $conversation] = $this->context();
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/search?title=')) {
                $this->assertStringContainsString('title=%E1%83%98%E1%83%90%E1%83%A8%E1%83%95%E1%83%98%E1%83%9A%E1%83%98', $request->url());

                return Http::response($this->searchCardsHtml(), 200, ['Content-Type' => 'text/html']);
            }

            if (str_contains($request->url(), '/books/paolo-iashvili/42')) {
                return Http::response('<div class="product-price"><strong>14 ₾</strong><span class="old-price">20 ₾</span></div><input id="maxquantity" value="1">', 200, ['Content-Type' => 'text/html']);
            }

            return Http::response([], 404);
        });
        config(['services.openai.key' => 'must-not-be-called']);

        $reply = app(SalesAgentService::class)->reply($agent, 'იაშვილის რა გაქვთ?', $conversation);

        $this->assertFalse($reply['handoff']);
        $this->assertCount(1, $reply['products']);
        $this->assertStringContainsString('პაოლო იაშვილი', $reply['text']);
        $this->assertStringContainsString('20.00 ₾-ის ნაცვლად 14.00 ₾', $reply['text']);
        $this->assertStringContainsString('30% ფასდაკლება', $reply['text']);
        $this->assertStringContainsString('მარაგში 1 ც.', $reply['text']);
        $product = $agent->products()->firstOrFail();
        $check = app(SalesToolbox::class)->execute('check_stock', [
            'product_id' => $product->id,
            'quantity' => 1,
        ], $agent, $conversation);
        $this->assertSame('exact', $check['stock_precision']);
        $this->assertSame(1, $check['stock']);
        $this->assertDatabaseHas('products', [
            'agent_id' => $agent->id,
            'name' => 'საიუბილეო საარქივო გამოცემა',
            'price' => 14,
            'stock' => 1,
            'is_active' => true,
        ]);
        Http::assertSentCount(4);
    }

    public function test_public_search_reads_detail_description_before_applying_a_required_catalog_term(): void
    {
        [$agent, $conversation] = $this->context();
        $searchHtml = <<<'HTML'
        <div id="search-results">
          <div class="card book-card">
            <a class="card-link" href="https://bukinistebi.ge/books/anthology/2773"><img src="https://bukinistebi.ge/storage/anthology.webp"></a>
            <h2 class="book-title-strong">Modern Anthology</h2>
            <a class="book-author-link">Galaktion</a>
            <p>₾ <span>20.00</span></p>
            <button class="toggle-cart-btn">Add</button>
          </div>
          <div class="card book-card">
            <a class="card-link" href="https://bukinistebi.ge/books/artistic-flowers/2052"><img src="https://bukinistebi.ge/storage/artistic-flowers.webp"></a>
            <h2 class="book-title-strong">Artistic Flowers</h2>
            <a class="book-author-link">Galaktion</a>
            <p><span class="text-secondary">₾ 20.00</span> ₾ <span>14.00</span></p>
            <button class="toggle-cart-btn">Add</button>
          </div>
        </div>
        HTML;
        Http::fake(function ($request) use ($searchHtml) {
            if (str_contains($request->url(), '/search?title=')) {
                return Http::response($searchHtml, 200, ['Content-Type' => 'text/html']);
            }
            if (str_contains($request->url(), '/books/anthology/2773')) {
                return Http::response('<section id="description">A modern anthology first published in 1987.</section>');
            }
            if (str_contains($request->url(), '/books/artistic-flowers/2052')) {
                return Http::response(<<<'HTML'
                <script type="application/ld+json">
                {"@type":"Product","name":"Artistic Flowers","offers":{"price":"14.00","priceCurrency":"GEL"},"additionalProperty":[{"@type":"PropertyValue","name":"Weight","value":"2 kg"}]}
                </script>
                <section id="description">A facsimile preserving every detail of the volume published in 1919.</section>
                HTML);
            }

            return Http::response(['items' => [], 'didYouMean' => null]);
        });

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'Galaktion',
            'category' => null,
            'language' => null,
            'match_scope' => 'entity_family',
            'max_price' => null,
            'exclude_product_ids' => [],
            '_required_catalog_terms' => ['1919'],
        ], $agent, $conversation);

        $this->assertSame(['Artistic Flowers'], collect($result['products'])->pluck('name')->all());
        $this->assertStringContainsString(
            '1919',
            (string) $agent->products()->where('name', 'Artistic Flowers')->value('description'),
        );
        $this->assertContains('Weight', data_get(
            $agent->products()->where('name', 'Artistic Flowers')->firstOrFail()->metadata,
            'attributes',
        ));
        $this->assertContains('2 kg', data_get(
            $agent->products()->where('name', 'Artistic Flowers')->firstOrFail()->metadata,
            'attributes',
        ));
        $this->assertSame([], $result['unavailable_products']);
    }

    public function test_public_search_never_follows_a_cross_origin_product_url(): void
    {
        [$agent, $conversation] = $this->context();
        Http::fake([
            'https://bukinistebi.ge/search?title=*' => Http::response('<html></html>'),
            'https://bukinistebi.ge/search/suggest*' => Http::response(['items' => [[
                'title' => 'Untrusted result',
                'author' => 'Unknown',
                'url' => 'https://attacker.example/books/stolen/1',
                'sold' => false,
            ]], 'didYouMean' => null]),
            '*' => Http::response([], 500),
        ]);

        $reply = app(SalesAgentService::class)->reply($agent, 'უცნობი წიგნი გაქვთ?', $conversation);

        $this->assertFalse($reply['handoff']);
        $this->assertSame([], $reply['products']);
        $this->assertDatabaseCount('products', 0);
        Http::assertSentCount(2);
    }

    public function test_public_search_relaxes_a_natural_question_to_its_strongest_product_phrase(): void
    {
        [$agent, $conversation] = $this->context();
        Http::fake(function ($request) {
            $url = rawurldecode($request->url());
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $parameters);
            if (($parameters['title'] ?? null) === 'ივანე ჯავახიშვილი') {
                return Http::response(str_replace('პაოლო იაშვილი', 'ივანე ჯავახიშვილი', $this->searchCardsHtml()), 200, ['Content-Type' => 'text/html']);
            }
            if (str_contains($url, '/books/paolo-iashvili/42')) {
                return Http::response('<div class="product-price"><strong>14 ₾</strong></div><input id="maxquantity" value="1">', 200, ['Content-Type' => 'text/html']);
            }

            return Http::response('<html></html>', 200, ['Content-Type' => 'text/html']);
        });
        config(['services.openai.key' => 'must-not-be-called']);

        $reply = app(SalesAgentService::class)->reply($agent, 'ივანე ჯავახიშვილის მარტო ეს გაქვთ?', $conversation);

        $this->assertFalse($reply['handoff']);
        $this->assertCount(1, $reply['products']);
        $this->assertStringContainsString('საიუბილეო საარქივო გამოცემა', $reply['text']);
        $this->assertGreaterThanOrEqual(2, Http::recorded()->count());
    }

    public function test_public_search_tries_the_exact_title_phrase_before_inflection_alternatives_exhaust_the_budget(): void
    {
        [$agent, $conversation] = $this->context();
        $productHtml = <<<'HTML'
        <div id="search-results">
          <div class="card book-card">
            <a class="card-link" href="https://bukinistebi.ge/books/rur/3141"><img src="https://bukinistebi.ge/storage/rur.webp"></a>
            <h2 class="book-title-strong">R.U.R. - როსუმის უნივერსალური რობოტები</h2>
            <a class="book-author-link">კარელ ჩაპეკი</a>
            <p>₾ <span>15.00</span></p>
            <input class="quantity" name="quantity" type="number" value="120">
            <button class="toggle-cart-btn" data-product-id="3141">კალათაში</button>
          </div>
        </div>
        HTML;
        Http::fake(function ($request) use ($productHtml) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $parameters);
            if (str_contains($request->url(), '/search?title=')) {
                return Http::response(
                    ($parameters['title'] ?? null) === 'როსუმის უნივერსალური რობოტები'
                        ? $productHtml
                        : '<div id="search-results"></div>',
                    200,
                    ['Content-Type' => 'text/html'],
                );
            }
            if (str_contains($request->url(), '/books/rur/3141')) {
                return Http::response('<div class="product-price"><strong>15 ₾</strong></div>');
            }
            if (str_contains($request->url(), '/search/suggest')) {
                return Http::response(['items' => [], 'didYouMean' => null]);
            }

            return Http::response([], 404);
        });

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'კარელ ჩაპეკის R.U.R. როსუმის უნივერსალური რობოტები',
            'category' => null,
            'max_price' => null,
            '_identity_match' => true,
        ], $agent, $conversation);

        $this->assertSame('R.U.R. - როსუმის უნივერსალური რობოტები', data_get($result, 'products.0.name'));
        $this->assertSame('კარელ ჩაპეკი', data_get($result, 'products.0.author'));
        Http::assertSent(function ($request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $parameters);

            return str_contains($request->url(), '/search?title=')
                && ($parameters['title'] ?? null) === 'როსუმის უნივერსალური რობოტები';
        });
    }

    public function test_public_search_preserves_exact_title_words_while_varying_one_inflected_word(): void
    {
        [$agent, $conversation] = $this->context();
        $productHtml = <<<'HTML'
        <div id="search-results">
          <div class="card book-card">
            <a class="card-link" href="https://bukinistebi.ge/books/artistuli-yvavilebi/2052"><img src="https://bukinistebi.ge/storage/artistuli-yvavilebi.webp"></a>
            <h2 class="book-title-strong">თავის ქალა არტისტული ყვავილები</h2>
            <a class="book-author-link">გალაკტიონ ტაბიძე</a>
            <p>₾ <span>15.00</span></p>
            <input class="quantity" name="quantity" type="number" value="1">
            <button class="toggle-cart-btn" data-product-id="2052">კალათაში</button>
          </div>
        </div>
        HTML;
        Http::fake(function ($request) use ($productHtml) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $parameters);
            if (str_contains($request->url(), '/search?title=')) {
                return Http::response(
                    ($parameters['title'] ?? null) === 'თავის ქალა არტისტული ყვავილები'
                        ? $productHtml
                        : '<div id="search-results"></div>',
                    200,
                    ['Content-Type' => 'text/html'],
                );
            }
            if (str_contains($request->url(), '/books/artistuli-yvavilebi/2052')) {
                return Http::response('<div class="product-price"><strong>15 ₾</strong></div><input id="maxquantity" value="1">');
            }
            if (str_contains($request->url(), '/search/suggest')) {
                return Http::response(['items' => [], 'didYouMean' => null]);
            }

            return Http::response([], 404);
        });

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'თავის ქალა არტისტული ყვავილებით',
            'category' => null,
            'language' => null,
            'match_scope' => 'exact_identity',
            'max_price' => null,
            'exclude_product_ids' => [],
        ], $agent, $conversation);

        $this->assertSame('თავის ქალა არტისტული ყვავილები', data_get($result, 'products.0.name'));
        Http::assertSent(function ($request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $parameters);

            return str_contains($request->url(), '/search?title=')
                && ($parameters['title'] ?? null) === 'თავის ქალა არტისტული ყვავილები';
        });
    }

    public function test_public_search_finds_a_compound_title_even_when_the_customer_reverses_its_parts(): void
    {
        [$agent, $conversation] = $this->context();
        $productHtml = <<<'HTML'
        <div id="search-results"><div class="card book-card">
          <a class="card-link" href="https://bukinistebi.ge/books/compound/1430"><img src="https://bukinistebi.ge/storage/compound.webp"></a>
          <h2 class="book-title-strong">ქალი ქვიშაში / ადამიანი ყუთი</h2>
          <a class="book-author-link">კობო აბე</a><p>₾ <span>60.00</span></p>
          <input class="quantity" name="quantity" value="1"><button class="toggle-cart-btn">კალათაში</button>
        </div></div>
        HTML;
        Http::fake(function ($request) use ($productHtml) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $parameters);
            if (str_contains($request->url(), '/search?title=')) {
                return Http::response(
                    ($parameters['title'] ?? null) === 'ქალი ქვიშაში'
                        ? $productHtml
                        : '<div id="search-results"></div>',
                    200,
                    ['Content-Type' => 'text/html'],
                );
            }
            if (str_contains($request->url(), '/books/compound/1430')) {
                return Http::response('<div class="product-price"><strong>60 ₾</strong></div>');
            }

            return Http::response(['items' => [], 'didYouMean' => null]);
        });

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'კობო აბეს ადამიანი ყუთი და ქალი ქვიშაში',
            'category' => null,
            'max_price' => null,
            '_identity_match' => true,
        ], $agent, $conversation);

        $this->assertSame('ქალი ქვიშაში / ადამიანი ყუთი', data_get($result, 'products.0.name'));
        $this->assertSame('კობო აბე', data_get($result, 'products.0.author'));
        $this->assertNull($result['did_you_mean']);
    }

    public function test_public_search_rejects_unrelated_recommendation_cards_on_an_empty_result_page(): void
    {
        [$agent, $conversation] = $this->context();
        Http::fake([
            'https://bukinistebi.ge/search?title=*' => Http::response($this->searchCardsHtml(), 200, ['Content-Type' => 'text/html']),
            'https://bukinistebi.ge/search/suggest*' => Http::response(['items' => [], 'didYouMean' => null]),
        ]);

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'პაულო კოელიოს',
            'category' => null,
            'max_price' => null,
        ], $agent, $conversation);

        $this->assertSame([], $result['products']);
        $this->assertDatabaseMissing('products', [
            'agent_id' => $agent->id,
            'name' => 'საიუბილეო საარქივო გამოცემა',
        ]);
    }

    public function test_public_search_imports_dedicated_results_but_does_not_show_them_without_indexed_relevance(): void
    {
        [$agent, $conversation] = $this->context();
        $actualResult = str_replace(
            ['საიუბილეო საარქივო გამოცემა', 'პაოლო იაშვილი'],
            ['ნომერი პირველი', 'ოლივერ კანი'],
            $this->searchCardsHtml(),
        );
        $unrelatedRecommendation = str_replace(
            ['საიუბილეო საარქივო გამოცემა', 'პაოლო იაშვილი'],
            ['დათა თუთაშხია', 'ჭაბუა ამირეჯიბი'],
            $this->searchCardsHtml(),
        );
        Http::fake([
            'https://bukinistebi.ge/search/suggest*' => Http::response(['items' => [], 'didYouMean' => null]),
            'https://bukinistebi.ge/search?title=*' => Http::response(
                '<div id="search-results">'.$actualResult.'</div>'
                .'<section class="recommendations">'.$unrelatedRecommendation.'</section>',
                200,
                ['Content-Type' => 'text/html'],
            ),
            'https://bukinistebi.ge/books/paolo-iashvili/42' => Http::response('<div class="product-price"><strong>14 ₾</strong></div>'),
        ]);

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'სპორტი',
            'category' => null,
            'max_price' => null,
        ], $agent, $conversation);

        $this->assertSame([], $result['products']);
        $this->assertDatabaseHas('products', ['agent_id' => $agent->id, 'name' => 'ნომერი პირველი']);
        $this->assertDatabaseMissing('products', ['agent_id' => $agent->id, 'name' => 'დათა თუთაშხია']);
    }

    public function test_recommendation_searches_the_live_storefront_instead_of_using_only_the_cached_first_page(): void
    {
        [$agent, $conversation] = $this->context();
        Http::fake(function ($request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $parameters);
            if (str_contains($request->url(), '/search?title=')
                && in_array($parameters['title'] ?? null, ['ფილოსოფიური', 'ფილოსოფი', 'ფილოსოფია'], true)) {
                return Http::response(
                    str_replace(
                        ['საიუბილეო საარქივო გამოცემა', 'პაოლო იაშვილი'],
                        ['ფილოსოფიური ეტიუდები', 'შალვა ნუცუბიძე'],
                        $this->searchCardsHtml(),
                    ),
                    200,
                    ['Content-Type' => 'text/html'],
                );
            }
            if (str_contains($request->url(), '/books/paolo-iashvili/42')) {
                return Http::response('<div class="product-price"><strong>14 ₾</strong></div>');
            }

            return Http::response('<html></html>', 200, ['Content-Type' => 'text/html']);
        });

        $result = app(SalesToolbox::class)->execute('recommend_products', [
            'query' => 'ფილოსოფიური წიგნები მირჩიე',
            'budget' => null,
            'category' => null,
            'mood' => null,
            'occasion' => null,
            'limit' => 3,
        ], $agent, $conversation);

        $this->assertSame('ფილოსოფიური ეტიუდები', data_get($result, 'recommendations.0.name'));
        $this->assertSame('შალვა ნუცუბიძე', data_get($result, 'recommendations.0.author'));
        $this->assertGreaterThan(0, data_get($result, 'recommendations.0.score'));
    }

    public function test_unbuilt_named_category_reads_its_authoritative_url_before_general_site_search(): void
    {
        [$agent, $conversation] = $this->context();
        $agent->knowledgeSources()->create([
            'type' => 'url',
            'source_scope' => 'category',
            'taxonomy_label' => 'დეტექტივი',
            'name' => 'Category: დეტექტივი',
            'url' => 'https://bukinistebi.ge/categories/detective',
            'status' => 'ready',
            'index_version' => 0,
        ]);
        $categoryHtml = str_replace(
            ['საიუბილეო საარქივო გამოცემა', 'პაოლო იაშვილი'],
            ['დეტექტიური ამბავი', 'ტესტ ავტორი'],
            $this->searchCardsHtml(),
        );
        Http::fake([
            'https://bukinistebi.ge/categories/detective' => Http::response($categoryHtml, 200, ['Content-Type' => 'text/html']),
            '*' => Http::response('<html></html>', 200, ['Content-Type' => 'text/html']),
        ]);

        $result = app(PublicStorefrontCatalog::class)->discoverCategory($agent, 'დეტექტივები შემომთავაზე');

        $this->assertGreaterThan(0, $result['imported'], json_encode($result, JSON_UNESCAPED_UNICODE));
        Http::assertSent(fn ($request): bool => $request->url() === 'https://bukinistebi.ge/categories/detective');
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/search?title='));
    }

    public function test_live_text_search_never_replaces_complete_genre_matches_with_unrelated_cards(): void
    {
        [$agent, $conversation] = $this->context();
        $firstThriller = $agent->products()->create([
            'name' => 'პირველი თრილერი',
            'sku' => 'THRILLER-1',
            'category' => 'წიგნები',
            'search_text' => 'პირველი თრილერი',
            'price' => 20,
            'stock' => 2,
            'is_active' => true,
            'metadata' => ['genres' => ['თრილერი']],
        ]);
        $secondThriller = $agent->products()->create([
            'name' => 'მეორე თრილერი',
            'sku' => 'THRILLER-2',
            'category' => 'წიგნები',
            'search_text' => 'მეორე თრილერი',
            'price' => 22,
            'stock' => 3,
            'is_active' => true,
            'metadata' => ['genres' => ['თრილერი']],
        ]);
        $schoolCard = str_replace(
            ['საიუბილეო საარქივო გამოცემა', 'პაოლო იაშვილი'],
            ['სასკოლო მოთხრობები', 'სხვა ავტორი'],
            $this->searchCardsHtml(),
        );
        Http::fake(function ($request) use ($schoolCard) {
            if (str_contains($request->url(), '/search?title=')) {
                return Http::response('<div id="search-results">'.$schoolCard.'</div>');
            }
            if (str_contains($request->url(), '/books/paolo-iashvili/42')) {
                return Http::response('<div class="product-price"><strong>14 ₾</strong></div>');
            }

            return Http::response([], 404);
        });

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'თრილერი',
            'category' => null,
            'max_price' => null,
        ], $agent, $conversation);

        $this->assertEqualsCanonicalizing(
            [$firstThriller->id, $secondThriller->id],
            collect($result['products'])->pluck('id')->all(),
        );
        $this->assertNotContains('სასკოლო მოთხრობები', collect($result['products'])->pluck('name')->all());
    }

    public function test_natural_lookup_uses_store_suggestions_and_hides_sold_out_duplicate_when_available_exists(): void
    {
        [$agent, $conversation] = $this->context();
        config([
            'legatus.semantic_orchestration_enabled' => false,
            'services.openai.key' => null,
        ]);
        Http::fake(function ($request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $parameters);

            if ($path === '/search') {
                return Http::response('<html><body><div id="search-results"></div></body></html>');
            }
            if ($path === '/search/suggest') {
                return Http::response([
                    'items' => str_contains((string) ($parameters['q'] ?? ''), 'დუბლინელ') ? [
                        [
                            'title' => 'დუბლინელები',
                            'author' => 'ჯეიმზ ჯოისი',
                            'url' => 'https://bukinistebi.ge/books/dublinelebi/2387',
                            'sold' => false,
                        ],
                        [
                            'title' => 'დუბლინელები',
                            'author' => 'ჯეიმზ ჯოისი',
                            'url' => 'https://bukinistebi.ge/books/dublinelebi/1621',
                            'sold' => true,
                        ],
                    ] : [],
                    'didYouMean' => null,
                ]);
            }
            if (in_array($path, ['/books/dublinelebi/2387', '/books/dublinelebi/1621'], true)) {
                $price = $path === '/books/dublinelebi/2387' ? '9.00' : '7.00';

                return Http::response(
                    '<script type="application/ld+json">'.json_encode([
                        '@context' => 'https://schema.org',
                        '@type' => 'Product',
                        'name' => 'დუბლინელები',
                        'offers' => [
                            '@type' => 'Offer',
                            'price' => $price,
                            // Deliberately stale: the suggestion's sold flag
                            // must override this for the second listing.
                            'availability' => 'https://schema.org/InStock',
                        ],
                    ], JSON_UNESCAPED_UNICODE).'</script>',
                );
            }

            return Http::response([], 404);
        });

        $result = app(SalesAgentService::class)->reply(
            $agent,
            'ჯოისის დუბლინელები გაქვთ?',
            $conversation,
        );

        $this->assertSame(
            'დუბლინელები',
            data_get($result, 'products.0.name'),
            json_encode([
                'result' => $result,
                'database' => $agent->products()->get()->toArray(),
                'requests' => collect(Http::recorded())->map(fn (array $record): string => $record[0]->url())->all(),
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
        );
        $this->assertSame(9.0, (float) data_get($result, 'products.0.price'));
        $this->assertCount(1, $result['products']);
        $this->assertStringContainsString('მარაგშია', $result['text']);
        $this->assertStringNotContainsString('მარაგში არ არის', $result['text']);
        $this->assertStringNotContainsString('მარაგში 1 ც.', $result['text']);
        $this->assertSame(['search_products', 'check_stock'], $result['tools_used']);
        $this->assertDatabaseCount('products', 2);
        $this->assertDatabaseHas('agent_runs', [
            'conversation_id' => $conversation->id,
            'provider' => 'local',
            'model' => 'verified-catalog-responder',
        ]);
    }

    public function test_configured_search_page_finds_exact_sold_out_product_without_suggestions(): void
    {
        [$agent, $conversation] = $this->context();
        $agent->update(['settings' => array_merge($agent->settings ?? [], [
            'catalog_search_url' => 'https://bukinistebi.ge/custom-search',
        ])]);
        $exactSoldOut = str_replace(
            [
                'საიუბილეო საარქივო გამოცემა',
                'პაოლო იაშვილი',
                'https://bukinistebi.ge/books/paolo-iashvili/42',
                'toggle-cart-btn',
            ],
            [
                'იოანე მინჩხის პოეზია',
                'იოანე მინჩხი',
                'https://bukinistebi.ge/books/ioane-minchkhis-poezia/1560',
                'sold-product',
            ],
            $this->searchCardsHtml(),
        );
        Http::fake(function ($request) use ($exactSoldOut) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if ($path === '/custom-search') {
                // The real storefront can place unrelated fallback cards in
                // the same search-results container.
                return Http::response(
                    '<div id="search-results">'.$exactSoldOut.$this->searchCardsHtml().'</div>',
                    200,
                    ['Content-Type' => 'text/html'],
                );
            }

            return Http::response([], 404);
        });

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'იოანე მინჩხის პოეზია გაქვთ?',
            'category' => null,
            'max_price' => null,
        ], $agent, $conversation);

        $this->assertSame([], $result['products']);
        $this->assertSame('იოანე მინჩხის პოეზია', data_get($result, 'unavailable_products.0.name'));
        $this->assertFalse(data_get($result, 'unavailable_products.0.available'));
        $this->assertNotContains('საიუბილეო საარქივო გამოცემა', collect($result['products'])->pluck('name')->all());
        Http::assertSent(fn ($request): bool => str_starts_with($request->url(), 'https://bukinistebi.ge/custom-search?title='));
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/suggest'));
    }

    public function test_first_exact_lookup_returns_every_same_name_sold_out_listing_discovered_live(): void
    {
        [$agent, $conversation] = $this->context();
        $card = function (int $id): string {
            return <<<HTML
            <div class="card book-card">
              <a class="card-link" href="https://bukinistebi.ge/books/shared-title/{$id}"><img src="https://bukinistebi.ge/storage/{$id}.webp"></a>
              <h2 class="book-title-strong" title="Shared Night">Shared Night</h2>
              <a class="book-author-link">Verified Creator</a>
              <p>₾ <span>9.00</span></p>
              <span class="sold-product">Sold out</span>
            </div>
            HTML;
        };
        $searchRequests = 0;
        Http::fake(function ($request) use ($card, &$searchRequests) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if ($path === '/search') {
                $searchRequests++;
                $cards = $searchRequests === 1 ? $card(101) : $card(101).$card(102);

                return Http::response('<div id="search-results">'.$cards.'</div>', 200, ['Content-Type' => 'text/html']);
            }
            if (in_array($path, ['/books/shared-title/101', '/books/shared-title/102'], true)) {
                return Http::response('<div class="product-price"><strong>9 ₾</strong></div>');
            }

            return Http::response(['items' => [], 'didYouMean' => null]);
        });

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'Shared Night',
            'category' => null,
            'max_price' => null,
            '_identity_match' => true,
            '_return_all_matches' => true,
        ], $agent, $conversation);

        $this->assertSame([], $result['products']);
        $this->assertSame(
            [101, 102],
            collect($result['unavailable_products'])->pluck('sku')->map(fn ($sku): int => (int) $sku)->sort()->values()->all(),
            json_encode([
                'result' => $result,
                'products' => $agent->products()->get()->toArray(),
                'requests' => collect(Http::recorded())->map(fn (array $record): string => rawurldecode($record[0]->url()))->all(),
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
        );
        $this->assertSame('complete', $result['result_scope']);
        Http::assertSent(function ($request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $parameters);

            return ($parameters['title'] ?? null) === 'Shared Night';
        });
    }

    public function test_exact_lookup_uses_live_product_attributes_to_select_the_requested_edition(): void
    {
        [$agent, $conversation] = $this->context();
        $card = fn (int $id): string => <<<HTML
        <div class="card book-card">
          <a class="card-link" href="https://bukinistebi.ge/books/shared-night/{$id}"><img src="https://bukinistebi.ge/storage/{$id}.webp"></a>
          <h2 class="book-title-strong" title="Shared Night">Shared Night</h2>
          <a class="book-author-link">Verified Creator</a>
          <button class="toggle-cart-btn">Buy</button>
          <span>&#8382; 15.00</span>
        </div>
        HTML;

        $searchRequests = 0;
        Http::fake(function ($request) use ($card, &$searchRequests) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/search') {
                $searchRequests++;
                $cards = $searchRequests === 4
                    ? $card(1981).$card(1984)
                    : '';

                return Http::response('<div id="search-results">'.$cards.'</div>');
            }
            if ($path === '/books/shared-night/1981') {
                return Http::response('<table><tr><th>Publication edition</th><td>1981</td></tr></table>');
            }
            if ($path === '/books/shared-night/1984') {
                return Http::response('<table><tr><th>Publication edition</th><td>1984</td></tr></table>');
            }

            return Http::response(['items' => [], 'didYouMean' => null]);
        });

        $result = app(SalesToolbox::class)->execute('search_products', [
            'query' => 'Shared Night 1981 edition',
            'category' => null,
            'max_price' => null,
            '_identity_match' => true,
        ], $agent, $conversation);

        $this->assertSame(
            [1981],
            collect($result['products'])->pluck('sku')->map(fn ($sku): int => (int) $sku)->all(),
            json_encode([
                'result' => $result,
                'products' => $agent->products()->get()->toArray(),
                'requests' => collect(Http::recorded())->map(fn (array $record): string => rawurldecode($record[0]->url()))->all(),
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
        );
        $this->assertStringContainsString('Publication edition: 1981', (string) $agent->products()->where('sku', '1981')->value('search_text'));
        $this->assertSame(['Publication edition: 1981'], data_get($agent->products()->where('sku', '1981')->firstOrFail()->metadata, 'attributes'));
    }

    /** @return array{Agent, Conversation} */
    private function context(): array
    {
        $agent = Agent::create([
            'name' => 'ანასტასია',
            'slug' => 'public-storefront-test',
            'business_name' => 'bukinistebi.ge',
            'channels' => ['web'],
            'settings' => ['catalog_url' => 'https://bukinistebi.ge/books'],
            'is_active' => true,
        ]);
        $agent->knowledgeSources()->create([
            'type' => 'url',
            'name' => 'Bukinistebi public catalog',
            'url' => 'https://bukinistebi.ge/books',
            'status' => 'ready',
        ]);
        $conversation = $agent->conversations()->create([
            'visitor_id' => 'public-storefront-customer',
            'channel' => 'widget',
            'status' => 'ai',
        ]);

        return [$agent, $conversation];
    }

    private function searchCardsHtml(): string
    {
        return <<<'HTML'
        <!doctype html><html><body>
        <div class="card book-card">
          <a class="card-link" href="https://bukinistebi.ge/books/paolo-iashvili/42">
            <img src="https://bukinistebi.ge/storage/paolo.webp">
          </a>
          <h2 class="book-title-strong" title="საიუბილეო საარქივო გამოცემა">საიუბილეო საარქივო გამოცემა</h2>
          <a class="book-author-link">პაოლო იაშვილი</a>
          <p>₾ <span>14.00</span></p>
          <input class="quantity" name="quantity" type="number" value="1">
          <button class="toggle-cart-btn" data-product-id="42">კალათაში</button>
        </div>
        </body></html>
        HTML;
    }
}
