<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('emprestimos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cliente_id')
                ->constrained('clientes')
                ->cascadeOnDelete();

            $table->decimal('valor_principal', 12, 2);
            $table->decimal('taxa_juros_mensal', 6, 2)->default(0);
            $table->unsignedInteger('quantidade_parcelas');
            $table->enum('periodicidade', ['semanal', 'quinzenal', 'mensal', 'diario'])->default('mensal');
            $table->enum('tipo_calculo', ['price', 'simples'])->default('price');

            $table->enum('tipo_cobranca_diaria', [
                'seg_sex',
                'seg_sab',
                'todos_os_dias',
            ])->nullable();
            $table->json('dias_cobranca')->nullable();

            $table->date('data_contratacao');
            $table->date('primeiro_vencimento');
            $table->decimal('taxa_abertura', 12, 2)->default(0);
            $table->decimal('valor_parcela', 12, 2);
            $table->decimal('valor_total', 12, 2);

            $table->enum('status', ['ativo', 'pendente', 'quitado', 'inadimplente'])->default('ativo');
            $table->text('observacoes')->nullable();

            $table->timestamps();

            $table->index(['cliente_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('emprestimos');
    }
};