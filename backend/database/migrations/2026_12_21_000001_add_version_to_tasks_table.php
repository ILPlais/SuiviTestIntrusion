<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Verrou optimiste des tâches (deroulement-2, 11.08 « Collaboration », 14.01).
|
| `version` augmente à chaque écriture de la tâche (fiche, statut, assignés) :
| un client qui renvoie la version qu'il a chargée est refusé (409) si elle a
| changé. Un entier plutôt que `updated_at`, dont la précision est la seconde.
| `updated_by` nomme l'auteur de la dernière écriture dans l'avertissement.
*/
return new class () extends Migration {
	/**
	 * Ajoute la version et l'auteur de la dernière modification.
	 *
	 * @return void
	 */
	public function up(): void
	{
		Schema::table('tasks', function (Blueprint $table) {
			$table->unsignedInteger('version')->default(1);
			$table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
		});
	}

	/**
	 * Retire la version et l'auteur de la dernière modification.
	 *
	 * @return void
	 */
	public function down(): void
	{
		Schema::table('tasks', function (Blueprint $table) {
			$table->dropConstrainedForeignId('updated_by');
			$table->dropColumn('version');
		});
	}
};
