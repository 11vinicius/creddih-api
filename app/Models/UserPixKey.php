<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class UserPixKey extends Model
{
    use HasFactory;

    protected $table = 'user_pix_keys';

    protected $fillable = [
        'user_id',
        'chave_pix',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function contact(): HasOne
    {
        return $this->hasOne(UserContact::class, 'user_id', 'user_id');
    }
}