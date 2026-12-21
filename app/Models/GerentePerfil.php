<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GerentePerfil extends Model
{
    protected $table = 'gerente_perfis';

    protected $fillable = [
        'user_id',
        'owner_id',
        'comissao_percentual',
        'telefone',
        'documento',
        'observacoes',
    ];

    protected function casts(): array
    {
        return [
            'comissao_percentual' => 'decimal:2',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }
}