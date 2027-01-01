<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class UserContact extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'whatsapp',
        'whatsapp_instance',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function pixKey(): HasOne
    {
        return $this->hasOne(UserPixKey::class, 'user_id', 'user_id');
    }
}