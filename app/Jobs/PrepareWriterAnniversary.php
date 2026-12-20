<?php

namespace App\Jobs;

use App\Models\WriterAnniversaryPost;
use App\Models\WriterAnniversarySchedule;
use App\Services\PublicProductAvailabilityVerifier;
use App\Services\SocialMediaTemplateService;
use App\Services\WriterAnniversaryCardDesigner;
use App\Services\WriterAnniversaryDiscovery;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;

class PrepareWriterAnniversary implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 150;

    public int $uniqueFor = 3600;

    public function __construct(public int $scheduleId, public string $anniversaryDate) {}

    public function uniqueId(): string
    {
        return "writer-anniversary:{$this->scheduleId}:{$this->anniversaryDate}";
    }

    public function handle(
        WriterAnniversaryDiscovery $discovery,
        WriterAnniversaryCardDesigner $cards,
        PublicProductAvailabilityVerifier $availability,
    ): void {
        $schedule = WriterAnniversarySchedule::query()->with('agent')->find($this->scheduleId);
        if (! $schedule?->enabled || ! $schedule->agent?->writerAnniversaryAvailable()
            || $schedule->posts()->whereDate('anniversary_date', $this->anniversaryDate)->exists()) {
            return;
        }

        $connections = $schedule->agent->channelConnections()
            ->whereIn('provider', SocialMediaTemplateService::PROVIDERS)
            ->where('status', 'active')->get()->filter->isActive()->unique('provider');
        throw_if($connections->isEmpty(), new \RuntimeException('No active social publishing connection is available.'));

        $writer = $discovery->discover($schedule->agent, Carbon::parse($this->anniversaryDate, $schedule->timezone));
        if ($writer === []) {
            $schedule->update(['last_error' => null]);

            return;
        }
        $product = $schedule->agent->customerProducts()->find($writer['product_id']);
        throw_if(! $product || ! $product->is_active || (int) $product->stock <= 0
            || ! $product->matchesPublicProductUrl($writer['product_url']) || $availability->verify($product) === false,
            new \RuntimeException('The anniversary writer no longer has a verified in-stock catalogue product.'));
        $cardUrl = $cards->render($writer);
        $posts = DB::transaction(function () use ($schedule, $connections, $writer, $cardUrl) {
            return $connections->map(function ($connection) use ($schedule, $writer, $cardUrl) {
                return WriterAnniversaryPost::query()->firstOrCreate([
                    'writer_anniversary_schedule_id' => $schedule->id,
                    'anniversary_date' => $this->anniversaryDate,
                    'provider' => $connection->provider,
                ], [
                    'agent_id' => $schedule->agent_id,
                    'status' => 'queued',
                    'product_id' => $writer['product_id'],
                    'wikidata_id' => $writer['wikidata_id'],
                    'writer_name' => $writer['writer_name'],
                    'event_type' => $writer['event_type'],
                    'event_year' => $writer['event_year'],
                    'years_ago' => $writer['years_ago'],
                    'product_title' => $writer['product_title'],
                    'product_url' => $writer['product_url'],
                    'birth_year' => $writer['birth_year'],
                    'death_year' => $writer['death_year'],
                    'quote' => $writer['quote'],
                    'quote_language' => $writer['quote_language'],
                    'quote_source_url' => $writer['quote_source_url'],
                    'quote_source_title' => $writer['quote_source_title'],
                    'biography_source_url' => $writer['biography_source_url'],
                    'image_url' => $writer['image_url'],
                    'image_source_url' => $writer['image_source_url'],
                    'image_license' => $writer['image_license'],
                    'image_creator' => $writer['image_creator'],
                    'card_url' => $cardUrl,
                    'caption' => $this->caption($writer, $connection->provider),
                    'source_payload' => $writer['source_payload'],
                ]);
            });
        });

        $schedule->update(['last_error' => null]);
        $posts->each(fn ($post) => PublishWriterAnniversaryPost::dispatch($post->id)->onQueue('channels'));
    }

    public function failed(?\Throwable $exception): void
    {
        WriterAnniversarySchedule::query()->whereKey($this->scheduleId)->update([
            'last_error' => $this->failureCode($exception),
        ]);
    }

    private function failureCode(?\Throwable $exception): string
    {
        if ($exception instanceof ConnectionException) {
            return 'research_temporarily_unavailable';
        }
        if ($exception instanceof RequestException) {
            $status = $exception->response->status();
            if ($status === 429 || $status >= 500) {
                return 'research_temporarily_unavailable';
            }
        }
        if ($exception?->getMessage() === 'No active social publishing connection is available.') {
            return 'publishing_connection_unavailable';
        }

        return 'writer_research_failed';
    }

    private function caption(array $writer, string $provider): string
    {
        $years = $writer['birth_year'].'–'.($writer['death_year'] ?? 'დღემდე');
        $event = $writer['event_type'] === 'death' ? 'გარდაიცვალა' : 'დაიბადა';
        $elapsed = (int) $writer['years_ago'] === 0 ? 'წელს' : "{$writer['years_ago']} წლის წინ";
        $eventLine = "ამ რიცხვში {$elapsed} {$event} {$writer['writer_name']} ({$years}).";
        if ($provider === 'threads') {
            $caption = "📚 დღეს\n{$eventLine}"
                ."\n\n„{$writer['quote']}“"
                ."\n\n📖 {$writer['product_title']}\n{$writer['product_url']}";
            throw_if(mb_strlen($caption) > 500, new \RuntimeException('The writer anniversary offer exceeds the Threads limit.'));

            return $caption;
        }
        $caption = "📚 დღეს\n\n{$eventLine}"
            ."\n\n„{$writer['quote']}“\n— {$writer['writer_name']}"
            ."\n\nამ ავტორის წიგნი ჩვენს მაღაზიაში:"
            ."\n📖 {$writer['product_title']}\n{$writer['product_url']}";

        return $caption;
    }
}
