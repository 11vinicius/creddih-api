<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('emprestimo_parcelas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('emprestimo_id')
                ->constrained('emprestimos')
                ->cascadeOnDelete();

            $table->unsignedInteger('numero');
            $table->date('vencimento');
            $table->decimal('valor', 12, 2);
            $table->decimal('valor_pago', 12, 2)->default(0);
            $table->decimal('desconto', 12, 2)->default(0);
            $table->date('data_pagamento')->nullable();
            $table->enum('status', ['pendente', 'pago', 'atrasado', 'parcial'])->default('pendente');

            $table->foreignId('baixado_por')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();

            $table->unique(['emprestimo_id', 'numero']);
            $table->index(['vencimento', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('emprestimo_parcelas');
    }
};