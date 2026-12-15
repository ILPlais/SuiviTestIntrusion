<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Départ d'un utilisateur (ged-chiffree-9, 11.11, 13.05) : demandes de
| rechiffrement groupées par test.
|
| Au départ d'un détenteur (suppression, incident, désaffectation, retrait de
| l'organisation), le serveur retire ses entrées de trousseau (révocation
| douce) ; pour un test ouvert, il crée une demande qui liste les documents à
| rechiffrer. Le navigateur d'un détenteur traite chaque document (révocation
| forte : nouvelle CEK, nouveau blob) ; la demande s'adresse d'abord au
| propriétaire, puis, après une relance, aux autres détenteurs. Une révocation
| forte manuelle passe par le même mécanisme, ce qui permet de relancer un
| rechiffrement échoué.
*/
return new class () extends Migration {
	/**
	 * Crée les tables des demandes de rechiffrement et de leurs documents.
	 *
	 * @return void
	 */
	public function up(): void
	{
		Schema::create('reencryption_requests', function (Blueprint $table) {
			$table->ulid('id')->primary();
			$table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
			$table->foreignUlid('test_id')->constrained()->cascadeOnDelete();
			// Compte parti (ou dont l'accès est révoqué) ; la ligne pseudonymisée reste.
			$table->foreignId('departed_user_id')->nullable()->constrained('users')->nullOnDelete();
			$table->string('reason', 16);
			$table->string('status', 16);
			$table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
			// Relances : à partir de la première, les autres détenteurs peuvent traiter.
			$table->unsignedInteger('reminders')->default(0);
			$table->timestamp('reminded_at')->nullable();
			$table->timestamp('completed_at')->nullable();
			$table->timestamps();

			$table->index(['test_id', 'status']);
			$table->index('tenant_id');
		});

		Schema::create('reencryption_items', function (Blueprint $table) {
			$table->ulid('id')->primary();
			$table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
			$table->foreignUlid('request_id')->constrained('reencryption_requests')->cascadeOnDelete();
			$table->foreignUlid('document_id')->constrained()->cascadeOnDelete();
			$table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
			$table->timestamp('completed_at')->nullable();
			$table->timestamps();

			$table->unique(['request_id', 'document_id']);
			$table->index(['document_id', 'completed_at']);
			$table->index('tenant_id');
		});
	}

	/**
	 * Supprime les tables.
	 *
	 * @return void
	 */
	public function down(): void
	{
		Schema::dropIfExists('reencryption_items');
		Schema::dropIfExists('reencryption_requests');
	}
};
