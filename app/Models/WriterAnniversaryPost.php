<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WriterAnniversaryPost extends Model
{
    protected $guarded = [];

    protected $casts = [
        'anniversary_date' => 'date',
        'published_at' => 'datetime',
        'source_payload' => 'array',
    ];

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(WriterAnniversarySchedule::class, 'writer_anniversary_schedule_id');
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
