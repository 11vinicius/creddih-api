<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_automations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('whatsapp_line_id')->constrained('whatsapp_lines')->cascadeOnDelete();

            // detailed | summary | summary_2 | pix_key
            $table->string('template_key', 40)->default('detailed');

            $table->boolean('include_overdue')->default(true);
            $table->boolean('include_due_today')->default(true);

            $table->time('start_time')->default('08:00:00');
            $table->string('timezone', 60)->default('America/Cuiaba');

            $table->unsignedInteger('delay_min_sec')->default(15);
            $table->unsignedInteger('delay_max_sec')->default(45);

            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index(['active', 'start_time']);
            $table->index('whatsapp_line_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_automations');
    }
};