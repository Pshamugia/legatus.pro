<?php

namespace App\Jobs;

use App\Models\WriterAnniversaryPost;
use App\Models\WriterAnniversarySchedule;
use App\Services\SocialMediaTemplateService;
use App\Services\WriterAnniversaryCardDesigner;
use App\Services\WriterAnniversaryDiscovery;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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

    public function handle(WriterAnniversaryDiscovery $discovery, WriterAnniversaryCardDesigner $cards): void
    {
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
                    'wikidata_id' => $writer['wikidata_id'],
                    'writer_name' => $writer['writer_name'],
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
            'last_error' => Str::limit($exception?->getMessage() ?: 'Writer research failed.', 2000, ''),
        ]);
    }

    private function caption(array $writer, string $provider): string
    {
        $years = $writer['birth_year'].'–'.($writer['death_year'] ?? 'დღემდე');
        $bio = 'https://www.wikidata.org/wiki/'.$writer['wikidata_id'];
        if ($provider === 'threads') {
            $caption = "📚 დღის იუბილარი\n{$writer['writer_name']} ({$years})"
                ."\n\n„{$writer['quote']}“"
                ."\n\nციტატის წყარო: {$writer['quote_source_url']}";
            throw_if(mb_strlen($caption) > 500, new \RuntimeException('The verified writer caption exceeds the Threads limit without a safe way to preserve its source.'));

            return $caption;
        }
        $caption = "📚 დღის იუბილარი\n\nდღეს დაიბადა {$writer['writer_name']} ({$years})."
            ."\n\n„{$writer['quote']}“\n— {$writer['writer_name']}"
            ."\n\nციტატის წყარო: {$writer['quote_source_title']}\n{$writer['quote_source_url']}"
            ."\nბიოგრაფიული მონაცემები: {$bio}";
        if (filled($writer['image_source_url'])) {
            $credit = collect([$writer['image_creator'], $writer['image_license']])->filter()->join(', ');
            $caption .= "\nფოტო: {$credit}\n{$writer['image_source_url']}";
        }

        return $caption;
    }
}
