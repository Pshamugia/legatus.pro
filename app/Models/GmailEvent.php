<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GmailEvent extends Model
{
    protected $guarded = [];
    protected $hidden = ['reply'];
    protected $casts = ['reply' => 'encrypted'];
}
