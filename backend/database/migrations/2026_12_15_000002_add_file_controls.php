<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Contrôle des fichiers de la GED (ged-chiffree-7, 13.08) : une organisation
| peut accepter les exécutables et les charges, refusés par défaut ; un
| document ainsi accepté porte l'étiquette « Contenu potentiellement
| malveillant ».
*/
return new class () extends Migration {
	/**
	 * Ajoute le paramètre de l'organisation et l'étiquette du document.
	 *
	 * @return void
	 */
	public function up(): void
	{
		Schema::table('tenants', function (Blueprint $table) {
			$table->boolean('allow_executables')->default(false);
		});
		Schema::table('documents', function (Blueprint $table) {
			$table->boolean('potentially_malicious')->default(false);
		});
	}

	/**
	 * Retire le paramètre et l'étiquette.
	 *
	 * @return void
	 */
	public function down(): void
	{
		Schema::table('documents', function (Blueprint $table) {
			$table->dropColumn('potentially_malicious');
		});
		Schema::table('tenants', function (Blueprint $table) {
			$table->dropColumn('allow_executables');
		});
	}
};
