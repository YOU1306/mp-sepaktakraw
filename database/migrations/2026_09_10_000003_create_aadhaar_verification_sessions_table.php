<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('aadhaar_verification_sessions', function (Blueprint $table) {
            $table->id();
            $table->string('token_hash', 64)->unique();
            $table->string('aadhaar_hash', 64)->index();
            $table->string('aadhaar_last_four', 4);
            $table->string('provider', 50);
            $table->text('provider_transaction_id');
            $table->string('status', 30)->default('otp_sent');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('consent_version', 30);
            $table->timestamp('consented_at');
            $table->string('consent_ip', 45)->nullable();
            $table->text('result_data')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('aadhaar_verification_sessions');
    }
};
