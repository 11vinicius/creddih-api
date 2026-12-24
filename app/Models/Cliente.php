<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Cliente extends Model
{
    use SoftDeletes;

    protected $table = 'clientes';

    protected $fillable = [
        'user_id',
        'status',

        // Dados Pessoais
        'nome_completo',
        'tipo_documento',
        'cpf',
        'empresa_razao_social',
        'cnpj_empresa',
        'inscricao_estadual',
        'cep_empresa',
        'telefone_empresa',
        'email_empresa',
        'endereco_empresa',
        'convenio',

        // Contatos
        'telefone_1_ddi',
        'telefone_1',
        'telefone_1_quem',
        'telefone_2_ddi',
        'telefone_2',
        'telefone_2_quem',
        'telefone_3_ddi',
        'telefone_3',
        'telefone_3_quem',
        'telefone_4_ddi',
        'telefone_4',
        'telefone_4_quem',
        'telefone_5_ddi',
        'telefone_5',
        'telefone_5_quem',

        // Endereço
        'cep',
        'estado',
        'cidade',
        'endereco',

        // Localizações
        'localizacoes',
    ];

    protected $casts = [
        'localizacoes' => 'array',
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