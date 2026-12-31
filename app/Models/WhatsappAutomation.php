<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WhatsappAutomation extends Model
{
    protected $fillable = [
        'user_id',
        'whatsapp_line_id',
        'template_key',
        'include_overdue',
        'include_due_today',
        'start_time',
        'timezone',
        'delay_min_sec',
        'delay_max_sec',
        'active',
    ];

    protected $casts = [
        'include_overdue' => 'boolean',
        'include_due_today' => 'boolean',
        'delay_min_sec' => 'integer',
        'delay_max_sec' => 'integer',
        'active' => 'boolean',
    ];

    public function line(): BelongsTo
    {
        return $this->belongsTo(WhatsappLine::class, 'whatsapp_line_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function dispatchLogs(): HasMany
    {
        return $this->hasMany(WhatsappDispatchLog::class, 'automation_id');
    }
}