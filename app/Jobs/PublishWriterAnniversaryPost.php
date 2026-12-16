<?php

namespace App\Jobs;

use App\Models\WriterAnniversaryPost;
use App\Services\LinkedInClient;
use App\Services\MetaGraphClient;
use App\Services\PublicProductAvailabilityVerifier;
use App\Services\ThreadsClient;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

class PublishWriterAnniversaryPost implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 600;

    public function __construct(public int $postId) {}

    public function uniqueId(): string
    {
        return 'writer-anniversary-post:'.$this->postId;
    }

    public function handle(
        MetaGraphClient $meta,
        ThreadsClient $threads,
        LinkedInClient $linkedin,
        PublicProductAvailabilityVerifier $availability,
    ): void {
        $post = WriterAnniversaryPost::query()->with(['schedule', 'agent', 'product'])->find($this->postId);
        if (! $post || $post->status !== 'queued' || ! $post->schedule?->enabled
            || ! $post->agent?->writerAnniversaryAvailable()) {
            return;
        }
        if (! $post->product || $post->product->agent_id !== $post->agent_id || ! $post->product->is_active
            || (int) $post->product->stock <= 0 || ! $post->product->matchesPublicProductUrl($post->product_url)
            || $availability->verify($post->product) === false) {
            $post->update([
                'status' => 'skipped',
                'failure_reason' => 'The offered catalogue product is no longer verified as in stock.',
            ]);

            return;
        }
        $connection = $post->agent->channelConnections()->where('provider', $post->provider)
            ->where('status', 'active')->first();
        throw_if(! $connection?->isActive(), new \RuntimeException("The {$post->provider} publishing connection is not active."));

        $post->increment('attempts');
        try {
            $result = match ($post->provider) {
                'instagram' => $meta->publishInstagramPost($connection, $post->caption, $post->card_url),
                'threads' => $threads->publish($connection, $post->caption, $post->card_url),
                'linkedin' => $linkedin->publish($connection, $post->caption, $post->card_url),
                'facebook' => $meta->publishFacebookPost($connection, $post->caption, $post->product_url, $post->card_url),
                default => throw new \RuntimeException("Unsupported social publishing provider: {$post->provider}."),
            };
            $post->update([
                'status' => 'published',
                'provider_post_id' => (string) ($result['post_id'] ?? $result['id'] ?? ''),
                'published_at' => now(),
                'failure_reason' => null,
            ]);
        } catch (\Throwable $exception) {
            $post->update([
                'status' => $this->attempts() >= $this->tries ? 'failed' : 'queued',
                'failure_reason' => Str::limit($exception->getMessage(), 2000, ''),
            ]);
            throw $exception;
        }
    }

    public function failed(?\Throwable $exception): void
    {
        WriterAnniversaryPost::query()->whereKey($this->postId)->where('status', 'queued')->update([
            'status' => 'failed',
            'failure_reason' => Str::limit($exception?->getMessage() ?: 'Publishing stopped before confirmation.', 2000, ''),
        ]);
    }
}
