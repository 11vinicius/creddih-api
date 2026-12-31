<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_dispatch_logs', function (Blueprint $table) {
            $table->id();

            $table->foreignId('automation_id')
                ->nullable()
                ->constrained('whatsapp_automations')
                ->nullOnDelete();

            $table->foreignId('installment_id')
                ->constrained('emprestimo_parcelas')
                ->cascadeOnDelete();

            $table->string('session_key', 120)->index();
            $table->string('category', 20); // DUE_TODAY | OVERDUE
            $table->string('idempotency_key', 120)->unique();
            $table->text('rendered_message')->nullable();
            $table->string('status', 20)->default('PENDING'); // PENDING | WAITING_SESSION | SENT | FAILED
            $table->timestamp('scheduled_for')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['session_key', 'status', 'scheduled_for']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_dispatch_logs');
    }
};