<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('emprestimos', function (Blueprint $table) {
            $table->unsignedInteger('reparcelamentos_count')->default(0)->after('status');
            $table->date('ultimo_reparcelamento_em')->nullable()->after('reparcelamentos_count');
        });
    }

    public function down(): void
    {
        Schema::table('emprestimos', function (Blueprint $table) {
            $table->dropColumn(['reparcelamentos_count', 'ultimo_reparcelamento_em']);
        });
    }
};