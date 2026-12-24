<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('emprestimos', function (Blueprint $table) {
            $table->decimal('multa_percentual', 6, 2)->default(0)->after('taxa_juros_mensal');
            $table->decimal('mora_diaria_percentual', 6, 3)->default(0)->after('multa_percentual');
            $table->decimal('mora_minima', 12, 2)->default(0)->after('mora_diaria_percentual');
            $table->unsignedInteger('carencia_dias')->default(0)->after('mora_minima');
            $table->decimal('teto_divida', 8, 2)->default(0)->after('carencia_dias');
        });
    }

    public function down(): void
    {
        Schema::table('emprestimos', function (Blueprint $table) {
            $table->dropColumn([
                'multa_percentual',
                'mora_diaria_percentual',
                'mora_minima',
                'carencia_dias',
                'teto_divida',
            ]);
        });
    }
};