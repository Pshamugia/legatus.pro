<?php

namespace App\Http\Controllers;

use App\Models\SocialMediaPost;
use App\Models\SocialMediaSchedule;
use App\Services\MetaGraphClient;
use App\Services\ProductPagePrimaryImageResolver;
use App\Services\SocialMediaImageDesigner;
use App\Services\SocialMediaPublicationHistory;
use App\Services\SocialMediaScheduler;
use App\Services\SocialMediaTemplateService;
use App\Services\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SocialMediaController extends Controller
{
    public function index(TenantContext $tenant, SocialMediaTemplateService $templateService, SocialMediaImageDesigner $imageDesigner, ProductPagePrimaryImageResolver $primaryImages)
    {
        $agent = $tenant->agent();
        $connections = $agent->channelConnections()
            ->whereIn('provider', SocialMediaTemplateService::PROVIDERS)
            ->get()
            ->keyBy('provider');
        $products = $agent->customerProducts()->where('is_active', true)->get();
        $categories = $products
            ->flatMap(fn ($product) => [
                $product->category,
                ...((array) data_get($product->metadata, 'genres', [])),
                ...((array) data_get($product->metadata, 'taxonomy', [])),
            ])->filter(fn ($value): bool => is_scalar($value))->map(fn ($value) => trim((string) $value))->filter()->unique(fn ($value) => Str::lower($value))->sort()->values();
        $languages = $agent->knowledgeSources()->where('source_scope', 'language')->where('status', 'ready')
            ->pluck('taxonomy_label')->filter()->unique(fn ($value) => Str::lower(trim((string) $value)))->sort()->values();
        $primaryLanguage = $agent->knowledgeSources()->where('source_scope', 'language')->where('status', 'ready')
            ->oldest('id')->value('taxonomy_label');
        $schedules = $agent->socialMediaSchedules()
            ->withCount([
                'posts',
                'posts as published_posts_count' => fn ($query) => $query->where('status', 'published'),
                'posts as failed_posts_count' => fn ($query) => $query->where('status', 'failed'),
                'posts as story_posts_count' => fn ($query) => $query
                    ->whereIn('provider', ['facebook', 'instagram'])
                    ->where(fn ($storyQuery) => $storyQuery->where('status', '!=', 'published')->orWhereNotNull('story_status')),
                'posts as published_stories_count' => fn ($query) => $query->where('story_status', 'published'),
                'posts as failed_stories_count' => fn ($query) => $query->whereIn('story_status', ['failed', 'delivery_unknown']),
            ])->latest()->get();
        $upcoming = $agent->socialMediaPosts()->with('schedule:id,timezone')->whereIn('status', ['scheduled', 'preparing', 'queued'])
            ->orderBy('scheduled_for')->limit(12)->get();
        $publishedFacebookPosts = $agent->socialMediaPosts()
            ->with('schedule:id,timezone')
            ->where('provider', 'facebook')
            ->where('status', 'published')
            ->whereNotNull('provider_post_id')
            ->latest('published_at')
            ->limit(20)
            ->get();
        $canManage = in_array($tenant->role(), ['owner', 'admin'], true);
        $writerAnniversaryAvailable = $agent->writerAnniversaryAvailable();
        $writerAnniversarySchedule = $writerAnniversaryAvailable ? $agent->writerAnniversarySchedule()->first() : null;
        $writerAnniversaryRecentPosts = $writerAnniversaryAvailable
            ? $agent->writerAnniversaryPosts()->latest('anniversary_date')->latest('id')->limit(8)->get()
            : collect();
        $templates = $templateService->configurations($agent);
        $configuredPreviewUrl = trim((string) data_get($agent->settings, 'social_preview_product_url'));
        $configuredPreviewProduct = $configuredPreviewUrl !== ''
            ? $products->first(fn ($product): bool => $product->matchesPublicProductUrl($configuredPreviewUrl))
            : null;
        $sampleCandidates = $products->sortByDesc(function ($product) use ($primaryLanguage): int {
            $localizedMap = (array) data_get($product->metadata, 'localized', []);
            $localized = filled($primaryLanguage) ? (array) ($localizedMap[$primaryLanguage] ?? []) : [];

            return (filled(data_get($localized, 'name')) && filled(data_get($localized, 'product_url')) ? 2 : 0)
                + ($product->socialDescription($primaryLanguage) !== null ? 1 : 0);
        });
        $sample = $configuredPreviewProduct ?: $sampleCandidates->first(function ($product): bool {
            $url = data_get($product->metadata, 'product_url');

            return $product->stock > 0 && $this->publicHttpUrl($url)
                && ($product->catalogDesignImageUrl() !== null || $product->publicImageUrl() !== null);
        }) ?? $sampleCandidates->first(fn ($product): bool => $product->stock > 0 && $this->publicHttpUrl(data_get($product->metadata, 'product_url')));
        $primaryImage = $sample ? $primaryImages->resolve($sample, $primaryLanguage) : null;
        $localizedMap = $sample ? (array) data_get($sample->metadata, 'localized', []) : [];
        $localizedPreview = $sample && filled($primaryLanguage)
            ? (array) ($localizedMap[$primaryLanguage] ?? [])
            : [];
        $catalogImage = $sample ? ($sample->catalogDesignImageUrl() ?: $sample->publicImageUrl() ?: data_get($localizedPreview, 'image')) : null;
        $previewProduct = $sample ? [
            'title' => (string) data_get($localizedPreview, 'name', $sample->name),
            'description' => Str::limit(trim(preg_replace('/\s+/u', ' ', strip_tags((string) (data_get($localizedPreview, 'description') ?: $sample->socialDescription()))) ?? ''), 400, '…'),
            'price' => number_format((float) $sample->price, 2, '.', ' ').' '.strtoupper((string) data_get($sample->metadata, 'currency', data_get($agent->organization?->settings, 'currency', 'GEL'))),
            'category' => (string) data_get($localizedPreview, 'category', $sample->category),
            'url' => (string) data_get($localizedPreview, 'product_url', data_get($sample->metadata, 'product_url')),
            // Preserve the catalog's curated/branded image. The localized
            // crawl image is only a fallback when the catalog has none.
            'image' => $catalogImage,
            'raw_image' => $primaryImage ?: data_get($localizedPreview, 'image', $sample->publicImageUrl()),
            'business_name' => (string) ($agent->business_name ?: $agent->name),
        ] : [
            'title' => 'Product title',
            'description' => 'Verified public product description.',
            'price' => '0.00 '.strtoupper((string) data_get($agent->organization?->settings, 'currency', 'GEL')),
            'category' => 'Category',
            'url' => 'https://business.example/product',
            'image' => null,
            'raw_image' => null,
            'business_name' => (string) ($agent->business_name ?: $agent->name),
        ];

        $previewSource = $previewProduct['image'];
        $plainSource = $previewProduct['raw_image'] ?: $previewSource;
        $previewProduct['style_images'] = collect(SocialMediaTemplateService::IMAGE_STYLES)
            ->mapWithKeys(function (string $style) use ($primaryImage, $previewSource, $plainSource, $imageDesigner): array {
                return [$style => match ($style) {
                    'three_d' => $plainSource ? $imageDesigner->render($plainSource, 'three_d') : null,
                    'original' => $previewSource ? $imageDesigner->render($previewSource, 'original') : null,
                    'storefront' => $primaryImage,
                    'raw' => $plainSource,
                    default => $plainSource ? $imageDesigner->render($plainSource, $style) : null,
                }];
            })->all();

        // A previously pinned product may disappear from the active catalog
        // after a later synchronization. Keep the form aligned with the
        // product that is actually rendered so saving unrelated template
        // changes is not blocked by an invisible stale selection.
        $previewProductUrl = $configuredPreviewProduct
            ? $configuredPreviewUrl
            : ($sample ? $previewProduct['url'] : '');

        return view('social-media', compact('agent', 'connections', 'categories', 'languages', 'schedules', 'upcoming', 'publishedFacebookPosts', 'canManage', 'templates', 'previewProduct', 'previewProductUrl', 'writerAnniversaryAvailable', 'writerAnniversarySchedule', 'writerAnniversaryRecentPosts'));
    }

    public function store(Request $request, TenantContext $tenant, SocialMediaScheduler $scheduler)
    {
        $tenant->authorize(['owner', 'admin']);
        $request->merge(['timing_mode' => $request->input('timing_mode', 'auto')]);
        $request->merge(['copy_mode' => $request->input('copy_mode', 'original')]);
        $request->merge(['ai_photo_editor' => $request->boolean('ai_photo_editor')]);
        $data = $request->validate([
            'starts_on' => ['required', 'date', 'after_or_equal:today'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on', 'before_or_equal:'.now()->addYear()->toDateString()],
            'posts_per_day' => ['required', 'integer', 'min:1', 'max:24'],
            'categories' => ['nullable', 'array'],
            'categories.*' => ['string', 'max:255'],
            'languages' => ['nullable', 'array'],
            'languages.*' => ['string', 'max:150'],
            'providers' => ['required', 'array', 'min:1'],
            'providers.*' => [Rule::in(SocialMediaTemplateService::PROVIDERS)],
            'timezone' => ['required', 'timezone'],
            'timing_mode' => ['required', Rule::in(['auto', 'custom'])],
            'posting_times' => ['nullable', 'array'],
            'posting_times.*' => ['required', 'date_format:H:i'],
            'copy_mode' => ['required', Rule::in(['original', 'ai'])],
            'ai_tone' => ['nullable', Rule::requiredIf($request->input('copy_mode') === 'ai'), Rule::in(['simple', 'creative', 'academic'])],
            'ai_photo_editor' => ['required', 'boolean'],
        ]);

        $configuredLanguages = $tenant->agent()->knowledgeSources()->where('source_scope', 'language')
            ->where('status', 'ready')->pluck('taxonomy_label')->filter();
        if (collect($data['languages'] ?? [])->diff($configuredLanguages)->isNotEmpty()) {
            throw ValidationException::withMessages(['languages' => 'Choose only synchronized website languages.']);
        }

        if ($data['timing_mode'] === 'custom') {
            $times = collect($data['posting_times'] ?? [])->map(fn ($time): string => (string) $time);
            if ($times->count() !== (int) $data['posts_per_day']) {
                throw ValidationException::withMessages(['posting_times' => 'Choose one posting time for every daily post.']);
            }
            if ($times->unique()->count() !== $times->count()) {
                throw ValidationException::withMessages(['posting_times' => 'Each daily posting time must be unique.']);
            }
            if ($data['starts_on'] === now($data['timezone'])->toDateString()) {
                $minimum = now($data['timezone'])->addMinutes(2)->format('H:i');
                if ($times->contains(fn (string $time): bool => $time < $minimum)) {
                    throw ValidationException::withMessages(['posting_times' => 'For a schedule starting today, every posting time must still be in the future.']);
                }
            }
            $data['posting_times'] = $times->sort()->values()->all();
        } else {
            $data['posting_times'] = null;
        }

        $agent = $tenant->agent();
        $active = $agent->channelConnections()->whereIn('provider', $data['providers'])->where('status', 'active')->pluck('provider');
        $missing = collect($data['providers'])->diff($active);
        if ($missing->isNotEmpty()) {
            throw ValidationException::withMessages(['providers' => 'Connect every selected social account before creating a schedule.']);
        }

        $scheduler->create($agent, $data);

        return redirect()->route('social-media.index')->with('social_success', 'Schedule created successfully. If no eligible product is available at posting time, the slot will wait and retry automatically.');
    }

    public function update(Request $request, SocialMediaSchedule $schedule, TenantContext $tenant, SocialMediaScheduler $scheduler)
    {
        $tenant->authorize(['owner', 'admin']);
        abort_unless($schedule->agent_id === $tenant->agent()->id, 404);
        $request->merge(['timing_mode' => $request->input('timing_mode', 'auto')]);
        $request->merge(['providers' => $request->input('providers', $schedule->providers)]);
        $data = $request->validate([
            'starts_on' => ['required', 'date', 'after_or_equal:today'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on', 'before_or_equal:'.now()->addYear()->toDateString()],
            'providers' => ['required', 'array', 'min:1'],
            'providers.*' => [Rule::in(SocialMediaTemplateService::PROVIDERS)],
            'categories' => ['nullable', 'array'],
            'categories.*' => ['string', 'max:255'],
            'category_selection_present' => ['nullable', 'boolean'],
            'languages' => ['nullable', 'array'],
            'languages.*' => ['string', 'max:150'],
            'language_selection_present' => ['nullable', 'boolean'],
            'timing_mode' => ['required', Rule::in(['auto', 'custom'])],
            'posting_times' => ['nullable', 'array'],
            'posting_times.*' => ['required', 'date_format:H:i'],
        ]);
        $data['providers'] = collect($data['providers'])->unique()->values()->all();
        if ($request->boolean('category_selection_present') || $request->has('categories')) {
            $data['categories'] = collect($data['categories'] ?? [])->map(fn ($value): string => trim((string) $value))->filter()->unique()->values()->all();
        } else {
            unset($data['categories']);
        }
        if ($request->boolean('language_selection_present') || $request->has('languages')) {
            $data['languages'] = collect($data['languages'] ?? [])->map(fn ($value): string => trim((string) $value))->filter()->unique()->values()->all();
        } else {
            unset($data['languages']);
        }
        $data['posts_per_day'] = $schedule->posts_per_day;
        $data['timezone'] = $schedule->timezone;

        $agent = $tenant->agent();
        $availableCategories = $agent->customerProducts()->where('is_active', true)->get()
            ->flatMap(fn ($product) => [
                $product->category,
                ...((array) data_get($product->metadata, 'genres', [])),
                ...((array) data_get($product->metadata, 'taxonomy', [])),
            ])->filter(fn ($value): bool => is_scalar($value) && trim((string) $value) !== '')
            ->map(fn ($value): string => trim((string) $value));
        if (collect($data['categories'] ?? [])->diff($availableCategories)->isNotEmpty()) {
            throw ValidationException::withMessages(['categories' => 'Choose only synchronized product categories.']);
        }
        $configuredLanguages = $agent->knowledgeSources()->where('source_scope', 'language')
            ->where('status', 'ready')->pluck('taxonomy_label')->filter();
        if (collect($data['languages'] ?? [])->diff($configuredLanguages)->isNotEmpty()) {
            throw ValidationException::withMessages(['languages' => 'Choose only synchronized website languages.']);
        }

        if ($data['timing_mode'] === 'custom') {
            $times = collect($data['posting_times'] ?? [])->map(fn ($time): string => (string) $time);
            if ($times->count() !== (int) $schedule->posts_per_day) {
                throw ValidationException::withMessages(['posting_times' => 'Choose one posting time for every daily post.']);
            }
            if ($times->unique()->count() !== $times->count()) {
                throw ValidationException::withMessages(['posting_times' => 'Each daily posting time must be unique.']);
            }
            if ($data['starts_on'] === now($schedule->timezone)->toDateString()) {
                $minimum = now($schedule->timezone)->addMinutes(2)->format('H:i');
                if ($times->contains(fn (string $time): bool => $time < $minimum)) {
                    throw ValidationException::withMessages(['posting_times' => 'For a schedule starting today, every posting time must still be in the future.']);
                }
            }
            $data['posting_times'] = $times->sort()->values()->all();
        } else {
            $data['posting_times'] = null;
        }

        $active = $agent->channelConnections()
            ->whereIn('provider', $data['providers'])
            ->where('status', 'active')
            ->pluck('provider');
        if (collect($data['providers'])->diff($active)->isNotEmpty()) {
            throw ValidationException::withMessages(['providers' => 'Connect every selected social account before updating the schedule.']);
        }

        $scheduler->updateTiming($schedule, $data);

        return back()->with('social_success', 'Schedule channels, dates and posting times updated. Unpublished posts were rescheduled.');
    }

    public function pause(SocialMediaSchedule $schedule, TenantContext $tenant)
    {
        $tenant->authorize(['owner', 'admin']);
        abort_unless($schedule->agent_id === $tenant->agent()->id, 404);
        $active = $schedule->status !== 'active';
        if ($active) {
            $schedule->posts()->where('status', 'scheduled')->where('scheduled_for', '<', now())->update(['status' => 'skipped']);
        }
        $schedule->update(['status' => $active ? 'active' : 'paused', 'paused_at' => $active ? null : now()]);

        return back()->with('social_success', $active ? 'Schedule resumed.' : 'Schedule paused.');
    }

    public function destroy(
        SocialMediaSchedule $schedule,
        TenantContext $tenant,
        SocialMediaPublicationHistory $publicationHistory,
    ) {
        $tenant->authorize(['owner', 'admin']);
        abort_unless($schedule->agent_id === $tenant->agent()->id, 404);
        $publicationHistory->backfill($schedule->agent()->firstOrFail());
        DB::transaction(function () use ($schedule): void {
            // Delete explicitly as well as relying on the foreign-key cascade.
            // Some shared-hosting databases may have legacy tables whose
            // constraint was not created with cascading enabled.
            $schedule->posts()->delete();
            $schedule->delete();
        });

        return back()->with('social_success', 'Schedule removed. Published-product history was retained to prevent duplicate posts.');
    }

    public function updateFacebookPost(Request $request, SocialMediaPost $post, TenantContext $tenant, MetaGraphClient $meta)
    {
        $tenant->authorize(['owner', 'admin']);
        $agent = $tenant->agent();
        $this->authorizeFacebookPostManagement($post, $agent->id);
        $data = $request->validate([
            'caption' => ['required', 'string', 'max:5900'],
        ]);
        $connection = $agent->channelConnections()
            ->where('provider', 'facebook')
            ->where('status', 'active')
            ->first();

        if (! $connection || ! $connection->isActive()) {
            throw ValidationException::withMessages(['facebook_post' => 'Reconnect the Facebook Page before editing this post.']);
        }

        try {
            $meta->updateFacebookPost(
                $connection,
                (string) $post->provider_post_id,
                $data['caption'],
                filled($post->image_url) && ! str_contains((string) $post->provider_post_id, '_'),
            );
        } catch (\Throwable $exception) {
            report($exception);

            return back()->withErrors(['facebook_post' => 'Facebook could not update this post. It was left unchanged in Legatus.']);
        }

        $post->update([
            'caption' => $data['caption'],
            'provider_updated_at' => now(),
        ]);

        return back()->with('social_success', 'Facebook Page post updated successfully.');
    }

    public function deleteFacebookPost(Request $request, SocialMediaPost $post, TenantContext $tenant, MetaGraphClient $meta)
    {
        $tenant->authorize(['owner', 'admin']);
        $agent = $tenant->agent();
        $this->authorizeFacebookPostManagement($post, $agent->id);
        $request->validate(['confirm_delete' => ['accepted']]);
        $connection = $agent->channelConnections()
            ->where('provider', 'facebook')
            ->where('status', 'active')
            ->first();

        if (! $connection || ! $connection->isActive()) {
            throw ValidationException::withMessages(['facebook_post' => 'Reconnect the Facebook Page before deleting this post.']);
        }

        try {
            $meta->deleteFacebookPost($connection, (string) $post->provider_post_id);
        } catch (\Throwable $exception) {
            report($exception);

            return back()->withErrors(['facebook_post' => 'Facebook could not delete this post. No local record was changed.']);
        }

        // Preserve the local publication record for audit/history and for the
        // existing duplicate-product safeguards. Only the remote post is gone.
        $post->update(['provider_deleted_at' => now()]);

        return back()->with('social_success', 'Facebook Page post deleted. Its Legatus history was retained.');
    }

    private function authorizeFacebookPostManagement(SocialMediaPost $post, int $agentId): void
    {
        abort_unless(
            $post->agent_id === $agentId
                && $post->provider === 'facebook'
                && $post->status === 'published'
                && filled($post->provider_post_id)
                && $post->provider_deleted_at === null,
            404,
        );
    }

    private function publicHttpUrl(mixed $url): bool
    {
        return is_string($url)
            && filter_var($url, FILTER_VALIDATE_URL)
            && in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }
}
