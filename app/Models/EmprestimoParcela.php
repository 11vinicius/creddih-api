<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmprestimoParcela extends Model
{
    use HasFactory;

    protected $table = 'emprestimo_parcelas';

    protected $fillable = [
        'emprestimo_id',
        'numero',
        'vencimento',
        'valor',
        'valor_pago',
        'desconto',
        'data_pagamento',
        'status',
        'baixado_por',
    ];

    protected function casts(): array
    {
        return [
            'numero' => 'integer',
            'vencimento' => 'date:Y-m-d',
            'valor' => 'decimal:2',
            'valor_pago' => 'decimal:2',
            'desconto' => 'decimal:2',
            'data_pagamento' => 'date:Y-m-d',
        ];
    }

    public function emprestimo(): BelongsTo
    {
        return $this->belongsTo(Emprestimo::class, 'emprestimo_id');
    }

    public function baixadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'baixado_por');
    }

    public function getSaldoRestanteAttribute(): float
    {
        $desconto = (float) ($this->desconto ?? 0);

        return round(max(0, (float) $this->valor - (float) $this->valor_pago - $desconto), 2);
    }
}