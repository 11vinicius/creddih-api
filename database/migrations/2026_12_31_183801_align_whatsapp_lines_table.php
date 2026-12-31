<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('whatsapp_lines')) {
            return;
        }

        if (!Schema::hasColumn('whatsapp_lines', 'user_id')) {
            Schema::table('whatsapp_lines', function (Blueprint $table) {
                $table->foreignId('user_id')
                    ->nullable()
                    ->after('id')
                    ->constrained('users')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('whatsapp_lines')) {
            return;
        }

        if (Schema::hasColumn('whatsapp_lines', 'user_id')) {
            Schema::table('whatsapp_lines', function (Blueprint $table) {
                $table->dropConstrainedForeignId('user_id');
            });
        }
    }
};