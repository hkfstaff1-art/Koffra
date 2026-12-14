<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rôles et espaces personnels (docs/09 §5.8) :
 *  - admin : coffre commun + tous les espaces ;
 *  - collaborator : uniquement son propre espace, chiffré avec SA clé d'espace
 *    (enveloppée pour lui et pour chaque admin, jamais connue du serveur).
 * Les comptes existants deviennent admin : aucune donnée n'est modifiée.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 20)->default('admin')->after('status')->index();
        });

        Schema::table('invitations', function (Blueprint $table) {
            $table->string('role', 20)->default('admin')->after('email');
        });

        Schema::create('spaces', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('owner_id')->unique()->constrained('users')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('space_key_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('space_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 12); // confirmed (AEAD userKey) | sealed (sealed box)
            $table->text('encrypted_key');
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['space_id', 'user_id', 'type']);
        });

        Schema::table('vault_items', function (Blueprint $table) {
            $table->foreignId('space_id')->nullable()->after('category_id')->constrained()->restrictOnDelete();
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->foreignId('space_id')->nullable()->after('uuid')->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('categories', fn (Blueprint $t) => $t->dropConstrainedForeignId('space_id'));
        Schema::table('vault_items', fn (Blueprint $t) => $t->dropConstrainedForeignId('space_id'));
        Schema::dropIfExists('space_key_grants');
        Schema::dropIfExists('spaces');
        Schema::table('invitations', fn (Blueprint $t) => $t->dropColumn('role'));
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('role'));
    }
};
