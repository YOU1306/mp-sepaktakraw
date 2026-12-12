<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('verification_codes', function (Blueprint $table) {
            $table->string('code', 6)->nullable()->change();
            $table->string('code_hash')->nullable()->after('code');
            $table->timestamp('consumed_at')->nullable()->after('verified_at');
        });
    }

    public function down(): void
    {
        Schema::table('verification_codes', function (Blueprint $table) {
            $table->dropColumn(['code_hash', 'consumed_at']);
            $table->string('code', 6)->nullable(false)->change();
        });
    }
};
