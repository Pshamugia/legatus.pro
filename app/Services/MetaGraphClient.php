<?php

namespace App\Services;

use App\Models\ChannelConnection;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class MetaGraphClient
{
    public function authorizationUrl(string $provider, string $state, string $redirectUri): string
    {
        $parameters = [
            'client_id' => config('meta.app_id'),
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'response_type' => 'code',
            'scope' => implode(',', config("meta.scopes.{$provider}", [])),
        ];

        $loginConfigId = trim((string) config('meta.login_config_id'));
        if ($loginConfigId !== '') {
            $parameters['config_id'] = $loginConfigId;
            $parameters['override_default_response_type'] = 'true';
            unset($parameters['scope']);
        }

        $query = http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);

        return config('meta.dialog_url').'/'.config('meta.graph_version').'/dialog/oauth?'.$query;
    }

    public function exchangeCode(string $code, string $redirectUri): array
    {
        $tokenResponse = $this->request()->get($this->url('oauth/access_token'), [
            'client_id' => config('meta.app_id'),
            'client_secret' => config('meta.app_secret'),
            'redirect_uri' => $redirectUri,
            'code' => $code,
        ]);
        throw_unless($tokenResponse->successful(), new \RuntimeException("Meta token exchange failed with HTTP {$tokenResponse->status()}."));
        $response = $tokenResponse->json();

        $token = (string) ($response['access_token'] ?? '');
        throw_if($token === '', new \RuntimeException('Meta did not return an access token.'));

        // Prefer a long-lived user token. Some test/business configurations do
        // not support the exchange, so the valid short-lived token remains a
        // safe fallback and its expiry is retained.
        try {
            $longLivedResponse = $this->request()->get($this->url('oauth/access_token'), [
                'grant_type' => 'fb_exchange_token',
                'client_id' => config('meta.app_id'),
                'client_secret' => config('meta.app_secret'),
                'fb_exchange_token' => $token,
            ]);
            throw_unless($longLivedResponse->successful(), new \RuntimeException('Long-lived Meta token exchange failed.'));
            $longLived = $longLivedResponse->json();
            if (is_string($longLived['access_token'] ?? null) && $longLived['access_token'] !== '') {
                $response = $longLived;
                $token = $longLived['access_token'];
            }
        } catch (\Throwable) {
            // The original token is still valid and can complete onboarding.
        }

        return [
            'access_token' => $token,
            'expires_in' => isset($response['expires_in']) ? (int) $response['expires_in'] : null,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function managedAccounts(string $userAccessToken): array
    {
        $accounts = [];
        $after = null;

        do {
            $query = [
                'fields' => 'id,name,access_token,instagram_business_account{id,username,name}',
                'limit' => 100,
            ];
            if (is_string($after) && $after !== '') {
                $query['after'] = $after;
            }

            $accountsResponse = $this->authorizedRequest($userAccessToken)->get($this->url('me/accounts'), $query);
            throw_unless($accountsResponse->successful(), new \RuntimeException("Meta account discovery failed with HTTP {$accountsResponse->status()}."));
            $response = $accountsResponse->json();
            $accounts = array_merge($accounts, array_values((array) ($response['data'] ?? [])));
            $after = data_get($response, 'paging.cursors.after');
            $hasNext = is_string(data_get($response, 'paging.next')) && data_get($response, 'paging.next') !== '';
        } while ($hasNext && is_string($after) && $after !== '');

        return $accounts;
    }

    public function subscribe(ChannelConnection $connection): void
    {
        // This endpoint installs the app on the linked Facebook Page and only
        // accepts Page webhook fields. Instagram topics (including
        // messaging_seen) are configured once at app level in Meta's App
        // Dashboard. Keep the Page-valid union identical for both providers so
        // connecting a linked Instagram account cannot narrow a Facebook setup.
        $fields = 'messages,messaging_postbacks,message_deliveries,message_reads';
        if ($connection->provider === 'facebook') {
            $fields .= ',message_echoes';
        }
        if ((bool) config('meta.comment_to_sale_enabled') && $connection->provider === 'facebook') {
            $fields .= ',feed';
        }

        $this->authorizedRequest($connection->access_token)
            ->post($this->url($connection->graphAccountId().'/subscribed_apps'), [
                'subscribed_fields' => $fields,
            ])
            ->throw();
    }

    public function unsubscribe(ChannelConnection $connection): void
    {
        $this->authorizedRequest($connection->access_token)
            ->delete($this->url($connection->graphAccountId().'/subscribed_apps'))
            ->throw();
    }

    public function sendText(ChannelConnection $connection, string $recipientId, string $text): array
    {
        throw_unless($connection->isActive(), new \RuntimeException('The Meta channel connection is not active.'));
        throw_if($recipientId === '', new \InvalidArgumentException('A Meta recipient ID is required.'));

        $payload = [
            'recipient' => ['id' => $recipientId],
            'message' => ['text' => $connection->provider === 'instagram'
                ? $this->instagramText($text)
                : Str::limit($text, 2000, '')],
        ];
        if ($connection->provider === 'facebook') {
            $payload['messaging_type'] = 'RESPONSE';
        }

        // Never retry a send at the HTTP transport layer. Meta has no
        // idempotency key for this endpoint, so a timeout can mean the message
        // was accepted even though the response was lost.
        return $this->authorizedRequest($connection->access_token, retry: false)
            ->post($this->url($connection->graphAccountId().'/messages'), $payload)
            ->throw()
            ->json();
    }

    public function replyToComment(ChannelConnection $connection, string $commentId, string $text): array
    {
        throw_unless($connection->isActive(), new \RuntimeException('The Meta channel connection is not active.'));
        throw_if($commentId === '', new \InvalidArgumentException('A Meta comment ID is required.'));

        $endpoint = $connection->provider === 'instagram'
            ? $commentId.'/replies'
            : $commentId.'/comments';

        return $this->authorizedRequest($connection->access_token, retry: false)
            ->post($this->url($endpoint), [
                'message' => Str::limit(trim($text), 1000, ''),
            ])
            ->throw()
            ->json();
    }

    public function commentDetails(ChannelConnection $connection, string $commentId): array
    {
        throw_unless($connection->isActive(), new \RuntimeException('The Meta channel connection is not active.'));
        throw_if($commentId === '', new \InvalidArgumentException('A Meta comment ID is required.'));

        $fields = $connection->provider === 'instagram'
            ? 'id,text,from{id,username},timestamp,media{id}'
            : 'id,message,from{id,name},created_time,parent{id}';

        return $this->authorizedRequest($connection->access_token)
            ->get($this->url($commentId), ['fields' => $fields])
            ->throw()
            ->json();
    }

    public function postDetails(ChannelConnection $connection, string $postId): array
    {
        throw_unless($connection->isActive(), new \RuntimeException('The Meta channel connection is not active.'));
        throw_if($postId === '', new \InvalidArgumentException('A Meta post ID is required.'));

        $fields = $connection->provider === 'instagram'
            ? 'id,caption,permalink'
            : 'id,message,permalink_url,attachments{url,target{id,url},subattachments{url,target{id,url}}}';

        return $this->authorizedRequest($connection->access_token)
            ->get($this->url($postId), ['fields' => $fields])
            ->throw()
            ->json();
    }

    public function publishFacebookPost(ChannelConnection $connection, string $message, string $link, ?string $imageUrl = null): array
    {
        throw_unless($connection->provider === 'facebook' && $connection->isActive(), new \RuntimeException('An active Facebook Page connection is required.'));

        if (filled($imageUrl)) {
            $caption = str_contains($message, $link) ? $message : $message."\n\n".$link;

            return $this->authorizedRequest($connection->access_token, retry: false)
                ->post($this->url($connection->external_account_id.'/photos'), [
                    'caption' => Str::limit($caption, 5900, ''),
                    'url' => $imageUrl,
                ])->throw()->json();
        }

        return $this->authorizedRequest($connection->access_token, retry: false)
            ->post($this->url($connection->external_account_id.'/feed'), [
                'message' => Str::limit($message, 6000, ''),
                'link' => $link,
            ])->throw()->json();
    }

    public function updateFacebookPost(ChannelConnection $connection, string $postId, string $message, bool $photoObject = false): void
    {
        throw_unless($connection->provider === 'facebook' && $connection->isActive(), new \RuntimeException('An active Facebook Page connection is required.'));
        throw_if(trim($postId) === '', new \InvalidArgumentException('A Facebook post ID is required.'));

        $this->authorizedRequest($connection->access_token, retry: false)
            ->post($this->url($postId), [
                $photoObject ? 'caption' : 'message' => Str::limit($message, $photoObject ? 5900 : 6000, ''),
            ])->throw();
    }

    public function deleteFacebookPost(ChannelConnection $connection, string $postId): void
    {
        throw_unless($connection->provider === 'facebook' && $connection->isActive(), new \RuntimeException('An active Facebook Page connection is required.'));
        throw_if(trim($postId) === '', new \InvalidArgumentException('A Facebook post ID is required.'));

        $this->authorizedRequest($connection->access_token, retry: false)
            ->delete($this->url($postId))
            ->throw();
    }

    public function publishInstagramPost(ChannelConnection $connection, string $caption, string $imageUrl): array
    {
        throw_unless($connection->provider === 'instagram' && $connection->isActive(), new \RuntimeException('An active Instagram connection is required.'));
        throw_if($imageUrl === '', new \RuntimeException('Instagram publishing requires a public product image.'));

        $container = $this->authorizedRequest($connection->access_token, retry: false)
            ->post($this->url($connection->external_account_id.'/media'), [
                'image_url' => $imageUrl,
                'caption' => Str::limit($caption, 2200, ''),
            ])->throw()->json();
        $creationId = (string) ($container['id'] ?? '');
        throw_if($creationId === '', new \RuntimeException('Meta did not create an Instagram media container.'));

        $this->waitForInstagramContainer($connection, $creationId, 'post');

        return $this->authorizedRequest($connection->access_token, retry: false)
            ->post($this->url($connection->external_account_id.'/media_publish'), [
                'creation_id' => $creationId,
            ])->throw()->json();
    }

    public function publishFacebookStory(ChannelConnection $connection, string $imageUrl): array
    {
        throw_unless($connection->provider === 'facebook' && $connection->isActive(), new \RuntimeException('An active Facebook Page connection is required.'));
        throw_if($imageUrl === '', new \RuntimeException('Facebook Story publishing requires a public product image.'));

        $photo = $this->authorizedRequest($connection->access_token, retry: false)
            ->post($this->url($connection->external_account_id.'/photos'), [
                'url' => $imageUrl,
                'published' => false,
            ])->throw()->json();
        $photoId = (string) ($photo['id'] ?? '');
        throw_if($photoId === '', new \RuntimeException('Meta did not create an unpublished Facebook Story photo.'));

        return $this->authorizedRequest($connection->access_token, retry: false)
            ->post($this->url($connection->external_account_id.'/photo_stories'), [
                'photo_id' => $photoId,
            ])->throw()->json();
    }

    public function publishInstagramStory(ChannelConnection $connection, string $imageUrl): array
    {
        throw_unless($connection->provider === 'instagram' && $connection->isActive(), new \RuntimeException('An active Instagram connection is required.'));
        throw_if($imageUrl === '', new \RuntimeException('Instagram Story publishing requires a public product image.'));

        $container = $this->authorizedRequest($connection->access_token, retry: false)
            ->post($this->url($connection->external_account_id.'/media'), [
                'image_url' => $imageUrl,
                'media_type' => 'STORIES',
            ])->throw()->json();
        $creationId = (string) ($container['id'] ?? '');
        throw_if($creationId === '', new \RuntimeException('Meta did not create an Instagram Story container.'));

        $this->waitForInstagramContainer($connection, $creationId, 'Story');

        return $this->authorizedRequest($connection->access_token, retry: false)
            ->post($this->url($connection->external_account_id.'/media_publish'), [
                'creation_id' => $creationId,
            ])->throw()->json();
    }

    public function createInstagramReelContainer(ChannelConnection $connection, string $videoUrl, string $caption): string
    {
        throw_unless($connection->provider === 'instagram' && $connection->isActive(), new \RuntimeException('An active Instagram connection is required.'));
        $response = $this->authorizedRequest($connection->access_token, retry: false)
            ->post($this->url($connection->external_account_id.'/media'), [
                'media_type' => 'REELS', 'video_url' => $videoUrl,
                'caption' => Str::limit($caption, 2200, ''), 'share_to_feed' => true,
            ])->throw()->json();
        $id = (string) ($response['id'] ?? '');
        throw_if($id === '', new \RuntimeException('Meta did not create an Instagram Reel container.'));

        return $id;
    }

    public function instagramReelContainerStatus(ChannelConnection $connection, string $containerId): string
    {
        return (string) data_get(
            $this->authorizedRequest($connection->access_token, retry: false)
                ->get($this->url($containerId), ['fields' => 'status_code'])->throw()->json(),
            'status_code',
            '',
        );
    }

    private function waitForInstagramContainer(ChannelConnection $connection, string $containerId, string $kind): void
    {
        $status = '';
        for ($attempt = 0; $attempt < 12; $attempt++) {
            $result = $this->authorizedRequest($connection->access_token, retry: false)
                ->get($this->url($containerId), ['fields' => 'status_code,status'])
                ->throw()
                ->json();
            $status = strtoupper(trim((string) ($result['status_code'] ?? $result['status'] ?? '')));

            if ($status === 'FINISHED') {
                return;
            }
            if (in_array($status, ['ERROR', 'EXPIRED'], true)) {
                throw new \RuntimeException("Instagram could not prepare the {$kind} container ({$status}).");
            }
            if ($attempt < 11 && ! app()->environment('testing')) {
                usleep(1000000);
            }
        }

        throw new \RuntimeException("Instagram did not finish preparing the {$kind} container in time.");
    }

    public function publishInstagramReelContainer(ChannelConnection $connection, string $containerId): array
    {
        return $this->authorizedRequest($connection->access_token, retry: false)
            ->post($this->url($connection->external_account_id.'/media_publish'), ['creation_id' => $containerId])
            ->throw()->json();
    }

    public function startFacebookReel(ChannelConnection $connection): string
    {
        throw_unless($connection->provider === 'facebook' && $connection->isActive(), new \RuntimeException('An active Facebook Page connection is required.'));
        $response = $this->authorizedRequest($connection->access_token, retry: false)
            ->post($this->url($connection->external_account_id.'/video_reels'), ['upload_phase' => 'start'])
            ->throw()->json();
        $id = (string) ($response['video_id'] ?? '');
        throw_if($id === '', new \RuntimeException('Meta did not create a Facebook Reel upload session.'));

        return $id;
    }

    public function uploadFacebookReel(ChannelConnection $connection, string $videoId, string $videoUrl): void
    {
        $this->authorizedRequest($connection->access_token, retry: false)
            ->withHeaders(['file_url' => $videoUrl])
            ->post('https://rupload.facebook.com/video-upload/'.config('meta.graph_version').'/'.$videoId)
            ->throw();
    }

    public function finishFacebookReel(ChannelConnection $connection, string $videoId, string $caption): array
    {
        return $this->authorizedRequest($connection->access_token, retry: false)
            ->post($this->url($connection->external_account_id.'/video_reels'), [
                'upload_phase' => 'finish', 'video_id' => $videoId,
                'video_state' => 'PUBLISHED', 'description' => Str::limit($caption, 2200, ''),
            ])->throw()->json();
    }

    /** @return array<int, array<string, mixed>> */
    public function recentFacebookMessages(ChannelConnection $connection): array
    {
        throw_unless($connection->provider === 'facebook', new \InvalidArgumentException('Facebook connection required.'));

        $response = $this->authorizedRequest($connection->access_token)
            ->get($this->url($connection->external_account_id.'/conversations'), [
                'fields' => 'id,updated_time,messages.limit(10){id,message,from,to,created_time,attachments,is_unsupported}',
                'limit' => 25,
            ])
            ->throw()
            ->json();

        return collect((array) ($response['data'] ?? []))
            ->flatMap(fn (array $conversation): array => (array) data_get($conversation, 'messages.data', []))
            ->filter(fn ($message): bool => is_array($message))
            ->values()
            ->all();
    }

    private function request(bool $retry = true): PendingRequest
    {
        $request = Http::acceptJson()
            ->asJson()
            ->connectTimeout(max(1, (int) config('meta.connect_timeout')))
            ->timeout(max(2, (int) config('meta.timeout')));

        $retries = max(0, (int) config('meta.retries'));

        return $retry && $retries > 0
            ? $request->retry($retries, 300, throw: false)
            : $request;
    }

    private function authorizedRequest(string $token, bool $retry = true): PendingRequest
    {
        return $this->request($retry)
            ->withToken($token)
            ->withQueryParameters(['appsecret_proof' => $this->appSecretProof($token)]);
    }

    private function appSecretProof(string $token): string
    {
        return hash_hmac('sha256', $token, (string) config('meta.app_secret'));
    }

    private function instagramText(string $text): string
    {
        throw_if(! mb_check_encoding($text, 'UTF-8'), new \InvalidArgumentException('Instagram message must be valid UTF-8.'));
        throw_if(mb_strlen($text, 'UTF-8') >= 1000, new \LengthException('Instagram message must contain fewer than 1000 characters.'));

        return $text;
    }

    private function url(string $path): string
    {
        return config('meta.graph_url').'/'.config('meta.graph_version').'/'.ltrim($path, '/');
    }
}
