<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsappDispatchLog extends Model
{
    protected $fillable = [
        'automation_id',
        'installment_id',
        'session_key',
        'category',
        'idempotency_key',
        'rendered_message',
        'status',
        'scheduled_for',
        'sent_at',
        'error',
    ];

    protected $casts = [
        'scheduled_for' => 'datetime',
        'sent_at' => 'datetime',
    ];

    public function automation(): BelongsTo
    {
        return $this->belongsTo(WhatsappAutomation::class, 'automation_id');
    }
}