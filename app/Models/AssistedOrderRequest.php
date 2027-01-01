<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssistedOrderRequest extends Model
{
    protected $guarded = [];

    protected $casts = [
        'payload' => 'encrypted:array',
        'confirmed_at' => 'datetime',
        'sent_at' => 'datetime',
        'expires_at' => 'datetime',
    ];
}
