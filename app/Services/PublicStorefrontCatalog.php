<?php

namespace App\Services;

use App\Models\Agent;
use Illuminate\Support\Str;

class PublicStorefrontCatalog
{
    public function __construct(private KnowledgeIngestionService $ingestion) {}

    /** @return array{imported: int, product_ids: list<int>, did_you_mean: ?string, source: ?array} */
    public function discoverCategory(Agent $agent, string $query): array
    {
        $needle = Str::lower(trim($query));
        $source = $agent->knowledgeSources()
            ->where('type', 'url')
            ->where('source_scope', 'category')
            ->whereNotNull('url')
            ->get()
            ->first(function ($source) use ($needle): bool {
                $label = Str::lower(trim((string) $source->taxonomy_label));
                $stem = mb_strlen($label) >= 6 ? mb_substr($label, 0, -1) : $label;

                return $label !== '' && (
                    Str::contains($needle, $label)
                    || Str::contains($label, $needle)
                    || ($stem !== '' && Str::contains($needle, $stem))
                );
            });

        if (! $source) {
            return ['imported' => 0, 'product_ids' => [], 'did_you_mean' => null, 'source' => null];
        }

        try {
            $response = $this->ingestion->fetchPublicUrl((string) $source->url, ['Accept' => 'text/html'], 5, 1);
            $parts = parse_url((string) $source->url);
            $origin = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '');
            $products = $this->ingestion->storefrontProductsFromHtml($response->body(), $origin, true);
            if ($products === []) {
                return ['imported' => 0, 'product_ids' => [], 'did_you_mean' => null, 'source' => $this->sourceEvidence((string) $source->url)];
            }

            $result = $this->ingestion->importDiscoveredUrlProducts($source, $products);

            return [
                'imported' => (int) $result['found'],
                'product_ids' => $this->importedProductIds($agent, $products),
                'did_you_mean' => null,
                'source' => $this->sourceEvidence((string) $source->url),
            ];
        } catch (\Throwable $exception) {
            report($exception);

            return ['imported' => 0, 'product_ids' => [], 'did_you_mean' => null, 'source' => null];
        }
    }

    /** @return array{imported: int, product_ids: list<int>, did_you_mean: ?string, source: ?array} */
    public function discover(Agent $agent, string $query, array $alternatives = []): array
    {
        $source = $this->catalogSource($agent);
        if (! $source || ! $this->validQuery($query)) {
            return ['imported' => 0, 'product_ids' => [], 'did_you_mean' => null, 'source' => null];
        }

        $parts = parse_url((string) $source->url);
        $origin = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '');
        if ($origin === 'https://' && empty($parts['host'])) {
            return ['imported' => 0, 'product_ids' => [], 'did_you_mean' => null, 'source' => null];
        }

        // Natural questions often wrap the actual product identity in extra
        // conversational words. Try the full query first, then a bounded set
        // of strongest contiguous phrases. This is generic query relaxation,
        // not a list of hard-coded customer sentences.
        foreach ($this->queryCandidates($query, $alternatives) as $candidate) {
            try {
                $searchPage = $this->ingestion->fetchPublicUrl(
                    $this->storefrontEndpointUrl($agent, $origin, 'catalog_search_url', '/search', 'title', $candidate),
                    ['Accept' => 'text/html'],
                    5,
                    1,
                );
                $dedicatedResults = $this->ingestion->hasDedicatedStorefrontSearchResults($searchPage->body());
                $parsedProducts = $this->ingestion->storefrontProductsFromHtml(
                    $searchPage->body(),
                    $origin,
                    $dedicatedResults,
                );
                // Some storefront "search results" containers also include
                // promoted or fallback cards. A dedicated container tells us
                // where to parse, not that every card matches the query.
                $products = $this->relevantProducts($parsedProducts, $candidate);
                if ($dedicatedResults && $parsedProducts !== [] && $products === []) {
                    // Keep the storefront snapshot fresh, but continue to the
                    // exact suggestion endpoint instead of treating promoted
                    // cards as the answer to this query.
                    $this->ingestion->importDiscoveredUrlProducts($source, $parsedProducts);
                }
                if ($products !== []) {
                    $products = $this->enrichProductDetails($products, $parts);
                    $result = $this->ingestion->importDiscoveredUrlProducts($source, $products);

                    return [
                        'imported' => (int) $result['found'],
                        'product_ids' => $this->importedProductIds($agent, $products),
                        'did_you_mean' => null,
                        'source' => $this->sourceEvidence((string) $source->url),
                    ];
                }
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        $payload = null;
        foreach ($this->queryCandidates($query, $alternatives) as $candidate) {
            try {
                $response = $this->ingestion->fetchPublicUrl(
                    $this->storefrontEndpointUrl($agent, $origin, 'catalog_suggest_url', '/search/suggest', 'q', $candidate),
                    ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'],
                    5,
                    1,
                );
                $candidatePayload = $response->json();
            } catch (\Throwable $exception) {
                report($exception);
                continue;
            }

            if (! is_array($candidatePayload) || ! is_array($candidatePayload['items'] ?? null)) {
                continue;
            }

            $payload ??= $candidatePayload;
            if ($candidatePayload['items'] !== []) {
                $payload = $candidatePayload;
                break;
            }
        }

        if (! is_array($payload) || ! is_array($payload['items'] ?? null)) {
            return ['imported' => 0, 'product_ids' => [], 'did_you_mean' => null, 'source' => null];
        }

        $products = [];
        foreach (collect($payload['items'])->filter(fn ($item): bool => is_array($item))->take(3) as $item) {
            $url = is_string($item['url'] ?? null) ? trim($item['url']) : '';
            if (! $this->sameOriginProductUrl($url, $parts)) {
                continue;
            }

            try {
                $detail = $this->ingestion->fetchPublicUrl($url, ['Accept' => 'text/html'], 5, 1);
                $attributeFacts = $this->ingestion->storefrontAttributeFactsFromHtml($detail->body());
                foreach ($this->ingestion->structuredProductsFromHtml($detail->body()) as $product) {
                    $product['url'] ??= $url;
                    if (empty($product['sku']) && preg_match('#/(\d+)(?:\?.*)?$#', $url, $idMatch)) {
                        $product['sku'] = $idMatch[1];
                    }
                    $product['author'] ??= $item['author'] ?? null;
                    $product['image'] ??= $item['image'] ?? null;
                    // Storefront suggestions often carry fresher availability
                    // than stale or incorrect JSON-LD on the detail page.
                    if (is_bool($item['sold'] ?? null)) {
                        $product['availability'] = $item['sold'] ? 'OutOfStock' : 'InStock';
                    } else {
                        $product['availability'] ??= 'InStock';
                    }
                    $product['stock_precision'] = 'availability_only';
                    $product['attributes'] = $attributeFacts;
                    $products[] = $product;
                }
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        $result = $products === []
            ? ['found' => 0]
            : $this->ingestion->importDiscoveredUrlProducts($source, $products);
        $suggestion = is_string($payload['didYouMean'] ?? null)
            ? trim($payload['didYouMean'])
            : null;

        return [
            'imported' => (int) ($result['found'] ?? 0),
            'product_ids' => $this->importedProductIds($agent, $products),
            'did_you_mean' => $suggestion !== '' ? $suggestion : null,
            'source' => $this->sourceEvidence((string) $source->url),
        ];
    }

    /** @param list<array> $products
     * @return list<int>
     */
    private function importedProductIds(Agent $agent, array $products): array
    {
        $urls = collect($products)
            ->pluck('url')
            ->filter(fn ($url): bool => is_string($url) && $url !== '')
            ->unique()
            ->values();

        if ($urls->isEmpty()) {
            return [];
        }

        return $agent->products()
            ->whereIn('metadata->product_url', $urls->all())
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    private function sourceEvidence(string $url): array
    {
        return [
            'type' => 'public_storefront',
            'label' => parse_url($url, PHP_URL_HOST).' public catalog',
            'reference' => $url,
            'freshness' => now()->toIso8601String(),
        ];
    }

    private function catalogSource(Agent $agent)
    {
        $configured = trim((string) data_get($agent->settings, 'catalog_url', ''));

        return $agent->knowledgeSources()
            ->where('type', 'url')
            ->when($configured !== '', fn ($query) => $query->where('url', $configured))
            ->whereNotNull('url')
            ->orderByDesc('id')
            ->first();
    }

    private function storefrontEndpointUrl(
        Agent $agent,
        string $origin,
        string $setting,
        string $defaultPath,
        string $queryParameter,
        string $query,
    ): string {
        $configured = trim((string) data_get($agent->settings, $setting, ''));
        $base = $configured !== '' ? $configured : $origin.$defaultPath;
        $parts = parse_url($base);
        $originParts = parse_url($origin);

        // Admin-configured discovery endpoints may change the path, but they
        // must remain on the catalog's own origin so customer queries are not
        // leaked to an unrelated host.
        if (! is_array($parts)
            || ! is_array($originParts)
            || Str::lower((string) ($parts['scheme'] ?? '')) !== Str::lower((string) ($originParts['scheme'] ?? ''))
            || Str::lower((string) ($parts['host'] ?? '')) !== Str::lower((string) ($originParts['host'] ?? ''))) {
            $base = $origin.$defaultPath;
            $parts = parse_url($base);
        }

        parse_str((string) ($parts['query'] ?? ''), $parameters);
        $parameters[$queryParameter] = $query;
        $path = (string) ($parts['path'] ?? $defaultPath);
        $port = isset($parts['port']) ? ':'.(int) $parts['port'] : '';

        return (string) ($parts['scheme'] ?? 'https').'://'.(string) ($parts['host'] ?? '').$port.$path.'?'.http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }

    private function validQuery(string $query): bool
    {
        $query = trim($query);

        return mb_strlen($query) >= 2
            && mb_strlen($query) <= 150
            && ! preg_match('/[\x00-\x1F\x7F]/', $query);
    }

    /** @return list<string> */
    private function queryCandidates(string $query, array $alternatives = []): array
    {
        $query = preg_replace('/\s+/u', ' ', trim($query)) ?? '';
        $tokens = preg_split('/[^\pL\pN%_+\-.]+/u', Str::lower($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $alternativeTokens = collect($alternatives)
            ->flatMap(fn (string $alternative): array => preg_split(
                '/[^\pL\pN%_+\-.]+/u',
                Str::lower($alternative),
                -1,
                PREG_SPLIT_NO_EMPTY,
            ) ?: [])
            ->reject(fn (string $token): bool => in_array($token, $tokens, true))
            ->filter(fn (string $token): bool => mb_strlen($token) >= 3)
            ->sortByDesc(fn (string $token): int => mb_strlen($token))
            ->values();

        $phrases = [];
        foreach (array_filter([3, 2], fn (int $size): bool => count($tokens) >= $size) as $size) {
            for ($offset = 0; $offset + $size <= count($tokens); $offset++) {
                $slice = array_slice($tokens, $offset, $size);
                $phrases[] = [
                    'text' => implode(' ', $slice),
                    'weight' => array_sum(array_map('mb_strlen', $slice)),
                ];
            }
        }
        usort($phrases, fn (array $left, array $right): int => $right['weight'] <=> $left['weight']);

        return collect([$query])
            ->merge(collect($phrases)->pluck('text'))
            // Try strong contiguous pieces of the customer's exact wording
            // before inflection alternatives. Otherwise tokens derived from
            // those alternatives can exhaust the bounded request budget and
            // the storefront never receives the exact title portion.
            ->merge($alternatives)
            ->merge($alternativeTokens)
            ->merge(collect($tokens)->sortByDesc(fn (string $token): int => mb_strlen($token)))
            ->filter(fn (string $candidate): bool => mb_strlen($candidate) >= 3)
            ->unique()
            ->take(8)
            ->values()
            ->all();
    }

    private function sameOriginProductUrl(string $url, array $catalogParts): bool
    {
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);

        return ($parts['scheme'] ?? null) === ($catalogParts['scheme'] ?? null)
            && Str::lower((string) ($parts['host'] ?? '')) === Str::lower((string) ($catalogParts['host'] ?? ''))
            && str_starts_with((string) ($parts['path'] ?? ''), '/books/');
    }

    /** @param list<array> $products
     * @return list<array>
     */
    private function relevantProducts(array $products, string $query): array
    {
        $tokens = collect(preg_split('/[^\pL\pN]+/u', Str::lower($query), -1, PREG_SPLIT_NO_EMPTY) ?: [])
            ->filter(fn (string $token): bool => mb_strlen($token) >= 3)
            ->reject(fn (string $token): bool => in_array($token, [
                'what', 'have', 'show', 'find', 'book', 'books',
                'რა', 'რას', 'გაქვთ', 'გაქვს', 'მაჩვენე', 'მომიძებნე', 'წიგნი', 'წიგნები',
            ], true))
            ->flatMap(fn (string $token): array => $this->catalogQueryVariants($token))
            ->unique()
            ->values();
        if ($tokens->isEmpty()) {
            return [];
        }

        return collect($products)->filter(function (array $product) use ($tokens): bool {
            $haystack = Str::lower(implode(' ', array_filter([
                $product['name'] ?? null,
                $product['author'] ?? null,
                $product['category'] ?? null,
                $product['description'] ?? null,
            ], 'is_scalar')));

            return $tokens->contains(fn (string $token): bool => str_contains($haystack, $token));
        })->values()->all();
    }

    /** @return list<string> */
    private function catalogQueryVariants(string $token): array
    {
        $variants = [$token];
        if (preg_match('/^[\x{10D0}-\x{10FF}]+$/u', $token)) {
            if (Str::endsWith($token, 'ური') && mb_strlen($token) > 6) {
                $stem = mb_substr($token, 0, -3);
                $variants[] = $stem;
                $variants[] = $stem.'ა';
            }
            foreach (['იდან', 'თან', 'თვის', 'გან', 'ის', 'ით', 'ად', 'ზე', 'ში', 'მა', 'ემ', 'ს'] as $suffix) {
                if (Str::endsWith($token, $suffix) && mb_strlen($token) > mb_strlen($suffix) + 2) {
                    $variants[] = mb_substr($token, 0, -mb_strlen($suffix));
                    break;
                }
            }
        }

        return array_values(array_unique($variants));
    }

    /** @param list<array> $products
     * @return list<array>
     */
    private function enrichProductDetails(array $products, array $catalogParts): array
    {
        foreach (array_slice(array_keys($products), 0, 3) as $index) {
            $url = (string) ($products[$index]['url'] ?? '');
            if (! $this->sameOriginProductUrl($url, $catalogParts)) {
                continue;
            }

            try {
                $detail = $this->ingestion->fetchPublicUrl($url, ['Accept' => 'text/html']);
                $structuredProduct = collect($this->ingestion->structuredProductsFromHtml($detail->body()))
                    ->first(fn ($product): bool => is_array($product));
                if (is_array($structuredProduct)) {
                    // Search cards identify candidates, but they intentionally
                    // carry only a small subset of product facts. Fill every
                    // missing structured product field from the detail page;
                    // keep the fresher listing price, URL and availability.
                    $products[$index] = array_replace($structuredProduct, $products[$index]);
                }
                $products[$index]['attributes'] = collect([
                    ...((array) ($structuredProduct['attributes'] ?? [])),
                    ...((array) ($structuredProduct['additionalProperty'] ?? [])),
                    ...$this->ingestion->storefrontAttributeFactsFromHtml($detail->body()),
                ])->values()->all();
                $description = $this->ingestion->productDescriptionFromHtml($detail->body());
                if ($description !== '') {
                    $products[$index]['description'] = $description;
                }
                $originalPrice = $this->ingestion->storefrontOriginalPriceFromHtml($detail->body());
                if ($originalPrice !== null && $originalPrice > (float) ($products[$index]['price'] ?? 0)) {
                    $products[$index]['original_price'] = $originalPrice;
                }
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        return $products;
    }
}
