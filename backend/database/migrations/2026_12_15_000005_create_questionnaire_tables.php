<?php

use App\Engagement\DefaultQuestionnaire;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Questionnaire d'engagement (engagement-3, 11.05).
|
| Catalogue par organisation (décision de Lionel) : rubriques et questions,
| copiées du catalogue initial à la création de l'organisation, puis
| modifiées par son administrateur (ajouter, masquer, réordonner, type de
| réponse, condition d'affichage, rubrique ouverte au client, sous-module
| suggéré). Les réponses d'un test gardent le libellé de la question et de sa
| rubrique au moment de la réponse : modifier ou retirer une question ne
| change pas un questionnaire déjà rempli.
*/
return new class () extends Migration {
	/**
	 * Crée les tables du catalogue et des réponses, puis donne le catalogue
	 * initial aux organisations existantes.
	 *
	 * @return void
	 */
	public function up(): void
	{
		Schema::create('questionnaire_sections', function (Blueprint $table) {
			$table->id();
			$table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
			$table->string('title');
			// Sous-module du périmètre que la rubrique documente (affichage seulement).
			$table->string('module', 40)->nullable();
			$table->unsignedInteger('position');
			$table->boolean('hidden')->default(false);
			// {"question": id, "in": [valeurs]} ou {"test_type": [types]}.
			$table->json('condition')->nullable();
			$table->timestamps();
			$table->index(['tenant_id', 'position']);
		});

		Schema::create('questionnaire_questions', function (Blueprint $table) {
			$table->id();
			$table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
			$table->foreignId('section_id')->constrained('questionnaire_sections')->cascadeOnDelete();
			$table->text('label');
			$table->text('help')->nullable();
			$table->string('answer_type', 20);
			// [{"value", "label", "suggests"?}] pour les choix.
			$table->json('options')->nullable();
			$table->boolean('client_editable')->default(false);
			$table->json('condition')->nullable();
			$table->string('suggests', 40)->nullable();
			$table->unsignedInteger('position');
			$table->boolean('hidden')->default(false);
			$table->timestamps();
			$table->index(['section_id', 'position']);
		});

		Schema::create('test_answers', function (Blueprint $table) {
			$table->id();
			$table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
			$table->foreignUlid('test_id')->constrained('tests')->cascadeOnDelete();
			// Une question retirée du catalogue laisse sa réponse, avec son libellé.
			$table->foreignId('question_id')->nullable()->constrained('questionnaire_questions')->nullOnDelete();
			$table->string('section_title');
			$table->text('question_label');
			$table->json('value');
			$table->foreignId('answered_by')->nullable()->constrained('users')->nullOnDelete();
			$table->timestamps();
			$table->unique(['test_id', 'question_id']);
		});

		foreach (DB::table('tenants')->pluck('id') as $tenantId) {
			DefaultQuestionnaire::copyTo((string) $tenantId);
		}
	}

	/**
	 * Supprime les réponses puis le catalogue.
	 *
	 * @return void
	 */
	public function down(): void
	{
		Schema::dropIfExists('test_answers');
		Schema::dropIfExists('questionnaire_questions');
		Schema::dropIfExists('questionnaire_sections');
	}
};
