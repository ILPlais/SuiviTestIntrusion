<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Équipe d'un test (engagement-9, 13.05, 14.01) : les chefs de projet et testeurs
| affectés au test. Elle détermine les détenteurs des CEK des contenus chiffrés
| du test (trousseau d'équipe) ; le client final n'en fait jamais partie.
*/
return new class () extends Migration {
	/**
	 * Crée la table des membres d'un test.
	 *
	 * @return void
	 */
	public function up(): void
	{
		Schema::create('test_members', function (Blueprint $table) {
			$table->ulid('id')->primary();
			$table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
			$table->foreignUlid('test_id')->constrained()->cascadeOnDelete();
			// Un compte supprimé est pseudonymisé (11.06) : la ligne ne disparaît qu'avec une purge.
			$table->foreignId('user_id')->constrained()->cascadeOnDelete();
			// Rôle dans le test (TenantRole, sans le client) ; un administrateur auteur y est chef de projet.
			$table->string('role', 32);
			$table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
			$table->timestamps();

			$table->unique(['test_id', 'user_id']);
			$table->index('tenant_id');
			$table->index('user_id');
		});
	}

	/**
	 * Supprime la table.
	 *
	 * @return void
	 */
	public function down(): void
	{
		Schema::dropIfExists('test_members');
	}
};
