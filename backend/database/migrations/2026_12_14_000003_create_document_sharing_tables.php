<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Partage piloté par ACL (ged-chiffree-5, 11.11, 13.05) : droits d'accès
| explicites à un document et demandes de partage de CEK.
|
| L'équipe du test accède à tous ses documents ; une ACL ouvre un document à un
| autre compte de l'organisation (client final compris). Accorder une ACL, ou
| affecter un membre à un test qui a déjà des documents, crée une demande de
| partage : un détenteur la confirme dans son navigateur, qui chiffre la CEK
| pour le bénéficiaire (décisions du 2026-12-14). Une demande sans document
| (`document_id` nul) est un partage groupé : tout le test.
*/
return new class () extends Migration {
	/**
	 * Crée les tables des ACL de documents et des demandes de partage.
	 *
	 * @return void
	 */
	public function up(): void
	{
		Schema::create('document_access', function (Blueprint $table) {
			$table->ulid('id')->primary();
			$table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
			$table->foreignUlid('document_id')->constrained()->cascadeOnDelete();
			$table->foreignId('user_id')->constrained()->cascadeOnDelete();
			$table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
			$table->timestamps();

			$table->unique(['document_id', 'user_id']);
			$table->index('user_id');
			$table->index('tenant_id');
		});

		Schema::create('share_requests', function (Blueprint $table) {
			$table->ulid('id')->primary();
			$table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
			$table->foreignUlid('test_id')->constrained()->cascadeOnDelete();
			// Nul : partage groupé de tout le test (membre affecté plus tard).
			$table->foreignUlid('document_id')->nullable()->constrained()->cascadeOnDelete();
			$table->foreignId('beneficiary_id')->constrained('users')->cascadeOnDelete();
			$table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
			$table->string('status', 16);
			$table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
			$table->timestamp('completed_at')->nullable();
			$table->timestamps();

			$table->index(['test_id', 'status']);
			$table->index('beneficiary_id');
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
		Schema::dropIfExists('share_requests');
		Schema::dropIfExists('document_access');
	}
};
