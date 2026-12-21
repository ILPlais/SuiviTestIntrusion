<?php

use App\Models\Tool;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Catalogue d'outils et exécutions d'outils (deroulement-6, 11.08 « Outils »).
|
| - `tools` : catalogue commun à une organisation, pré-rempli (Tool::DEFAULTS)
|   et complété par les testeurs : nom, lien, langages PrismJS par défaut de la
|   commande et de la sortie (nul : texte brut). Pas de version au catalogue.
| - `tests.last_execution_number` : dernier numéro d'exécution attribué
|   (référence X-001), jamais réattribué, comme pour les tâches.
| - `tool_executions` : métadonnées en clair d'une commande et de sa sortie
|   (outil, version, auteur, dates, phase, langages, origine). La commande et
|   la sortie forment un contenu unique, chiffré dans le navigateur et déposé
|   dans la GED (13.01, 13.05), lié à l'exécution (`document_links`, type
|   `tool_execution`) : le serveur ne voit jamais le clair.
| - `task_tool_execution`, `tool_execution_vulnerability`,
|   `scope_object_tool_execution` : liens vers les tâches, les vulnérabilités
|   révélées et les objets du périmètre visés (cibles), du même test.
*/
return new class () extends Migration {
	/**
	 * Crée le catalogue, les exécutions et leurs liens, puis pré-remplit le
	 * catalogue des organisations existantes.
	 *
	 * @return void
	 */
	public function up(): void
	{
		Schema::create('tools', function (Blueprint $table) {
			$table->ulid('id')->primary();
			$table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
			$table->string('name', 100);
			$table->string('url', 2048)->nullable();
			$table->string('command_language', 32)->nullable();
			$table->string('output_language', 32)->nullable();
			$table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
			$table->timestamps();

			$table->unique(['tenant_id', 'name']);
		});

		Schema::table('tests', function (Blueprint $table) {
			$table->unsignedInteger('last_execution_number')->default(0);
		});

		Schema::create('tool_executions', function (Blueprint $table) {
			$table->ulid('id')->primary();
			$table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
			$table->foreignUlid('test_id')->constrained()->cascadeOnDelete();
			// Numéro dans le test (référence X-<numéro sur trois chiffres>), jamais réattribué.
			$table->unsignedInteger('number');
			$table->foreignUlid('tool_id')->constrained()->restrictOnDelete();
			$table->string('tool_version', 100)->nullable();
			$table->foreignUlid('phase_id')->constrained()->restrictOnDelete();
			// Auteur ; un compte supprimé est pseudonymisé (11.06) et garde ses exécutions.
			$table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
			$table->dateTime('started_at');
			$table->dateTime('ended_at')->nullable();
			$table->string('command_language', 32)->nullable();
			$table->string('output_language', 32)->nullable();
			// Origine : `entry` (saisie) ou `import` (format et nom du fichier importé).
			$table->string('origin', 16)->default('entry');
			$table->string('import_format', 32)->nullable();
			$table->string('import_name')->nullable();
			$table->timestamps();

			$table->unique(['test_id', 'number']);
			$table->index(['test_id', 'phase_id']);
			$table->index('tool_id');
			$table->index('tenant_id');
		});

		Schema::create('task_tool_execution', function (Blueprint $table) {
			$table->foreignUlid('task_id')->constrained()->cascadeOnDelete();
			$table->foreignUlid('tool_execution_id')->constrained()->cascadeOnDelete();

			$table->primary(['task_id', 'tool_execution_id']);
			$table->index('tool_execution_id');
		});

		Schema::create('tool_execution_vulnerability', function (Blueprint $table) {
			$table->foreignUlid('tool_execution_id')->constrained()->cascadeOnDelete();
			$table->foreignUlid('vulnerability_id')->constrained()->cascadeOnDelete();

			$table->primary(['tool_execution_id', 'vulnerability_id']);
			$table->index('vulnerability_id');
		});

		Schema::create('scope_object_tool_execution', function (Blueprint $table) {
			$table->foreignUlid('scope_object_id')->constrained()->cascadeOnDelete();
			$table->foreignUlid('tool_execution_id')->constrained()->cascadeOnDelete();

			$table->primary(['scope_object_id', 'tool_execution_id']);
			$table->index('tool_execution_id');
		});

		// Catalogue pré-rempli des organisations existantes ; les suivantes le
		// reçoivent à leur création (Tenant::booted()).
		foreach (DB::table('tenants')->pluck('id') as $tenantId) {
			Tool::seedDefaults((string) $tenantId);
		}
	}

	/**
	 * Supprime les exécutions, leurs liens et le catalogue. Les documents de la
	 * GED qui portaient leur contenu chiffré restent, sans lien vers elles.
	 *
	 * @return void
	 */
	public function down(): void
	{
		DB::table('document_links')->where('linkable_type', 'tool_execution')->delete();
		Schema::dropIfExists('scope_object_tool_execution');
		Schema::dropIfExists('tool_execution_vulnerability');
		Schema::dropIfExists('task_tool_execution');
		Schema::dropIfExists('tool_executions');
		Schema::table('tests', function (Blueprint $table) {
			$table->dropColumn('last_execution_number');
		});
		Schema::dropIfExists('tools');
	}
};
