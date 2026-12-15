<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Périmètre applicatif et ressources cloud et SaaS (engagement-7, 11.07, 14.01) :
| deux nouvelles tables de détail des objets du périmètre, et les sous-modules
| activés par test.
|
| - `tests.scope_modules` : sous-modules du périmètre activés en plus du réseau,
|   toujours présent (`applications`, `cloud`) ; null tant qu'aucun ne l'est.
| - `scope_applications` : application web, API ou mobile ; son hébergement est
|   le parent de l'objet (machine ou ressource cloud du même test).
| - `scope_cloud_resources` : compte, abonnement, tenant, cluster, registre,
|   chaîne CI/CD ou service SaaS, avec l'autorisation du fournisseur.
|
| Comme pour les autres détails, aucun `tenant_id` : la ligne ne se lit qu'à
| travers son objet, filtré par organisation. Aucun secret : ceux des comptes de
| test sont chiffrés dans le navigateur et rangés dans la GED (13.01).
*/
return new class () extends Migration {
	/**
	 * Crée les tables de détail et la colonne des sous-modules.
	 *
	 * @return void
	 */
	public function up(): void
	{
		Schema::table('tests', function (Blueprint $table) {
			$table->json('scope_modules')->nullable();
		});

		Schema::create('scope_applications', function (Blueprint $table) {
			$table->foreignUlid('scope_object_id')->primary()->constrained('scope_objects')->cascadeOnDelete();
			// Web, API ou mobile (ApplicationKind).
			$table->string('kind', 16);
			// URL d'une application web ou d'une API, identifiant de paquet d'une
			// application mobile (com.exemple.app) : 2 048 caractères au plus.
			$table->string('locator', 2048);
			$table->string('version')->nullable();
			$table->string('environment', 16)->nullable();
			// Plateformes et versions minimales d'une application mobile, en texte libre.
			$table->string('platforms')->nullable();
			// Documentation fournie : liste de ApplicationDocumentation.
			$table->json('documentation')->nullable();
			$table->text('excluded_functions')->nullable();
			$table->timestamps();
		});

		Schema::create('scope_cloud_resources', function (Blueprint $table) {
			$table->foreignUlid('scope_object_id')->primary()->constrained('scope_objects')->cascadeOnDelete();
			$table->string('provider', 16);
			$table->string('kind', 32);
			// Identifiant chez le fournisseur : numéro de compte, abonnement, projet, tenant…
			$table->string('identifier');
			$table->text('regions')->nullable();
			$table->text('services_included')->nullable();
			$table->text('services_excluded')->nullable();
			// Accès fourni à l'équipe (rôle, compte d'audit), sans secret.
			$table->text('access')->nullable();
			$table->string('authorization_reference')->nullable();
			$table->date('authorization_date')->nullable();
			$table->text('cost_constraints')->nullable();
			$table->timestamps();
		});
	}

	/**
	 * Supprime les tables de détail et la colonne des sous-modules ; les objets
	 * communs des types retirés restent à supprimer à la main.
	 *
	 * @return void
	 */
	public function down(): void
	{
		Schema::dropIfExists('scope_cloud_resources');
		Schema::dropIfExists('scope_applications');
		Schema::table('tests', function (Blueprint $table) {
			$table->dropColumn('scope_modules');
		});
	}
};
