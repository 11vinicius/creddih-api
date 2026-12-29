<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserContact extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'chave_pix',
        'whatsapp',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}