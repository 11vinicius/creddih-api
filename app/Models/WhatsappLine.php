<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsappLine extends Model
{
    protected $table = 'whatsapp_lines';

    protected $fillable = [
        'user_contact_id',
        'label',
        'phone_e164',
        'session_key',
        'status',
        'qr_data_url',
        'last_error',
        'qr_updated_at',
        'connected_at',
    ];

    protected $casts = [
        'qr_updated_at' => 'datetime',
        'connected_at' => 'datetime',
    ];

    public function contact(): BelongsTo
    {
        return $this->belongsTo(UserContact::class, 'user_contact_id');
    }
}