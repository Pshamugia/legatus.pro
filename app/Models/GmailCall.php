<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GmailCall extends Model
{
    protected $guarded = [];
    protected $hidden = ['payload'];
    protected $casts = ['payload' => 'encrypted:array'];
    public function account() { return $this->belongsTo(GmailAccount::class, 'gmail_account_id'); }
}
