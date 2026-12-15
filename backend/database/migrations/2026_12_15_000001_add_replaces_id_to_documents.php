<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Révocation forte (ged-chiffree-6, 11.11) : le navigateur d'un détenteur
| rechiffre le document avec une nouvelle CEK et le redépose par une session
| de téléversement de remplacement. `replaces_id` relie cette session au
| document remplacé : à la finalisation, le nouveau blob et le nouveau
| trousseau prennent la place des anciens, sous le même identifiant.
*/
return new class () extends Migration {
	/**
	 * Ajoute le lien vers le document remplacé.
	 *
	 * @return void
	 */
	public function up(): void
	{
		Schema::table('documents', function (Blueprint $table) {
			$table->foreignUlid('replaces_id')->nullable()->after('status')->constrained('documents')->cascadeOnDelete();
		});
	}

	/**
	 * Retire le lien.
	 *
	 * @return void
	 */
	public function down(): void
	{
		Schema::table('documents', function (Blueprint $table) {
			$table->dropConstrainedForeignId('replaces_id');
		});
	}
};
