<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Cliente extends Model
{
    use SoftDeletes;

    protected $table = 'clientes';

    protected $fillable = [
        // Dados pessoais
        'user_id',
        'nome_completo',
        'email',
        'cpf',
        'rg',
        'data_emissao_rg',
        'orgao_expedidor',
        'sexo',
        'estado_civil',
        'data_nascimento',
        'telefone_1',
        'telefone_2',
        'telefone_3',
        'cep',
        'endereco',
        'cidade',
        'estado',
        'nome_pai',
        'telefone_pai',
        'nome_mae',
        'telefone_mae',
        'nome_conjuge',
        'telefone_conjuge',
        'endereco_residencial',
        'nome_referencia_1',
        'telefone_referencia_1',
        'nome_referencia_2',
        'telefone_referencia_2',
        'status',

        // Documentação
        'selfie_cliente',
        'documento_frente',
        'documento_verso',
        'comprovante_endereco',
        'documento_adicional',

        // Dados profissionais
        'profissao',
        'renda_mensal',
        'renda_extra',
        'tipo_fonte_pagadora',
        'nome_empregador',
        'cnpj_empregador',
        'tempo_servico',
        'endereco_empregador',
        'cidade_empregador',
        'estado_empregador',
        'observacoes_gerais',
    ];

    protected $casts = [
        'data_nascimento' => 'date',
        'data_emissao_rg' => 'date',
        'renda_mensal' => 'decimal:2',
        'renda_extra' => 'decimal:2',
    ];

    public function emprestimos(): HasMany
    {
        return $this->hasMany(Emprestimo::class, 'cliente_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

}