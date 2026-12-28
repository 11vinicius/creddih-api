<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('clientes');

        Schema::create('clientes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status')->default('ativo');

            // Dados Pessoais
            $table->string('nome_completo');
            $table->string('tipo_documento', 20)->default('CPF');
            $table->string('cpf', 11);
            $table->string('empresa_razao_social')->nullable();
            $table->string('cnpj_empresa', 14)->nullable();
            $table->string('inscricao_estadual', 30)->nullable();
            $table->string('cep_empresa', 8)->nullable();
            $table->string('telefone_empresa', 20)->nullable();
            $table->string('email_empresa')->nullable();
            $table->string('endereco_empresa')->nullable();
            $table->string('convenio')->nullable();

            // Contatos (Telefone 1..5 com DDI e identificação)
            $table->string('telefone_1_ddi', 10)->default('+55');
            $table->string('telefone_1', 20);
            $table->string('telefone_1_quem', 120)->nullable();

            $table->string('telefone_2_ddi', 10)->default('+55');
            $table->string('telefone_2', 20);
            $table->string('telefone_2_quem', 120)->nullable();

            $table->string('telefone_3_ddi', 10)->default('+55');
            $table->string('telefone_3', 20);
            $table->string('telefone_3_quem', 120)->nullable();

            $table->string('telefone_4_ddi', 10)->nullable()->default('+55');
            $table->string('telefone_4', 20)->nullable();
            $table->string('telefone_4_quem', 120)->nullable();

            $table->string('telefone_5_ddi', 10)->nullable()->default('+55');
            $table->string('telefone_5', 20)->nullable();
            $table->string('telefone_5_quem', 120)->nullable();

            // Endereço
            $table->string('cep', 8)->nullable();
            $table->char('estado', 2)->nullable();
            $table->string('cidade', 120)->nullable();
            $table->string('endereco')->nullable();

            // Localizações (3 obrigatórias, até 5) -> [{"nome": "...", "link_maps": "..."}]
            $table->json('localizacoes');

            // Documentos / Imagens (caminhos no storage)
            $table->string('comprovante_residencia_path')->nullable();
            $table->string('selfie_path')->nullable();
            $table->string('rg_frente_path')->nullable();
            $table->string('rg_verso_path')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->unique(['user_id', 'cpf']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clientes');
    }
};