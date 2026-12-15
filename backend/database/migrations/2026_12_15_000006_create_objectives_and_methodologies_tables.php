<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Diagramme réseau, objectifs et méthodologies d'un test (engagement-6, 11.07,
| 11.08, 11.13).
|
| - `tests.network_diagram` : source Mermaid du diagramme du réseau, rendue dans
|   le navigateur seulement (13.04) ; le serveur ne l'interprète jamais.
| - `objectives` : objectifs du test, numérotés O-1, O-2… dans le test ; les
|   tâches s'y lieront (deroulement-1).
| - `test_methodologies` : méthodologies déclarées par le test, choisies dans le
|   catalogue de 11.13 (MethodologyCode) ; nom, version et publication sont
|   recopiés à la sélection, pour que le rapport garde la version suivie même si
|   le catalogue évolue. La correspondance des phases internes avec celles de la
|   méthodologie est un objet JSON { identifiant de phase: libellé }.
*/
return new class () extends Migration {
	/**
	 * Ajoute la source du diagramme et crée les tables des objectifs et des méthodologies.
	 *
	 * @return void
	 */
	public function up(): void
	{
		Schema::table('tests', function (Blueprint $table) {
			// MEDIUMTEXT sous MySQL et MariaDB : 50 000 caractères multioctets dépassent
			// les 65 535 octets d'un TEXT ; text ailleurs (PostgreSQL, SQLite, SQL Server).
			$table->mediumText('network_diagram')->nullable();
			// Dernier numéro d'objectif attribué : un numéro supprimé n'est jamais
			// réattribué, ce que le plus grand numéro restant ne garantirait pas.
			$table->unsignedInteger('last_objective_number')->default(0);
		});

		Schema::create('objectives', function (Blueprint $table) {
			$table->ulid('id')->primary();
			$table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
			$table->foreignUlid('test_id')->constrained()->cascadeOnDelete();
			// Numéro dans le test (référence O-<numéro>), jamais réattribué.
			$table->unsignedInteger('number');
			$table->string('title');
			$table->text('description')->nullable();
			$table->timestamps();

			$table->unique(['test_id', 'number']);
			$table->index('tenant_id');
		});

		Schema::create('test_methodologies', function (Blueprint $table) {
			$table->ulid('id')->primary();
			$table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
			$table->foreignUlid('test_id')->constrained()->cascadeOnDelete();
			$table->string('code', 32);
			$table->string('name');
			$table->string('version', 64)->nullable();
			// Date de publication en texte libre (« décembre 2020 », « 2008-09 »…) :
			// le catalogue ne connaît souvent que le mois ou l'année.
			$table->string('published', 64)->nullable();
			$table->json('phase_mapping')->nullable();
			$table->timestamps();

			$table->index(['test_id', 'code']);
			$table->index('tenant_id');
		});
	}

	/**
	 * Supprime les tables et la colonne du diagramme.
	 *
	 * @return void
	 */
	public function down(): void
	{
		Schema::dropIfExists('test_methodologies');
		Schema::dropIfExists('objectives');

		Schema::table('tests', function (Blueprint $table) {
			$table->dropColumn(['network_diagram', 'last_objective_number']);
		});
	}
};
