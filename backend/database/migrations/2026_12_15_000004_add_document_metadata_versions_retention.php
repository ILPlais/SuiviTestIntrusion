<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Métadonnées, versions et rétention de la GED (ged-chiffree-8, 11.11) :
|
| - commentaires et mots-clés en clair (décision du 2026-12-15), comme le nom
|   et le type, recherchables côté serveur ; ils portent sur le document dans
|   toutes ses versions (identifiant de la première version) ;
| - versions : une nouvelle version est un nouveau dépôt chiffré, rattaché à
|   la première (`root_id`) ; la précédente est marquée remplacée
|   (`superseded_at`) et reste lisible dans l'historique ;
| - rétention : durée en mois par organisation (24 par défaut), comptée depuis
|   la fin prévue du test, à défaut depuis son passage en Terminé (`done_at`).
*/
return new class () extends Migration {
	/**
	 * Crée les commentaires et les mots-clés, ajoute versions et rétention.
	 *
	 * @return void
	 */
	public function up(): void
	{
		Schema::table('documents', function (Blueprint $table) {
			$table->foreignUlid('root_id')->nullable()->after('replaces_id')->constrained('documents')->cascadeOnDelete();
			$table->unsignedInteger('version')->default(1)->after('root_id');
			$table->timestamp('superseded_at')->nullable()->after('version');
			$table->index(['test_id', 'superseded_at']);
		});

		Schema::create('document_comments', function (Blueprint $table) {
			$table->ulid('id')->primary();
			$table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
			// Première version du document : le commentaire vaut pour toutes.
			$table->foreignUlid('document_id')->constrained()->cascadeOnDelete();
			$table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
			$table->text('body');
			$table->timestamps();
			$table->index(['document_id', 'created_at']);
		});

		Schema::create('document_keywords', function (Blueprint $table) {
			$table->id();
			$table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
			$table->foreignUlid('document_id')->constrained()->cascadeOnDelete();
			$table->string('keyword', 40);
			$table->timestamps();
			$table->unique(['document_id', 'keyword']);
			$table->index('keyword');
		});

		Schema::table('tenants', function (Blueprint $table) {
			$table->unsignedSmallInteger('retention_months')->default(24);
		});

		Schema::table('tests', function (Blueprint $table) {
			$table->timestamp('done_at')->nullable();
		});
	}

	/**
	 * Retire les métadonnées, les versions et la rétention.
	 *
	 * @return void
	 */
	public function down(): void
	{
		Schema::table('tests', function (Blueprint $table) {
			$table->dropColumn('done_at');
		});
		Schema::table('tenants', function (Blueprint $table) {
			$table->dropColumn('retention_months');
		});
		Schema::dropIfExists('document_keywords');
		Schema::dropIfExists('document_comments');
		Schema::table('documents', function (Blueprint $table) {
			$table->dropIndex(['test_id', 'superseded_at']);
			$table->dropConstrainedForeignId('root_id');
			$table->dropColumn(['version', 'superseded_at']);
		});
	}
};
