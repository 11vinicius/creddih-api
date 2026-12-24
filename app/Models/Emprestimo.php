<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Emprestimo extends Model
{
    use HasFactory;

    protected $table = 'emprestimos';

    protected $fillable = [
        'cliente_id',
        'valor_principal',
        'taxa_juros_mensal',
        'multa_percentual',
        'mora_diaria_percentual',
        'mora_minima',
        'carencia_dias',
        'teto_divida',
        'quantidade_parcelas',
        'periodicidade',
        'tipo_cobranca_diaria',
        'dias_cobranca',
        'tipo_calculo',
        'data_contratacao',
        'primeiro_vencimento',
        'taxa_abertura',
        'valor_parcela',
        'valor_total',
        'status',
        'observacoes',
    ];

    protected function casts(): array
    {
        return [
            'valor_principal' => 'decimal:2',
            'taxa_juros_mensal' => 'decimal:2',
            'multa_percentual' => 'decimal:2',
            'mora_diaria_percentual' => 'decimal:3',
            'mora_minima' => 'decimal:2',
            'carencia_dias' => 'integer',
            'teto_divida' => 'decimal:2',
            'quantidade_parcelas' => 'integer',
            'dias_cobranca' => 'array',
            'data_contratacao' => 'date:Y-m-d',
            'primeiro_vencimento' => 'date:Y-m-d',
            'taxa_abertura' => 'decimal:2',
            'valor_parcela' => 'decimal:2',
            'valor_total' => 'decimal:2',
        ];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'cliente_id');
    }

    public function parcelas(): HasMany
    {
        return $this->hasMany(EmprestimoParcela::class, 'emprestimo_id')
            ->orderBy('numero');
    }
}