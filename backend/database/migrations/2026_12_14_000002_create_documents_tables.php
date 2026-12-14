<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| GED chiffrée (ged-chiffree-3, 11.11, 13.01, 13.05, 14.01) : documents, liens
| vers les objets métier et trousseaux.
|
| Le serveur ne voit jamais le clair : il garde le blob chiffré hors base (disque
| « ged »), ses métadonnées et une entrée de trousseau (PKESK v6 détaché, en
| Base64) par détenteur. Un document naît « uploading » (session de
| téléversement par parties) et ne devient visible qu'à l'état « ready », une
| fois la taille et le hash SHA-256 du ciphertext vérifiés et le trousseau
| d'équipe enregistré.
*/
return new class () extends Migration {
	/**
	 * Crée les tables des documents, de leurs liens et de leurs trousseaux.
	 *
	 * @return void
	 */
	public function up(): void
	{
		Schema::create('documents', function (Blueprint $table) {
			$table->ulid('id')->primary();
			$table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
			$table->foreignUlid('test_id')->constrained()->cascadeOnDelete();
			// Propriétaire (11.11) : l'auteur à la création ; transférable plus tard.
			$table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
			$table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
			// Métadonnées en clair (11.11) : nom d'origine et type déclaré.
			$table->string('name');
			$table->string('mime', 255);
			$table->unsignedBigInteger('plain_size');
			// Taille et SHA-256 (hexadécimal) du blob : connus du navigateur à la fin du
			// chiffrement, transmis et vérifiés à la finalisation (null avant).
			$table->unsignedBigInteger('cipher_size')->nullable();
			$table->char('cipher_hash', 64)->nullable();
			$table->string('schema_crypto', 64);
			// {tenant}/{test}/{yyyy}/{mm}/{id}.bin : aucun nom d'origine dans le chemin (11.11).
			$table->string('storage_path');
			$table->string('status', 16);
			$table->unsignedBigInteger('received_size')->default(0);
			$table->unsignedInteger('parts_received')->default(0);
			$table->timestamps();

			$table->index(['test_id', 'status']);
			$table->index(['status', 'created_at']);
			$table->index('tenant_id');
		});

		Schema::create('document_links', function (Blueprint $table) {
			$table->ulid('id')->primary();
			$table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
			$table->foreignUlid('document_id')->constrained()->cascadeOnDelete();
			// Lien polymorphe (14.01) : test, phase ou vulnérabilité en V1 ; objectifs,
			// mesures et contre-mesures quand ils existeront.
			$table->string('linkable_type', 32);
			$table->ulid('linkable_id');
			$table->timestamps();

			$table->unique(['document_id', 'linkable_type', 'linkable_id']);
			$table->index(['linkable_type', 'linkable_id']);
			$table->index('tenant_id');
		});

		Schema::create('keyring_entries', function (Blueprint $table) {
			$table->ulid('id')->primary();
			$table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
			$table->foreignUlid('document_id')->constrained()->cascadeOnDelete();
			$table->foreignId('user_id')->constrained()->cascadeOnDelete();
			// PKESK v6 détaché (111 octets), en Base64 : octets opaques pour le serveur.
			$table->text('pkesk');
			$table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
			$table->timestamps();

			$table->unique(['document_id', 'user_id']);
			$table->index('user_id');
			$table->index('tenant_id');
		});
	}

	/**
	 * Supprime les tables, dépendances d'abord.
	 *
	 * @return void
	 */
	public function down(): void
	{
		Schema::dropIfExists('keyring_entries');
		Schema::dropIfExists('document_links');
		Schema::dropIfExists('documents');
	}
};
