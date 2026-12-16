<?php

namespace App\Models;

use App\Support\WidgetTheme;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Agent extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = ['channels' => 'array', 'settings' => 'array', 'is_active' => 'boolean'];

    public function hasCustomAssistantName(): bool
    {
        $name = trim((string) $this->name);

        return $name !== '' && ! in_array(mb_strtolower($name), ['legatus', 'ai assistant', 'ai ასისტენტი'], true);
    }

    public function assistantDisplayName(): string
    {
        return $this->hasCustomAssistantName() ? trim((string) $this->name) : 'AI Assistant';
    }

    public function websiteWidgetEnabled(): bool
    {
        // Null predates per-channel controls, so keep existing installations on
        // until an owner or admin explicitly disables the website channel.
        return ! is_array($this->channels) || in_array('web', $this->channels, true);
    }

    public function humanHandoffEnabled(): bool
    {
        return (bool) data_get($this->settings, 'human_handoff_enabled', true);
    }

    public function automaticCommentRepliesEnabled(): bool
    {
        return (bool) data_get($this->settings, 'automatic_comment_replies_enabled', true);
    }

    /**
     * @return array{preset: string, primary: string, accent: string, primary_foreground: string, accent_foreground: string}
     */
    public function widgetTheme(): array
    {
        return WidgetTheme::resolve(data_get($this->settings, 'widget_theme'));
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * Products that may be exposed to this business's customers.
     *
     * Once a real source is connected, static Build Week fixture products
     * must never be mixed into the live business catalogue.
     */
    public function customerProducts(): HasMany
    {
        $products = $this->products();
        $hasRealSource = $this->knowledgeSources()
            ->where(function ($query): void {
                $query->whereNotNull('url')->where('url', '!=', '')
                    ->orWhere(function ($fileQuery): void {
                        $fileQuery->whereNotNull('file_path')->where('file_path', '!=', '');
                    });
            })
            ->exists();

        if (! $hasRealSource) {
            return $products;
        }

        $staticSourceIds = $this->knowledgeSources()
            ->whereNull('url')
            ->whereNull('file_path')
            ->pluck('id');

        if ($staticSourceIds->isNotEmpty()) {
            $products->where(function ($query) use ($staticSourceIds): void {
                $query->whereNull('metadata->source_id')
                    ->orWhereNotIn('metadata->source_id', $staticSourceIds);
            });
        }

        return $products;
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function channelConnections(): HasMany
    {
        return $this->hasMany(ChannelConnection::class);
    }

    public function socialMediaSchedules(): HasMany
    {
        return $this->hasMany(SocialMediaSchedule::class);
    }

    public function socialMediaPosts(): HasMany
    {
        return $this->hasMany(SocialMediaPost::class);
    }

    public function socialMediaTemplates(): HasMany
    {
        return $this->hasMany(SocialMediaTemplate::class);
    }

    public function writerAnniversarySchedule(): HasOne
    {
        return $this->hasOne(WriterAnniversarySchedule::class);
    }

    public function writerAnniversaryPosts(): HasMany
    {
        return $this->hasMany(WriterAnniversaryPost::class);
    }

    public function writerAnniversaryAvailable(): bool
    {
        return (bool) data_get($this->settings, 'features.writer_anniversary', false);
    }

    public function aiReelSchedules(): HasMany
    {
        return $this->hasMany(AiReelSchedule::class);
    }

    public function aiReels(): HasMany
    {
        return $this->hasMany(AiReel::class);
    }

    public function commerceAttributions(): HasMany
    {
        return $this->hasMany(CommerceAttribution::class);
    }

    public function commerceAttributionOrders(): HasMany
    {
        return $this->hasMany(CommerceAttributionOrder::class);
    }

    public function knowledgeSources(): HasMany
    {
        return $this->hasMany(KnowledgeSource::class);
    }

    public function commerceConnection(): HasOne
    {
        return $this->hasOne(CommerceConnection::class);
    }

    public function merchandisingRules(): HasMany
    {
        return $this->hasMany(ProductMerchandisingRule::class);
    }
}
