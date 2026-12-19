<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clientes', function (Blueprint $table) {

            $table->id();

            // =====================================
            // 1. DADOS PESSOAIS
            // =====================================

            $table->string('nome_completo');
            $table->string('email')->nullable();
            $table->string('cpf', 14)->nullable()->unique();
            $table->string('rg', 20)->nullable();
            $table->date('data_emissao_rg')->nullable();
            $table->string('orgao_expedidor')->nullable();

            $table->string('sexo')->nullable();
            $table->string('estado_civil')->nullable();
            $table->date('data_nascimento')->nullable();

            $table->string('telefone_1', 20)->nullable();
            $table->string('telefone_2', 20)->nullable();
            $table->string('telefone_3', 20)->nullable();

            $table->string('cep', 10)->nullable();
            $table->string('endereco')->nullable();
            $table->string('cidade')->nullable();
            $table->char('estado', 2)->nullable();

            $table->string('nome_pai')->nullable();
            $table->string('telefone_pai', 20)->nullable();

            $table->string('nome_mae')->nullable();
            $table->string('telefone_mae', 20)->nullable();

            $table->string('nome_conjuge')->nullable();
            $table->string('telefone_conjuge', 20)->nullable();

            $table->string('endereco_residencial')->nullable();

            $table->string('nome_referencia_1')->nullable();
            $table->string('telefone_referencia_1', 20)->nullable();

            $table->string('nome_referencia_2')->nullable();
            $table->string('telefone_referencia_2', 20)->nullable();

            $table->string('status')->default('ativo');


            // =====================================
            // 2. DOCUMENTAÇÃO
            // =====================================

            $table->string('selfie_cliente')->nullable();
            $table->string('documento_frente')->nullable();
            $table->string('documento_verso')->nullable();
            $table->string('comprovante_endereco')->nullable();
            $table->string('documento_adicional')->nullable();


            // =====================================
            // 3. DADOS PROFISSIONAIS
            // =====================================

            $table->string('profissao')->nullable();

            $table->decimal('renda_mensal', 12, 2)->nullable();
            $table->decimal('renda_extra', 12, 2)->nullable();

            $table->string('tipo_fonte_pagadora')->nullable();
            $table->string('nome_empregador')->nullable();
            $table->string('cnpj_empregador', 18)->nullable();

            $table->string('tempo_servico')->nullable();

            $table->string('endereco_empregador')->nullable();
            $table->string('cidade_empregador')->nullable();
            $table->char('estado_empregador', 2)->nullable();

            $table->text('observacoes_gerais')->nullable();


            // =====================================
            // 4. HISTÓRICO DE CRÉDITO
            // =====================================

            // Nenhum campo específico identificado no vídeo.
            // A estrutura poderá ser adicionada posteriormente.


            // =====================================
            // CONTROLE
            // =====================================

            $table->timestamps();
            $table->softDeletes();

        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clientes');
    }
};