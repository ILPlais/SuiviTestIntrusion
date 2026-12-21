<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Phases configurables et tâches d'un test (deroulement-1, 11.08, 14.01).
|
| - `phases` : les cinq phases par défaut se désactivent (`active`), et le chef
|   de projet en ajoute d'autres (code `custom`, nom libre). Le code n'est donc
|   plus unique dans le test : l'unicité porte désormais sur la position, qui
|   donne l'ordre des onglets.
| - `tests.last_task_number` : dernier numéro de tâche attribué (référence
|   T-001), jamais réattribué, comme celui des objectifs.
| - `tasks` : unité de travail d'une phase, avec son statut (six statuts de
|   11.08), le motif d'un blocage ou d'un abandon, son résultat, ses dates
|   prévues et réelles et le temps passé (en minutes).
| - `task_user` : assignés (zéro, un ou plusieurs ; attribution : deroulement-2).
| - `objective_task`, `scope_object_task`, `task_vulnerability` : liens vers les
|   objectifs, les objets du périmètre et les vulnérabilités du même test ; les
|   clés étrangères retirent le lien quand l'un des deux disparaît. Les liens
|   vers les exécutions d'outils viendront avec deroulement-6.
| - `task_status_changes` : historique des statuts, avec le motif ou le
|   commentaire de réouverture.
*/
return new class () extends Migration {
	/**
	 * Rend les phases configurables et crée les tables des tâches.
	 *
	 * @return void
	 */
	public function up(): void
	{
		Schema::table('phases', function (Blueprint $table) {
			// Nom d'une phase ajoutée par le chef de projet ; nul pour une phase par défaut,
			// dont le nom traduit vient de son code.
			$table->string('name', 100)->nullable();
			$table->boolean('active')->default(true);
			// Nouvel index créé avant la suppression de l'ancien : MySQL et MariaDB refusent
			// de retirer le seul index qui couvre la clé étrangère test_id (erreur 1553).
			$table->unique(['test_id', 'position']);
			$table->dropUnique(['test_id', 'code']);
		});

		Schema::table('tests', function (Blueprint $table) {
			$table->unsignedInteger('last_task_number')->default(0);
		});

		Schema::create('tasks', function (Blueprint $table) {
			$table->ulid('id')->primary();
			$table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
			$table->foreignUlid('test_id')->constrained()->cascadeOnDelete();
			$table->foreignUlid('phase_id')->constrained()->cascadeOnDelete();
			// Numéro dans le test (référence T-<numéro sur trois chiffres>), jamais réattribué.
			$table->unsignedInteger('number');
			$table->string('title');
			$table->text('description')->nullable();
			$table->string('status', 16)->default('todo');
			// Motif d'un blocage ou d'un abandon ; vidé à la sortie de ces statuts.
			$table->text('status_reason')->nullable();
			$table->string('result', 16)->nullable();
			$table->dateTime('planned_start')->nullable();
			$table->dateTime('planned_end')->nullable();
			$table->dateTime('actual_start')->nullable();
			$table->dateTime('actual_end')->nullable();
			// Effort total de l'équipe, en minutes (pas la durée calendaire).
			$table->unsignedInteger('time_spent')->nullable();
			$table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
			$table->timestamps();

			$table->unique(['test_id', 'number']);
			$table->index(['test_id', 'phase_id']);
			$table->index('tenant_id');
		});

		Schema::create('task_user', function (Blueprint $table) {
			$table->foreignUlid('task_id')->constrained()->cascadeOnDelete();
			$table->foreignId('user_id')->constrained()->cascadeOnDelete();

			$table->primary(['task_id', 'user_id']);
			$table->index('user_id');
		});

		Schema::create('objective_task', function (Blueprint $table) {
			$table->foreignUlid('objective_id')->constrained()->cascadeOnDelete();
			$table->foreignUlid('task_id')->constrained()->cascadeOnDelete();

			$table->primary(['objective_id', 'task_id']);
			$table->index('task_id');
		});

		Schema::create('scope_object_task', function (Blueprint $table) {
			$table->foreignUlid('scope_object_id')->constrained()->cascadeOnDelete();
			$table->foreignUlid('task_id')->constrained()->cascadeOnDelete();

			$table->primary(['scope_object_id', 'task_id']);
			$table->index('task_id');
		});

		Schema::create('task_vulnerability', function (Blueprint $table) {
			$table->foreignUlid('task_id')->constrained()->cascadeOnDelete();
			$table->foreignUlid('vulnerability_id')->constrained()->cascadeOnDelete();

			$table->primary(['task_id', 'vulnerability_id']);
			$table->index('vulnerability_id');
		});

		Schema::create('task_status_changes', function (Blueprint $table) {
			$table->ulid('id')->primary();
			$table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
			$table->foreignUlid('task_id')->constrained()->cascadeOnDelete();
			$table->string('from_status', 16)->nullable();
			$table->string('to_status', 16);
			$table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
			$table->text('comment')->nullable();
			$table->timestamps();

			$table->index('task_id');
			$table->index('tenant_id');
		});
	}

	/**
	 * Supprime les tables des tâches et rend aux phases leur forme fixe. Les
	 * phases ajoutées par les chefs de projet disparaissent : l'ancienne forme
	 * n'admet qu'une phase par code. Leurs vulnérabilités, qu'il ne faut pas
	 * perdre, passent dans la phase d'exploitation du même test.
	 *
	 * @return void
	 */
	public function down(): void
	{
		Schema::dropIfExists('task_status_changes');
		Schema::dropIfExists('task_vulnerability');
		Schema::dropIfExists('scope_object_task');
		Schema::dropIfExists('objective_task');
		Schema::dropIfExists('task_user');
		Schema::dropIfExists('tasks');

		Schema::table('tests', function (Blueprint $table) {
			$table->dropColumn('last_task_number');
		});

		foreach (DB::table('phases')->where('code', 'custom')->get(['id', 'test_id']) as $phase) {
			$target = DB::table('phases')->where('test_id', $phase->test_id)->where('code', 'exploitation')->value('id');
			DB::table('vulnerabilities')->where('phase_id', $phase->id)->update(['phase_id' => $target]);
		}
		DB::table('phases')->where('code', 'custom')->delete();

		Schema::table('phases', function (Blueprint $table) {
			// Même ordre qu'à l'aller : la clé étrangère test_id garde toujours un index.
			$table->unique(['test_id', 'code']);
			$table->dropUnique(['test_id', 'position']);
			$table->dropColumn(['name', 'active']);
		});
	}
};
