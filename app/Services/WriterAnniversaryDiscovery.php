<?php

namespace App\Services;

use App\Models\Agent;
use App\Models\Product;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class WriterAnniversaryDiscovery
{
    private const TRUSTED_QUOTE_HOSTS = [
        'wikisource.org',
        'gutenberg.org',
        'archive.org',
        'poetryfoundation.org',
        'nobelprize.org',
        'loc.gov',
        'bl.uk',
        'nplg.gov.ge',
        'nationalarchives.gov.uk',
        'theparisreview.org',
        'bbc.com',
        'bbc.co.uk',
    ];

    public function __construct(private readonly KnowledgeIngestionService $ingestion) {}

    /**
     * @return array{
     *   wikidata_id:string,writer_name:string,birth_year:int,death_year:?int,
     *   event_type:'birth'|'death',event_year:int,years_ago:int,product_id:int,
     *   product_title:string,product_url:string,
     *   quote:string,quote_language:?string,quote_source_url:string,quote_source_title:string,
     *   biography_source_url:string,image_url:?string,image_source_url:?string,
     *   image_license:?string,image_creator:?string,source_payload:array<string,mixed>
     * }
     */
    public function discover(Agent $agent, CarbonInterface $date): array
    {
        $catalog = $this->catalogAuthors($agent);
        if ($catalog === []) {
            return [];
        }

        $candidates = $this->writerCandidates($date, collect($catalog)->pluck('author')->all());
        $candidates = collect($candidates)->map(function (array $candidate) use ($catalog): ?array {
            $matchedAuthor = collect($candidate['catalog_match_names'])
                ->map(fn (string $name): string => $this->normalizedAuthor($name))
                ->first(fn (string $name): bool => isset($catalog[$name]));
            if (! $matchedAuthor) {
                return null;
            }

            /** @var Product $product */
            $product = $catalog[$matchedAuthor]['product'];

            return [
                ...$candidate,
                'writer_name' => $catalog[$matchedAuthor]['author'],
                'product_id' => $product->id,
                'product_title' => $product->name,
                'product_url' => $catalog[$matchedAuthor]['product_url'],
            ];
        })->filter()->values()->all();
        $candidates = collect($candidates)
            ->sortByDesc(fn (array $candidate): int => ($candidate['is_georgian'] ? 100 : 0) + ($candidate['image_file'] ? 10 : 0))
            ->values()
            ->all();

        if ($candidates === []) {
            return [];
        }

        $failures = [];
        foreach (array_slice($candidates, 0, 8) as $candidate) {
            try {
                $quote = $this->verifiedQuote($candidate);
                $image = $this->commonsImage($candidate['image_file']);

                return [
                    ...$candidate,
                    ...$quote,
                    ...$image,
                    'source_payload' => [
                        'wikidata' => $candidate,
                        'quote_verification' => $quote['verification'],
                        'image_metadata' => $image['metadata'],
                    ],
                ];
            } catch (\Throwable $exception) {
                $failures[] = $candidate['writer_name'].': '.$exception->getMessage();
            }
        }

        throw new \RuntimeException(
            'No candidate had a quote that could be verified word-for-word in a trusted source. '.implode(' | ', $failures)
        );
    }

    /** @return list<array<string,mixed>> */
    private function writerCandidates(CarbonInterface $date, array $catalogAuthors): array
    {
        $month = (int) $date->format('n');
        $day = (int) $date->format('j');
        $bindings = collect($catalogAuthors)->chunk(75)->flatMap(function ($authors) use ($month, $day) {
            $values = $authors->map(
                fn (string $author): string => json_encode($author, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            )->implode(' ');
            $query = <<<SPARQL
SELECT DISTINCT ?person ?personLabel ?matchedName ?birth ?death ?article ?image ?sitelinks
       (EXISTS { ?person wdt:P27 wd:Q230 } AS ?isGeorgian)
WHERE {
  VALUES ?catalogAuthorName { {$values} }
  ?person wdt:P31 wd:Q5;
          wdt:P569 ?birth;
          wdt:P106/wdt:P279* wd:Q49757.
  ?person (rdfs:label|skos:altLabel) ?matchedName.
  FILTER(LANG(?matchedName) IN ("ka", "en"))
  FILTER(LCASE(STR(?matchedName)) = LCASE(STR(?catalogAuthorName)))
  OPTIONAL { ?person wdt:P570 ?death. }
  FILTER(
    (MONTH(?birth) = {$month} && DAY(?birth) = {$day})
    || (BOUND(?death) && MONTH(?death) = {$month} && DAY(?death) = {$day})
  )
  OPTIONAL { ?person wdt:P18 ?image. }
  OPTIONAL {
    ?kaArticle schema:about ?person;
               schema:isPartOf <https://ka.wikipedia.org/>.
  }
  OPTIONAL {
    ?enArticle schema:about ?person;
               schema:isPartOf <https://en.wikipedia.org/>.
  }
  BIND(COALESCE(?kaArticle, ?enArticle) AS ?article)
  ?person wikibase:sitelinks ?sitelinks.
  FILTER(?sitelinks >= 5)
  SERVICE wikibase:label { bd:serviceParam wikibase:language "ka,en". }
}
ORDER BY DESC(?isGeorgian) DESC(?sitelinks)
LIMIT 80
SPARQL;

            return $this->wikimediaRequest('https://query.wikidata.org')
                ->accept('application/sparql-results+json')
                ->get('/sparql', ['query' => $query, 'format' => 'json'])
                ->throw()
                ->json('results.bindings', []);
        })->values();

        $catalogAuthors = collect($catalogAuthors)
            ->mapWithKeys(fn (string $author): array => [$this->normalizedAuthor($author) => true])
            ->all();

        return $bindings->groupBy(fn (array $binding): string => (string) data_get($binding, 'person.value'))
            ->map(function ($bindings) use ($date, $month, $day): ?array {
                $binding = $bindings->first();
                $entity = (string) data_get($binding, 'person.value');
                if (! preg_match('~/entity/(Q\d+)$~', $entity, $match)) {
                    return null;
                }
                $birth = (string) data_get($binding, 'birth.value');
                $death = (string) data_get($binding, 'death.value');
                $name = trim((string) data_get($binding, 'personLabel.value'));
                if ($name === '' || ! preg_match('/^-?\d{1,6}/', $birth, $birthMatch)) {
                    return null;
                }
                $birthYear = (int) $birthMatch[0];
                $deathYear = preg_match('/^-?\d{1,6}/', $death, $deathMatch) ? (int) $deathMatch[0] : null;
                $birthMatches = $this->dateMatches($birth, $month, $day);
                $deathMatches = $this->dateMatches($death, $month, $day);
                if (! $birthMatches && ! $deathMatches) {
                    return null;
                }
                $eventType = $birthMatches ? 'birth' : 'death';
                $eventYear = $eventType === 'birth' ? $birthYear : $deathYear;
                if ($eventYear === null || $eventYear > (int) $date->format('Y')) {
                    return null;
                }

                $matchNames = $bindings->flatMap(fn (array $row): array => [
                    (string) data_get($row, 'personLabel.value'),
                    (string) data_get($row, 'matchedName.value'),
                ])->filter()->unique()->values()->all();

                return [
                    'wikidata_id' => $match[1],
                    'writer_name' => $name,
                    'birth_year' => $birthYear,
                    'death_year' => $deathYear,
                    'event_type' => $eventType,
                    'event_year' => $eventYear,
                    'years_ago' => (int) $date->format('Y') - $eventYear,
                    'biography_source_url' => (string) (data_get($binding, 'article.value') ?: 'https://www.wikidata.org/wiki/'.$match[1]),
                    'image_file' => filled(data_get($binding, 'image.value')) ? (string) data_get($binding, 'image.value') : null,
                    'is_georgian' => filter_var(data_get($binding, 'isGeorgian.value'), FILTER_VALIDATE_BOOL),
                    'sitelinks' => (int) data_get($binding, 'sitelinks.value', 0),
                    'catalog_match_names' => $matchNames,
                ];
            })->filter(function (?array $candidate) use ($catalogAuthors): bool {
                if (! $candidate) {
                    return false;
                }

                return collect($candidate['catalog_match_names'])->contains(
                    fn (string $name): bool => isset($catalogAuthors[$this->normalizedAuthor($name)])
                );
            })->unique('wikidata_id')->values()->all();
    }

    private function dateMatches(string $value, int $month, int $day): bool
    {
        return preg_match('/^-?\d{1,6}-(\d{2})-(\d{2})/', $value, $match) === 1
            && (int) $match[1] === $month
            && (int) $match[2] === $day;
    }

    /** @return array<string,array{author:string,product:Product,product_url:string}> */
    private function catalogAuthors(Agent $agent): array
    {
        $catalog = [];
        $agent->customerProducts()->where('is_active', true)->where('stock', '>', 0)
            ->orderByDesc('stock')->orderBy('id')->get()
            ->each(function (Product $product) use (&$catalog): void {
                $author = trim((string) data_get($product->metadata, 'author'));
                $url = trim((string) data_get($product->metadata, 'product_url'));
                $key = $this->normalizedAuthor($author);
                if ($key === '' || ! filter_var($url, FILTER_VALIDATE_URL)
                    || ! in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
                    return;
                }

                $catalog[$key] ??= ['author' => $author, 'product' => $product, 'product_url' => $url];
            });

        return $catalog;
    }

    private function normalizedAuthor(string $author): string
    {
        if (class_exists(\Normalizer::class)) {
            $author = \Normalizer::normalize($author, \Normalizer::FORM_KC) ?: $author;
        }

        return mb_strtolower(trim(preg_replace('/[^\pL\pN]+/u', ' ', $author) ?? ''));
    }

    /** @return array<string,mixed> */
    private function verifiedQuote(array $writer): array
    {
        $model = (string) config('services.openai.model', 'gpt-5.6-sol');
        $response = $this->openAiRequest()->post('/responses', [
            'model' => $model,
            'tools' => [[
                'type' => 'web_search',
                'search_context_size' => 'medium',
            ]],
            'tool_choice' => 'required',
            'max_tool_calls' => 4,
            'include' => ['web_search_call.action.sources'],
            'input' => $this->quotePrompt($writer),
            'max_output_tokens' => 700,
            'store' => false,
        ])->throw()->json();

        $text = $this->responseText($response);
        $decoded = json_decode($this->jsonObject($text), true);
        if (! is_array($decoded)) {
            throw new \RuntimeException('Web research did not return a structured quote candidate.');
        }

        $quote = trim((string) ($decoded['quote'] ?? ''), " \t\n\r\0\x0B\"“”„");
        $sourceUrl = $this->canonicalUrl((string) ($decoded['source_url'] ?? ''));
        $sourceTitle = trim((string) ($decoded['source_title'] ?? ''));
        if ($quote === '' || $sourceUrl === '' || $sourceTitle === '') {
            throw new \RuntimeException('The quote candidate omitted its exact text or source.');
        }
        $wordCount = count(preg_split('/\s+/u', $quote, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        if ($wordCount > 25 || mb_strlen($quote) > 280) {
            throw new \RuntimeException('The quote candidate exceeded the safe short-quotation limit.');
        }
        if (! $this->trustedQuoteSource($sourceUrl)) {
            throw new \RuntimeException('The quote source is not an approved primary or institutional source.');
        }

        $citedUrls = $this->responseSourceUrls($response);
        if (! collect($citedUrls)->contains(fn (string $url): bool => $this->sameDocument($sourceUrl, $url))) {
            throw new \RuntimeException('The model did not cite the proposed quote source in its web-search evidence.');
        }

        $source = $this->ingestion->fetchPublicUrl($sourceUrl, ['Accept' => 'text/html, text/plain'], 20, 3);
        if (! $source->successful()) {
            throw new \RuntimeException('The cited quote source could not be opened.');
        }
        $sourceText = html_entity_decode(strip_tags((string) $source->body()), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (! str_contains($this->normalized($sourceText), $this->normalized($quote))) {
            throw new \RuntimeException('The exact quote text was not present in the cited source.');
        }

        return [
            'quote' => $quote,
            'quote_language' => filled($decoded['language'] ?? null) ? Str::limit((string) $decoded['language'], 16, '') : null,
            'quote_source_url' => $sourceUrl,
            'quote_source_title' => $sourceTitle,
            'verification' => [
                'model' => $model,
                'cited_urls' => $citedUrls,
                'exact_text_match' => true,
                'verified_at' => now()->toIso8601String(),
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function commonsImage(?string $imageFile): array
    {
        $empty = [
            'image_url' => null,
            'image_source_url' => null,
            'image_license' => null,
            'image_creator' => null,
            'metadata' => ['fallback' => 'generic_literary_card'],
        ];
        if (blank($imageFile)) {
            return $empty;
        }

        $path = rawurldecode((string) parse_url($imageFile, PHP_URL_PATH));
        $filename = basename($path);
        if ($filename === '') {
            return $empty;
        }

        try {
            $payload = $this->wikimediaRequest('https://commons.wikimedia.org')
                ->get('/w/api.php', [
                    'action' => 'query',
                    'format' => 'json',
                    'prop' => 'imageinfo',
                    'iiprop' => 'url|extmetadata',
                    'iiurlwidth' => 1400,
                    'iiextmetadatafilter' => 'Artist|LicenseShortName|UsageTerms|Credit',
                    'titles' => 'File:'.$filename,
                ])->throw()->json();
        } catch (ConnectionException|RequestException) {
            return $empty;
        }
        $page = collect((array) data_get($payload, 'query.pages', []))->first();
        $info = data_get($page, 'imageinfo.0', []);
        $license = trim(strip_tags((string) (data_get($info, 'extmetadata.LicenseShortName.value') ?: data_get($info, 'extmetadata.UsageTerms.value'))));
        if (! preg_match('/(?:public\s+domain|cc0|cc\s*by|creative\s+commons\s+attribution)/i', $license)) {
            return $empty;
        }

        $url = (string) (data_get($info, 'thumburl') ?: data_get($info, 'url'));
        if (! str_starts_with($url, 'https://')) {
            return $empty;
        }

        return [
            'image_url' => $url,
            'image_source_url' => 'https://commons.wikimedia.org/wiki/File:'.rawurlencode($filename),
            'image_license' => $license,
            'image_creator' => trim(strip_tags((string) data_get($info, 'extmetadata.Artist.value'))) ?: null,
            'metadata' => $payload,
        ];
    }

    private function quotePrompt(array $writer): string
    {
        $years = $writer['birth_year'].'–'.($writer['death_year'] ?? '');

        return <<<PROMPT
Find one short, authentic quotation written or spoken by {$writer['writer_name']} ({$years}).
Return JSON only with exactly these keys: quote, language, source_url, source_title.

Strict requirements:
- The quote must be no more than 25 words and must appear word-for-word on source_url.
- Use a primary text, institutional archive, national library, university archive, reputable published interview, Nobel Prize, Project Gutenberg, Wikisource, or Poetry Foundation page that directly prints the author's words.
- Do not use Wikiquote, Goodreads, BrainyQuote, social media, quote aggregators, snippets, or a page that merely repeats an attribution without identifying the original work/interview.
- Preserve the source language exactly. Do not translate, modernize, join fragments, or add ellipses.
- If no qualifying quote is found, return {"quote":"","language":"","source_url":"","source_title":""}.
PROMPT;
    }

    private function responseText(array $response): string
    {
        foreach ((array) ($response['output'] ?? []) as $item) {
            if (($item['type'] ?? null) !== 'message') {
                continue;
            }
            foreach ((array) ($item['content'] ?? []) as $content) {
                if (($content['type'] ?? null) === 'output_text' && filled($content['text'] ?? null)) {
                    return (string) $content['text'];
                }
            }
        }

        return '';
    }

    /** @return list<string> */
    private function responseSourceUrls(array $response): array
    {
        $urls = [];
        foreach ((array) ($response['output'] ?? []) as $item) {
            foreach ((array) data_get($item, 'action.sources', []) as $source) {
                if (filled($source['url'] ?? null)) {
                    $urls[] = $this->canonicalUrl((string) $source['url']);
                }
            }
            foreach ((array) ($item['content'] ?? []) as $content) {
                foreach ((array) ($content['annotations'] ?? []) as $annotation) {
                    if (($annotation['type'] ?? null) === 'url_citation' && filled($annotation['url'] ?? null)) {
                        $urls[] = $this->canonicalUrl((string) $annotation['url']);
                    }
                }
            }
        }

        return array_values(array_unique(array_filter($urls)));
    }

    private function jsonObject(string $text): string
    {
        $text = trim(preg_replace('/^```(?:json)?|```$/m', '', trim($text)) ?? '');
        $start = strpos($text, '{');
        $end = strrpos($text, '}');

        return $start !== false && $end !== false && $end >= $start ? substr($text, $start, $end - $start + 1) : '';
    }

    private function trustedQuoteSource(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return false;
        }

        return collect(self::TRUSTED_QUOTE_HOSTS)->contains(
            fn (string $trusted): bool => $host === $trusted || str_ends_with($host, '.'.$trusted)
        ) || str_ends_with($host, '.gov') || str_contains($host, '.gov.')
            || str_ends_with($host, '.edu') || str_contains($host, '.edu.');
    }

    private function canonicalUrl(string $url): string
    {
        if (! filter_var($url, FILTER_VALIDATE_URL) || strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
            return '';
        }
        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }
        parse_str((string) ($parts['query'] ?? ''), $query);
        foreach (array_keys($query) as $key) {
            if (str_starts_with(strtolower((string) $key), 'utm_')) {
                unset($query[$key]);
            }
        }

        return 'https://'.strtolower((string) $parts['host']).($parts['path'] ?? '/').($query ? '?'.http_build_query($query) : '');
    }

    private function sameDocument(string $left, string $right): bool
    {
        $left = rtrim($this->canonicalUrl($left), '/');
        $right = rtrim($this->canonicalUrl($right), '/');

        return $left !== '' && ($left === $right || parse_url($left, PHP_URL_HOST) === parse_url($right, PHP_URL_HOST)
            && parse_url($left, PHP_URL_PATH) === parse_url($right, PHP_URL_PATH));
    }

    private function normalized(string $value): string
    {
        if (class_exists(\Normalizer::class)) {
            $value = \Normalizer::normalize($value, \Normalizer::FORM_KC) ?: $value;
        }

        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', str_replace(['“', '”', '„', '’'], ['"', '"', '"', "'"], $value)) ?? ''));
    }

    private function wikimediaRequest(string $baseUrl): PendingRequest
    {
        return Http::baseUrl($baseUrl)->withHeaders([
            'User-Agent' => 'LegatusWriterAnniversary/1.0 (https://legatus.pro; info@legatus.pro)',
        ])->connectTimeout(5)->timeout(30)->retry(3, fn (int $attempt): int => $attempt * 500, $this->retryTransientFailure(...));
    }

    private function openAiRequest(): PendingRequest
    {
        $key = (string) config('services.openai.key');
        throw_if($key === '', new \RuntimeException('OpenAI is not configured for writer anniversary research.'));

        return Http::baseUrl('https://api.openai.com/v1')->withToken($key)->acceptJson()
            ->connectTimeout((int) config('services.openai.connect_timeout', 5))->timeout(90)
            ->retry(2, 500, $this->retryTransientFailure(...));
    }

    private function retryTransientFailure(\Throwable $exception): bool
    {
        if ($exception instanceof ConnectionException) {
            return true;
        }
        if (! $exception instanceof RequestException) {
            return false;
        }

        $status = $exception->response->status();

        return $status === 429 || $status >= 500;
    }
}
