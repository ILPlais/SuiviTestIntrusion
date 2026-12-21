<?php

use App\Http\Controllers\Api\ApiDocumentationController;
use App\Http\Controllers\Api\V1\ActivationController;
use App\Http\Controllers\Api\V1\AuditEventController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ChangeHistoryController;
use App\Http\Controllers\Api\V1\CompanyProfileController;
use App\Http\Controllers\Api\V1\CspReportController;
use App\Http\Controllers\Api\V1\DepartureController;
use App\Http\Controllers\Api\V1\DocumentController;
use App\Http\Controllers\Api\V1\DocumentMetadataController;
use App\Http\Controllers\Api\V1\DocumentRevocationController;
use App\Http\Controllers\Api\V1\DocumentShareController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\InstanceController;
use App\Http\Controllers\Api\V1\InvitationController;
use App\Http\Controllers\Api\V1\NetworkDiagramController;
use App\Http\Controllers\Api\V1\ObjectiveController;
use App\Http\Controllers\Api\V1\PasswordResetController;
use App\Http\Controllers\Api\V1\PenetrationTestController;
use App\Http\Controllers\Api\V1\PhaseController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\QuestionnaireCatalogController;
use App\Http\Controllers\Api\V1\ReencryptionController;
use App\Http\Controllers\Api\V1\RemediationController;
use App\Http\Controllers\Api\V1\ScopeModuleController;
use App\Http\Controllers\Api\V1\ScopeObjectController;
use App\Http\Controllers\Api\V1\TaskController;
use App\Http\Controllers\Api\V1\TeamCommentController;
use App\Http\Controllers\Api\V1\TenantController;
use App\Http\Controllers\Api\V1\TestMemberController;
use App\Http\Controllers\Api\V1\TestMethodologyController;
use App\Http\Controllers\Api\V1\TestQuestionnaireController;
use App\Http\Controllers\Api\V1\TestRiskController;
use App\Http\Controllers\Api\V1\ToolExecutionController;
use App\Http\Controllers\Api\V1\TwoFactorController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\VaultController;
use App\Http\Controllers\Api\V1\VulnerabilityController;
use Illuminate\Support\Facades\Route;

/*
| API REST versionnée : toutes les routes sont sous /api/v1/ (11.03), avec la
| classe de débit Standard ; la connexion et l'activation suivent la classe Auth.
*/
Route::prefix('v1')->name('v1.')->middleware('throttle:standard')->group(function () {
	Route::get('health', HealthController::class)->name('health');
	Route::get('instance', InstanceController::class)->name('instance');
	// Rapports de violation CSP (13.04) : publics, limités en débit et en taille.
	Route::post('csp-reports', CspReportController::class)->name('csp-reports');

	// Authentification des comptes locaux (identite-1, 13.03) : publique, limitée par adresse IP.
	Route::prefix('auth')->name('auth.')->middleware('throttle:auth')->group(function () {
		Route::post('login', [AuthController::class, 'login'])->name('login');
		Route::post('two-factor', [AuthController::class, 'twoFactorChallenge'])->name('two-factor');
		Route::get('activation/{token}', [ActivationController::class, 'show'])->name('activation.show');
		Route::post('activate', [ActivationController::class, 'store'])->name('activate');
		// Mot de passe oublié (identite-7) : lien émis par un administrateur, copie 2 après le second facteur.
		Route::get('password-reset/{token}', [PasswordResetController::class, 'show'])->name('password-reset.show');
		Route::post('password-reset/{token}/open', [PasswordResetController::class, 'open'])->name('password-reset.open');
		Route::post('password-reset', [PasswordResetController::class, 'store'])->name('password-reset.store');
	});

	// Profil, déconnexion et double authentification : accessibles même quand la
	// politique d'instance impose un second facteur pas encore configuré.
	// « active » ferme la session d'un compte désactivé ou supprimé (identite-7).
	Route::middleware(['auth:sanctum', 'active'])->group(function () {
		Route::get('user', [AuthController::class, 'me'])->name('user');
		Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

		Route::prefix('user/two-factor')->name('user.two-factor.')->group(function () {
			Route::post('', [TwoFactorController::class, 'store'])->name('store');
			Route::post('confirm', [TwoFactorController::class, 'confirm'])->name('confirm');
			Route::post('recovery-codes', [TwoFactorController::class, 'regenerateRecoveryCodes'])->name('recovery-codes');
			Route::delete('', [TwoFactorController::class, 'destroy'])->name('destroy');
		});
	});

	// Routes métier : session, politique de double authentification, et filtre
	// par organisation porté par les modèles (identite-5).
	Route::middleware(['auth:sanctum', 'active', 'two-factor'])->group(function () {
		Route::apiResource('tenants', TenantController::class);
		// Tests d'intrusion (engagement-2) ; le statut change par sa route dédiée,
		// qui trace chaque transition.
		Route::apiResource('tests', PenetrationTestController::class);
		Route::post('tests/{test}/status', [PenetrationTestController::class, 'changeStatus'])->name('tests.status');
		// Équipe d'un test (engagement-9) : détenteurs des CEK de ses contenus chiffrés (13.05).
		Route::get('tests/{test}/members', [TestMemberController::class, 'index'])->name('tests.members.index');
		Route::get('tests/{test}/members/candidates', [TestMemberController::class, 'candidates'])->name('tests.members.candidates');
		Route::post('tests/{test}/members', [TestMemberController::class, 'store'])->name('tests.members.store');
		Route::delete('tests/{test}/members/{user}', [TestMemberController::class, 'destroy'])->whereNumber('user')->name('tests.members.destroy');
		// GED chiffrée (ged-chiffree-3) : dépôt par session de téléversement. Ouverture et
		// finalisation en classe Écriture lourde ; les parties, une à la fois, sortent de
		// la classe Standard (64 parties pour 1 Gio) mais restent liées à une session ouverte.
		Route::get('tests/{test}/documents', [DocumentController::class, 'index'])->name('tests.documents.index');
		Route::post('tests/{test}/documents', [DocumentController::class, 'store'])->middleware(['throttle:heavy', 'concurrent:heavy'])->name('tests.documents.store');
		// Refus des contrôles du navigateur, audités (ged-chiffree-7, 13.08).
		Route::post('tests/{test}/documents/rejections', [DocumentController::class, 'reject'])->name('tests.documents.rejections');
		Route::post('documents/{document}/parts/{number}', [DocumentController::class, 'part'])->whereNumber('number')
			->withoutMiddleware('throttle:standard')->middleware('concurrent:heavy')->name('documents.parts');
		Route::post('documents/{document}/complete', [DocumentController::class, 'complete'])->middleware(['throttle:heavy', 'concurrent:heavy'])->name('documents.complete');
		Route::delete('documents/{document}/upload', [DocumentController::class, 'abort'])->name('documents.abort');
		// Lecture (ged-chiffree-4) : fiche et entrée de trousseau, puis blob chiffré.
		Route::get('documents/{document}', [DocumentController::class, 'show'])->name('documents.show');
		Route::get('documents/{document}/blob', [DocumentController::class, 'blob'])->middleware('concurrent:export')->name('documents.blob');
		// Versions et métadonnées en clair (ged-chiffree-8).
		Route::get('documents/{document}/versions', [DocumentController::class, 'versions'])->name('documents.versions.index');
		Route::post('documents/{document}/versions', [DocumentController::class, 'storeVersion'])->middleware(['throttle:heavy', 'concurrent:heavy'])->name('documents.versions.store');
		Route::get('documents/{document}/comments', [DocumentMetadataController::class, 'comments'])->name('documents.comments.index');
		Route::post('documents/{document}/comments', [DocumentMetadataController::class, 'comment'])->name('documents.comments.store');
		Route::delete('document-comments/{comment}', [DocumentMetadataController::class, 'destroyComment'])->name('document-comments.destroy');
		Route::put('documents/{document}/keywords', [DocumentMetadataController::class, 'keywords'])->name('documents.keywords');
		// Partage de CEK piloté par ACL (ged-chiffree-5).
		Route::get('documents/{document}/access', [DocumentShareController::class, 'access'])->name('documents.access.index');
		Route::post('documents/{document}/access', [DocumentShareController::class, 'grant'])->name('documents.access.store');
		Route::get('tests/{test}/share-requests', [DocumentShareController::class, 'pending'])->name('tests.share-requests.index');
		Route::post('share-requests/{shareRequest}/complete', [DocumentShareController::class, 'complete'])->name('share-requests.complete');
		// Révocation douce ou forte (ged-chiffree-6).
		Route::post('documents/{document}/revocations', [DocumentRevocationController::class, 'store'])->middleware(['throttle:heavy', 'concurrent:heavy'])->name('documents.revocations.store');
		// Départ d'un utilisateur (ged-chiffree-9) : rechiffrements, propriété, purge, impact.
		Route::get('tests/{test}/reencryptions', [ReencryptionController::class, 'index'])->name('tests.reencryptions.index');
		Route::post('reencryption-items/{item}/replacement', [ReencryptionController::class, 'replacement'])->middleware(['throttle:heavy', 'concurrent:heavy'])->name('reencryption-items.replacement');
		Route::get('tests/{test}/sole-holder-documents', [DepartureController::class, 'soleHolders'])->name('tests.sole-holder-documents');
		Route::get('tests/{test}/members/{user}/departure-impact', [DepartureController::class, 'memberImpact'])->whereNumber('user')->name('tests.members.departure-impact');
		Route::post('documents/{document}/owner', [DepartureController::class, 'transfer'])->name('documents.owner');
		Route::delete('documents/{document}', [DepartureController::class, 'purge'])->name('documents.purge');
		Route::get('users/{user}/departure-impact', [DepartureController::class, 'userImpact'])->name('users.departure-impact');
		Route::get('tenants/{tenant}/members/{user}/departure-impact', [DepartureController::class, 'tenantMemberImpact'])->name('tenants.members.departure-impact');
		Route::delete('tenants/{tenant}/members/{user}', [DepartureController::class, 'removeTenantMember'])->name('tenants.members.destroy');
		// Questionnaire d'engagement (engagement-3) : catalogue par organisation, réponses par test.
		Route::get('tenants/{tenant}/questionnaire', [QuestionnaireCatalogController::class, 'index'])->name('tenants.questionnaire.index');
		Route::post('tenants/{tenant}/questionnaire/sections', [QuestionnaireCatalogController::class, 'storeSection'])->name('tenants.questionnaire.sections.store');
		Route::patch('questionnaire-sections/{section}', [QuestionnaireCatalogController::class, 'updateSection'])->name('questionnaire-sections.update');
		Route::post('questionnaire-sections/{section}/move', [QuestionnaireCatalogController::class, 'moveSection'])->name('questionnaire-sections.move');
		Route::post('questionnaire-sections/{section}/questions', [QuestionnaireCatalogController::class, 'storeQuestion'])->name('questionnaire-sections.questions.store');
		Route::patch('questionnaire-questions/{question}', [QuestionnaireCatalogController::class, 'updateQuestion'])->name('questionnaire-questions.update');
		Route::post('questionnaire-questions/{question}/move', [QuestionnaireCatalogController::class, 'moveQuestion'])->name('questionnaire-questions.move');
		Route::delete('questionnaire-questions/{question}', [QuestionnaireCatalogController::class, 'destroyQuestion'])->name('questionnaire-questions.destroy');
		Route::get('tests/{test}/questionnaire', [TestQuestionnaireController::class, 'show'])->name('tests.questionnaire.show');
		Route::put('tests/{test}/questionnaire', [TestQuestionnaireController::class, 'save'])->name('tests.questionnaire.save');
		// Périmètre réseau (engagement-4) : liste et création par le test, le reste par l'objet.
		Route::apiResource('tests.scope-objects', ScopeObjectController::class)->shallow();
		Route::put('tests/{test}/scope-modules', [ScopeModuleController::class, 'update'])->name('tests.scope-modules.update');
		// Diagramme du réseau (engagement-6) : source Mermaid, rendue dans le navigateur seulement.
		Route::get('tests/{test}/network-diagram', [NetworkDiagramController::class, 'show'])->name('tests.network-diagram.show');
		Route::put('tests/{test}/network-diagram', [NetworkDiagramController::class, 'update'])->name('tests.network-diagram.update');
		// Objectifs (engagement-6) : même découpage que le périmètre.
		Route::apiResource('tests.objectives', ObjectiveController::class)->shallow();

		// Phases et tâches du déroulement (deroulement-1, 11.08).
		Route::get('tests/{test}/phases', [PhaseController::class, 'index'])->name('tests.phases.index');
		Route::post('tests/{test}/phases', [PhaseController::class, 'store'])->name('tests.phases.store');
		Route::patch('phases/{phase}', [PhaseController::class, 'update'])->name('phases.update');
		Route::apiResource('tests.tasks', TaskController::class)->shallow();
		Route::post('tasks/{task}/status', [TaskController::class, 'changeStatus'])->name('tasks.status');
		// Attribution (deroulement-2) : par le chef de projet, ou prise d'une tâche libre.
		Route::put('tasks/{task}/assignees', [TaskController::class, 'assign'])->name('tasks.assignees');
		Route::post('tasks/{task}/claim', [TaskController::class, 'claim'])->name('tasks.claim');
		Route::get('tests/{test}/unattended-tasks', [TaskController::class, 'unattended'])->name('tests.unattended-tasks');
		// Commentaires d'équipe et mentions (deroulement-4) : un fil par test, tâche,
		// vulnérabilité ou mesure, réservé à l'équipe.
		Route::get('tests/{test}/comments', [TeamCommentController::class, 'testIndex'])->name('tests.comments.index');
		Route::post('tests/{test}/comments', [TeamCommentController::class, 'testStore'])->name('tests.comments.store');
		Route::get('tasks/{task}/comments', [TeamCommentController::class, 'taskIndex'])->name('tasks.comments.index');
		Route::post('tasks/{task}/comments', [TeamCommentController::class, 'taskStore'])->name('tasks.comments.store');
		Route::get('vulnerabilities/{vulnerability}/comments', [TeamCommentController::class, 'vulnerabilityIndex'])->name('vulnerabilities.comments.index');
		Route::post('vulnerabilities/{vulnerability}/comments', [TeamCommentController::class, 'vulnerabilityStore'])->name('vulnerabilities.comments.store');
		Route::get('vulnerabilities/{vulnerability}/remediation/comments', [TeamCommentController::class, 'remediationIndex'])->name('vulnerabilities.remediation.comments.index');
		Route::post('vulnerabilities/{vulnerability}/remediation/comments', [TeamCommentController::class, 'remediationStore'])->name('vulnerabilities.remediation.comments.store');
		Route::delete('team-comments/{teamComment}', [TeamCommentController::class, 'destroy'])->name('team-comments.destroy');
		// Catalogue d'outils et exécutions (deroulement-6) : métadonnées en clair,
		// contenu chiffré dans la GED ; réservés à l'équipe.
		Route::get('tests/{test}/tools', [ToolExecutionController::class, 'tools'])->name('tests.tools.index');
		Route::post('tests/{test}/tools', [ToolExecutionController::class, 'storeTool'])->name('tests.tools.store');
		Route::get('tests/{test}/executions', [ToolExecutionController::class, 'index'])->name('tests.executions.index');
		Route::post('tests/{test}/executions', [ToolExecutionController::class, 'store'])->name('tests.executions.store');
		Route::get('executions/{execution}', [ToolExecutionController::class, 'show'])->name('executions.show');
		Route::put('executions/{execution}', [ToolExecutionController::class, 'update'])->name('executions.update');
		Route::delete('executions/{execution}', [ToolExecutionController::class, 'destroy'])->name('executions.destroy');
		// Import Nmap XML (deroulement-7) : cibles exclues touchées, signalées au chef de projet.
		Route::post('executions/{execution}/excluded-targets', [ToolExecutionController::class, 'reportExcluded'])->name('executions.excluded-targets');
		// Méthodologies (engagement-6, 11.13) : catalogue, puis celles déclarées par le test.
		Route::get('methodologies', [TestMethodologyController::class, 'catalog'])->name('methodologies.index');
		Route::get('tests/{test}/methodologies', [TestMethodologyController::class, 'index'])->name('tests.methodologies.index');
		Route::post('tests/{test}/methodologies', [TestMethodologyController::class, 'store'])->name('tests.methodologies.store');
		Route::patch('test-methodologies/{testMethodology}', [TestMethodologyController::class, 'update'])->name('test-methodologies.update');
		Route::delete('test-methodologies/{testMethodology}', [TestMethodologyController::class, 'destroy'])->name('test-methodologies.destroy');
		// Fiches de vulnérabilité (vulnerabilites-3) : même découpage que le périmètre.
		Route::apiResource('tests.vulnerabilities', VulnerabilityController::class)->shallow();
		// Fiche de remédiation (vulnerabilites-5), créée avec la vulnérabilité : modification seule.
		Route::patch('vulnerabilities/{vulnerability}/remediation', [RemediationController::class, 'update'])->name('vulnerabilities.remediation');
		// Historique des modifications métier (deroulement-5) : lecture par l'équipe.
		Route::get('tests/{test}/history', [ChangeHistoryController::class, 'index'])->name('tests.history.index');
		// Risque global d'un test (resultats-1), calculé à la lecture.
		Route::get('tests/{test}/risk', TestRiskController::class)->name('tests.risk');
		Route::get('company-profile', [CompanyProfileController::class, 'show'])->name('company-profile.show');
		Route::put('company-profile', [CompanyProfileController::class, 'update'])->name('company-profile.update');
		Route::patch('user/profile', [ProfileController::class, 'update'])->name('user.profile');
		// Coffre de clés et changement de mot de passe (ged-chiffree-1) : après
		// l'authentification complète, second facteur compris (13.03).
		Route::get('user/vault', [VaultController::class, 'show'])->name('user.vault');
		Route::put('user/password', [VaultController::class, 'changePassword'])->middleware('throttle:auth')->name('user.password');
		// Journal d'audit (identite-6) : lecture seule, administrateurs d'instance.
		Route::get('audit-events', [AuditEventController::class, 'index'])->name('audit-events.index');
		// Invitations (identite-7) : administrateurs, et chefs de projet pour leurs clients finaux.
		Route::get('invitations', [InvitationController::class, 'index'])->name('invitations.index');
		Route::post('invitations', [InvitationController::class, 'store'])->name('invitations.store');
		Route::post('invitations/{invitation}/resend', [InvitationController::class, 'resend'])->name('invitations.resend');
		Route::delete('invitations/{invitation}', [InvitationController::class, 'destroy'])->name('invitations.destroy');
		// Administration des comptes (identite-7) : administrateurs d'instance.
		Route::get('users', [UserController::class, 'index'])->name('users.index');
		Route::post('users/{user}/deactivate', [UserController::class, 'deactivate'])->name('users.deactivate');
		Route::post('users/{user}/reactivate', [UserController::class, 'reactivate'])->name('users.reactivate');
		Route::post('users/{user}/unlock', [UserController::class, 'unlock'])->name('users.unlock');
		Route::post('users/{user}/password-reset', [UserController::class, 'issuePasswordReset'])->name('users.password-reset');
		Route::delete('users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
	});
});

/*
| Documentation de l'API (socle-6, 11.03) : fichier OpenAPI 3.1 et Swagger UI,
| réservés aux administrateurs d'instance (Gate view-api-documentation).
*/
Route::middleware(['auth:sanctum', 'active', 'two-factor', 'throttle:standard'])->group(function () {
	Route::get('openapi.json', [ApiDocumentationController::class, 'specification'])->name('api.openapi');
	Route::get('documentation', [ApiDocumentationController::class, 'ui'])->name('api.documentation');
});
