<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Historique des modifications métier (deroulement-5, 11.08 « Collaboration »).
|
| Une ligne par champ modifié d'une entité principale (test, tâche,
| vulnérabilité, mesure) : champ, ancienne et nouvelle valeur, auteur, date.
| Distinct du journal d'audit (identite-6) : celui-ci sert la sécurité, est
| réservé aux administrateurs, tronque les textes et se purge ; l'historique
| est lu par l'équipe du test et vit aussi longtemps que le test (cascade).
| Les valeurs sont du texte lisible, jamais un secret : les champs secrets sont
| masqués à l'écriture (App\History\RecordsChangeHistory).
*/
return new class () extends Migration {
	/**
	 * Crée la table de l'historique des modifications.
	 *
	 * @return void
	 */
	public function up(): void
	{
		Schema::create('change_history', function (Blueprint $table) {
			$table->ulid('id')->primary();
			$table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
			$table->foreignUlid('test_id')->constrained()->cascadeOnDelete();
			// Entité modifiée : type court (« test », « task », « vulnerability »,
			// « remediation ») et identifiant (celui de la vulnérabilité pour une mesure) ;
			// l'historique d'une entité supprimée reste lisible dans celui du test.
			$table->string('subject_type', 32);
			$table->ulid('subject_id');
			$table->string('field', 64);
			$table->text('old_value')->nullable();
			$table->text('new_value')->nullable();
			// Auteur ; un compte supprimé est pseudonymisé (11.06) et garde son historique.
			$table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
			$table->timestamp('created_at')->useCurrent();

			$table->index(['test_id', 'created_at']);
			$table->index(['subject_type', 'subject_id']);
			$table->index('tenant_id');
		});
	}

	/**
	 * Supprime la table de l'historique des modifications.
	 *
	 * @return void
	 */
	public function down(): void
	{
		Schema::dropIfExists('change_history');
	}
};
