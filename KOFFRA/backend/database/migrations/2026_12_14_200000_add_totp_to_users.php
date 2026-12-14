<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Double authentification par application (TOTP, RFC 6238).
 * Le secret est chiffré par APP_KEY ; totp_last_step empêche de rejouer un code déjà utilisé.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('totp_secret')->nullable()->after('encrypted_private_key');
            $table->timestamp('totp_enabled_at')->nullable()->after('totp_secret');
            $table->unsignedBigInteger('totp_last_step')->nullable()->after('totp_enabled_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['totp_secret', 'totp_enabled_at', 'totp_last_step']);
        });
    }
};
