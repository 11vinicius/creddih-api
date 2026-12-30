<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('whatsapp_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_contact_id')->nullable()->constrained('user_contacts')->nullOnDelete();
            $table->string('label')->nullable();
            $table->string('phone_e164', 20)->nullable()->index();
            $table->string('session_key')->unique();
            $table->string('status', 24)->default('disconnected'); // disconnected|starting|qr|connected
            $table->longText('qr_data_url')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('qr_updated_at')->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_lines');
    }
};