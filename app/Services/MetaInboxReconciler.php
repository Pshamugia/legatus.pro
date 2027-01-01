<?php

namespace App\Services;

use App\Jobs\ProcessMetaInboundMessage;
use App\Models\ChannelConnection;
use App\Models\ChannelMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class MetaInboxReconciler
{
    public function __construct(
        private readonly MetaGraphClient $graph,
        private readonly MetaNativeReplyRecorder $nativeReplies,
    ) {}

    public function captureHumanReplySince(
        ChannelConnection $connection,
        string $recipientId,
        Carbon $since,
    ): bool {
        if (! $connection->isActive() || $connection->provider !== 'facebook' || $recipientId === '') {
            return false;
        }

        $messages = collect($this->graph->recentFacebookMessages($connection))
            ->sortBy(fn (array $message): string => (string) ($message['created_time'] ?? ''));

        foreach ($messages as $message) {
            $createdAt = $this->cursor($message['created_time'] ?? null);
            $messageId = trim((string) ($message['id'] ?? ''));
            $senderId = trim((string) data_get($message, 'from.id', ''));
            $messageRecipientId = trim((string) data_get($message, 'to.data.0.id', ''));
            $text = trim((string) ($message['message'] ?? ''));

            if (! $createdAt
                || $createdAt->lt($since->copy()->subSeconds(2))
                || $messageId === ''
                || $senderId !== $connection->external_account_id
                || $messageRecipientId !== $recipientId
                || $text === '') {
                continue;
            }

            if ($this->nativeReplies->record($connection, [
                'provider_message_id' => $messageId,
                'sender_id' => $senderId,
                'recipient_id' => $messageRecipientId,
                'message_type' => 'text',
                'text' => $text,
                'timestamp' => $createdAt->toIso8601String(),
            ])) {
                return true;
            }
        }

        return false;
    }

    public function reconcile(ChannelConnection $connection, int $lookbackMinutes = 5): int
    {
        if (! $connection->isActive() || $connection->provider !== 'facebook') {
            return 0;
        }

        $metadata = (array) $connection->metadata;
        // Re-scan a bounded overlap: Graph replies can arrive after a prior
        // reconciliation, and idempotent provider IDs prevent duplicates.
        $cursor = now()->subMinutes(max(1, min(60, $lookbackMinutes)));
        $imported = 0;

        try {
            $messages = collect($this->graph->recentFacebookMessages($connection))
                ->sortBy(fn (array $message): string => (string) ($message['created_time'] ?? ''));

            foreach ($messages as $message) {
                $createdAt = $this->cursor($message['created_time'] ?? null);
                $messageId = trim((string) ($message['id'] ?? ''));
                $senderId = trim((string) data_get($message, 'from.id', ''));
                $text = trim((string) ($message['message'] ?? ''));
                $isUnsupported = ($message['is_unsupported'] ?? false) === true;
                $attachments = collect((array) data_get($message, 'attachments.data', []))
                    ->map(function ($attachment): array {
                        if (MetaWebhookNormalizer::isSticker((array) $attachment)) {
                            return ['type' => 'sticker'];
                        }
                        $mimeType = strtolower(trim((string) data_get($attachment, 'mime_type', '')));
                        $type = str_starts_with($mimeType, 'image/') || filled(data_get($attachment, 'image_data'))
                            ? 'image'
                            : (str_starts_with($mimeType, 'video/') || filled(data_get($attachment, 'video_data')) ? 'video' : 'file');

                        $url = $type === 'image' ? data_get($attachment, 'image_data.url') : null;

                        return array_filter([
                            'type' => $type,
                            'url' => is_string($url) && str_starts_with($url, 'https://') ? $url : null,
                        ], fn ($value): bool => $value !== null);
                    })
                    ->take(5)
                    ->values()
                    ->all();
                $hasAttachment = $attachments !== [];
                $stickerOnly = $text === '' && $hasAttachment
                    && collect($attachments)->every(fn (array $attachment): bool => $attachment['type'] === 'sticker');
                $hasImage = collect($attachments)->contains(fn (array $attachment): bool => $attachment['type'] === 'image');
                $hasCustomerText = $text !== '';
                if (! $createdAt || $createdAt->lte($cursor) || $messageId === '' || $senderId === '') {
                    continue;
                }
                if ($text === '' && ! $hasAttachment && ! $isUnsupported) {
                    continue;
                }
                if ($isUnsupported) {
                    $record = ChannelMessage::query()->firstOrCreate(
                        [
                            'channel_connection_id' => $connection->id,
                            'direction' => 'inbound',
                            'provider_message_id' => $messageId,
                        ],
                        [
                            'provider_sender_id' => $senderId,
                            'provider_recipient_id' => $connection->external_account_id,
                            'message_type' => 'system',
                            'status' => 'ignored',
                            'payload' => [
                                'text' => null,
                                'attachments' => [],
                                'suppress_reply' => true,
                                'ignore_without_conversation' => true,
                                'provider_timestamp' => $createdAt->toIso8601String(),
                                'reconciled_from_graph' => true,
                            ],
                            'received_at' => $createdAt,
                            'processed_at' => now(),
                        ],
                    );
                    if ($record->wasRecentlyCreated) {
                        $imported++;
                    }

                    continue;
                }
                if ($senderId === $connection->external_account_id) {
                    // Allow our Send API outbox time to persist its MID before
                    // interpreting an unmatched Page reply as human takeover.
                    if ($createdAt->gt(now()->subSeconds(45))) {
                        continue;
                    }
                    $recipientId = trim((string) data_get($message, 'to.data.0.id', ''));
                    if ($recipientId !== '' && $text !== '' && $this->nativeReplies->record($connection, [
                        'provider_message_id' => $messageId,
                        'sender_id' => $senderId,
                        'recipient_id' => $recipientId,
                        'message_type' => 'text',
                        'text' => $text,
                        'timestamp' => $createdAt->toIso8601String(),
                    ])) {
                        $imported++;
                    }

                    continue;
                }
                if ($text === '') {
                    $text = $stickerOnly ? '[Customer sent a sticker.]'
                        : ($hasImage ? '[Customer sent an image.]' : '[Customer sent an attachment.]');
                }

                $record = ChannelMessage::query()->firstOrCreate(
                    [
                        'channel_connection_id' => $connection->id,
                        'direction' => 'inbound',
                        'provider_message_id' => $messageId,
                    ],
                    [
                        'provider_sender_id' => $senderId,
                        'provider_recipient_id' => $connection->external_account_id,
                        'message_type' => $hasAttachment && ($hasImage || ! $hasCustomerText) ? 'attachment' : 'text',
                        'status' => 'received',
                        'payload' => [
                            'text' => mb_substr($text, 0, 4000),
                            'attachments' => $attachments,
                            'requires_human' => false,
                            'suppress_reply' => $stickerOnly,
                            'provider_timestamp' => $createdAt->toIso8601String(),
                            'reconciled_from_graph' => true,
                        ],
                        'received_at' => $createdAt,
                    ],
                );

                if ($record->wasRecentlyCreated) {
                    ProcessMetaInboundMessage::dispatch($record->id)->onQueue('channels');
                    $imported++;
                }
            }

            $metadata['inbox_reconciled_at'] = now()->toIso8601String();
            $connection->forceFill(['metadata' => $metadata, 'last_error' => null])->save();
        } catch (\Throwable $exception) {
            Log::warning('Meta inbox reconciliation failed.', [
                'connection_id' => $connection->id,
                'status' => $connection->status,
                'error' => $exception->getMessage(),
            ]);
        }

        return $imported;
    }

    private function cursor(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
