<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Commentaires d'équipe et mentions (deroulement-4, 11.08 « Collaboration »).
|
| - `team_comments` : fil de discussion sur un test, une tâche, une
|   vulnérabilité ou une mesure (fiche de remédiation). Distincts des
|   commentaires de la GED, attachés à un fichier (`document_comments`). Le
|   sujet est désigné par des clés étrangères explicites plutôt que par un lien
|   polymorphe : la suppression d'une tâche, d'une vulnérabilité ou d'une mesure
|   emporte son fil (cascade), ce qu'un lien polymorphe ne garantit pas. Un
|   commentaire du test lui-même n'a que `test_id` ; un commentaire d'une mesure
|   porte aussi sa vulnérabilité. Le texte est en clair : il ne contient aucun
|   secret (11.08), comme la description d'une tâche.
| - `team_comment_mentions` : membres de l'équipe du test mentionnés par un
|   commentaire, base des notifications (exploitation-1).
*/
return new class () extends Migration {
	/**
	 * Crée les tables des commentaires d'équipe et de leurs mentions.
	 *
	 * @return void
	 */
	public function up(): void
	{
		Schema::create('team_comments', function (Blueprint $table) {
			$table->ulid('id')->primary();
			$table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
			$table->foreignUlid('test_id')->constrained()->cascadeOnDelete();
			$table->foreignUlid('task_id')->nullable()->constrained()->cascadeOnDelete();
			$table->foreignUlid('vulnerability_id')->nullable()->constrained()->cascadeOnDelete();
			$table->foreignUlid('remediation_id')->nullable()->constrained()->cascadeOnDelete();
			// Auteur ; un compte supprimé est pseudonymisé (11.06) et garde ses commentaires.
			$table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
			$table->text('body');
			$table->timestamps();

			$table->index(['test_id', 'created_at']);
			$table->index('task_id');
			$table->index('vulnerability_id');
			$table->index('remediation_id');
			$table->index('tenant_id');
		});

		Schema::create('team_comment_mentions', function (Blueprint $table) {
			$table->foreignUlid('team_comment_id')->constrained()->cascadeOnDelete();
			$table->foreignId('user_id')->constrained()->cascadeOnDelete();

			$table->primary(['team_comment_id', 'user_id']);
			$table->index('user_id');
		});
	}

	/**
	 * Supprime les tables des commentaires d'équipe.
	 *
	 * @return void
	 */
	public function down(): void
	{
		Schema::dropIfExists('team_comment_mentions');
		Schema::dropIfExists('team_comments');
	}
};
