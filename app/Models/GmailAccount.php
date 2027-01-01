<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GmailAccount extends Model
{
    protected $guarded = [];
    protected $hidden = ['credentials', 'cursor'];
    protected $casts = ['credentials' => 'encrypted:array', 'cursor' => 'encrypted:array', 'enabled_at' => 'datetime'];

    public function connection() { return $this->belongsTo(ChannelConnection::class, 'channel_connection_id'); }
    public function calls() { return $this->hasMany(GmailCall::class); }
    public function events() { return $this->hasMany(GmailEvent::class); }
}
