<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SocialMessage extends Model
{
    protected $fillable = [
        'platform',
        'account_id',
        'contact_id',
        'message_id',
        'direction',
        'text',
        'attachments',
        'sent_at',
    ];

    protected $casts = [
        'attachments' => 'array',
        'sent_at' => 'datetime',
    ];
}
