<?php

namespace Tests\Feature\Engagement;

use App\Enums\TenantRole;
use App\Models\PenetrationTest;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Périmètre applicatif et ressources cloud et SaaS (engagement-7, 11.07, 14.01) :
 * sous-modules activés par test par le chef de projet, applications web, API et
 * mobiles avec leur hébergement et leurs comptes, ressources cloud avec
 * l'autorisation du fournisseur, alerte des autorisations manquantes.
 */
class ScopeApplicationsCloudTest extends TestCase
{
	use RefreshDatabase;

	/**
	 * Organisation cliente du test.
	 *
	 * @var Tenant
	 */
	private Tenant $client;

	/**
	 * Test d'intrusion de l'organisation cliente.
	 *
	 * @var PenetrationTest
	 */
	private PenetrationTest $test;

	/**
	 * Chef de projet de l'organisation.
	 *
	 * @var User
	 */
	private User $manager;

	/**
	 * Testeur de l'organisation.
	 *
	 * @var User
	 */
	private User $tester;

	/**
	 * Crée l'organisation, un chef de projet, un testeur et un test.
	 *
	 * @return void
	 */
	protected function setUp(): void
	{
		parent::setUp();

		$this->client = Tenant::factory()->create(['name' => 'Alpha']);
		$this->manager = $this->member(TenantRole::ProjectManager);
		$this->tester = $this->member(TenantRole::Tester);
		$this->test = PenetrationTest::withoutTenantRestriction(fn () => PenetrationTest::factory()->create(['tenant_id' => $this->client->id]));
	}

	/**
	 * Crée un membre de l'organisation cliente avec un rôle.
	 *
	 * @param TenantRole $role Rôle dans l'organisation.
	 * @return User
	 */
	private function member(TenantRole $role): User
	{
		$user = User::factory()->create();
		$user->tenants()->attach($this->client->id, ['role' => $role->value]);

		return $user;
	}

	/**
	 * Active des sous-modules au nom du chef de projet.
	 *
	 * @param list<string> $modules Sous-modules à activer.
	 * @return void
	 */
	private function activate(array $modules): void
	{
		Sanctum::actingAs($this->manager);
		$this->putJson("/api/v1/tests/{$this->test->id}/scope-modules", ['modules' => $modules])->assertOk();
	}

	/**
	 * Déclare un objet du périmètre et renvoie son identifiant.
	 *
	 * @param array<string, mixed> $fields Type et champs de l'objet.
	 * @return string
	 */
	private function declare(array $fields): string
	{
		return (string) $this->postJson("/api/v1/tests/{$this->test->id}/scope-objects", $fields)->assertCreated()->json('data.id');
	}

	/**
	 * Le chef de projet active les sous-modules ; un testeur ou le client ne le
	 * peuvent pas ; les sous-modules de la V2 et les doublons sont refusés.
	 *
	 * @return void
	 */
	public function test_the_project_manager_activates_the_scope_modules(): void
	{
		Sanctum::actingAs($this->manager);
		// Hors de l'équipe du test : pas de dépôt dans la GED, donc pas de secret.
		$this->getJson("/api/v1/tests/{$this->test->id}")
			->assertOk()
			->assertJsonPath('data.scope_modules', [])
			->assertJsonPath('data.can_upload_documents', false);

		$this->putJson("/api/v1/tests/{$this->test->id}/scope-modules", ['modules' => ['cloud', 'applications']])
			->assertOk()
			->assertJsonPath('data.modules', ['applications', 'cloud']);
		$this->getJson("/api/v1/tests/{$this->test->id}")->assertJsonPath('data.scope_modules', ['applications', 'cloud']);

		foreach ([['radio'], ['cloud', 'cloud'], 'cloud'] as $invalid) {
			$this->putJson("/api/v1/tests/{$this->test->id}/scope-modules", ['modules' => $invalid])
				->assertUnprocessable();
		}

		foreach ([$this->tester, $this->member(TenantRole::Client)] as $user) {
			Sanctum::actingAs($user);
			$this->putJson("/api/v1/tests/{$this->test->id}/scope-modules", ['modules' => []])->assertForbidden();
		}
	}

	/**
	 * Une application ou une ressource cloud ne se déclare que si son
	 * sous-module est actif.
	 *
	 * @return void
	 */
	public function test_applications_and_cloud_resources_require_their_module(): void
	{
		Sanctum::actingAs($this->tester);
		$this->postJson("/api/v1/tests/{$this->test->id}/scope-objects", ['type' => 'application', 'kind' => 'web', 'locator' => 'https://app.example.org'])
			->assertUnprocessable()->assertJsonValidationErrors('type', 'details');
		$this->postJson("/api/v1/tests/{$this->test->id}/scope-objects", ['type' => 'cloud_resource', 'provider' => 'aws', 'kind' => 'account', 'identifier' => '123456789012'])
			->assertUnprocessable()->assertJsonValidationErrors('type', 'details');

		$this->activate(['applications']);
		Sanctum::actingAs($this->tester);
		$this->declare(['type' => 'application', 'kind' => 'web', 'locator' => 'https://app.example.org']);
		$this->postJson("/api/v1/tests/{$this->test->id}/scope-objects", ['type' => 'cloud_resource', 'provider' => 'aws', 'kind' => 'account', 'identifier' => '123456789012'])
			->assertUnprocessable()->assertJsonValidationErrors('type', 'details');
	}

	/**
	 * Une application porte URL ou paquet, version, environnement, plateformes,
	 * documentation et fonctions exclues ; son libellé reprend l'URL ; ses champs
	 * sont validés.
	 *
	 * @return void
	 */
	public function test_a_tester_declares_an_application(): void
	{
		$this->activate(['applications']);
		Sanctum::actingAs($this->tester);

		$this->postJson("/api/v1/tests/{$this->test->id}/scope-objects", [
			'type' => 'application',
			'kind' => 'mobile',
			'locator' => 'org.example.banque',
			'version' => '4.2.0',
			'environment' => 'staging',
			'platforms' => 'Android 10+, iOS 16+',
			'documentation' => ['openapi', 'source_code'],
			'excluded_functions' => 'Virements réels',
		])
			->assertCreated()
			->assertJsonPath('data.type', 'application')
			->assertJsonPath('data.label', 'org.example.banque')
			->assertJsonPath('data.application.kind', 'mobile')
			->assertJsonPath('data.application.environment', 'staging')
			->assertJsonPath('data.application.documentation', ['openapi', 'source_code'])
			->assertJsonPath('data.application.excluded_functions', 'Virements réels');

		// URL longue (2048 caractères admis) : le libellé déduit s'arrête à 255.
		$long = 'https://app.example.org/?q='.str_repeat('a', 300);
		$this->postJson("/api/v1/tests/{$this->test->id}/scope-objects", ['type' => 'application', 'kind' => 'web', 'locator' => $long])
			->assertCreated()
			->assertJsonPath('data.label', mb_substr($long, 0, 255))
			->assertJsonPath('data.application.locator', $long);

		foreach ([
			['kind' => 'desktop'],
			['locator' => ''],
			['environment' => 'dev'],
			['documentation' => ['wiki']],
			['documentation' => ['openapi', 'openapi']],
		] as $invalid) {
			$this->postJson("/api/v1/tests/{$this->test->id}/scope-objects", array_merge(['type' => 'application', 'kind' => 'web', 'locator' => 'https://x.example.org'], $invalid))
				->assertUnprocessable();
		}
	}

	/**
	 * Une ressource cloud porte fournisseur, type, identifiant, régions,
	 * services, accès, autorisation et contraintes de coût ; l'alerte de la fiche
	 * du test liste les ressources incluses sans autorisation complète.
	 *
	 * @return void
	 */
	public function test_cloud_resources_trace_the_provider_authorization(): void
	{
		$this->activate(['cloud']);
		Sanctum::actingAs($this->tester);

		$authorized = $this->postJson("/api/v1/tests/{$this->test->id}/scope-objects", [
			'type' => 'cloud_resource',
			'provider' => 'azure',
			'kind' => 'account',
			'identifier' => 'abonnement-prod',
			'regions' => 'France Central',
			'services_included' => 'App Service, Key Vault',
			'services_excluded' => 'Entra ID',
			'access' => 'Rôle Reader',
			'authorization_reference' => 'AZ-2026-118',
			'authorization_date' => '2026-12-01',
			'cost_constraints' => 'Pas de montée en charge',
		])
			->assertCreated()
			->assertJsonPath('data.label', 'abonnement-prod')
			->assertJsonPath('data.cloud_resource.provider', 'azure')
			->assertJsonPath('data.cloud_resource.authorization_date', '2026-12-01')
			->json('data.id');
		$missing = $this->declare(['type' => 'cloud_resource', 'provider' => 'saas', 'kind' => 'saas_service', 'identifier' => 'crm.example.com', 'authorization_reference' => 'Sans date']);
		$this->declare(['type' => 'cloud_resource', 'provider' => 'gcp', 'kind' => 'kubernetes_cluster', 'identifier' => 'gke-exclu', 'included' => false]);

		$this->getJson("/api/v1/tests/{$this->test->id}")
			->assertOk()
			->assertJsonPath('data.missing_authorizations', [['id' => $missing, 'label' => 'crm.example.com']]);

		$this->patchJson("/api/v1/scope-objects/{$missing}", ['authorization_date' => '2026-12-10'])->assertOk();
		$this->getJson("/api/v1/tests/{$this->test->id}")->assertJsonPath('data.missing_authorizations', []);

		$this->patchJson("/api/v1/scope-objects/{$authorized}", ['authorization_date' => '01/12/2026'])->assertUnprocessable();
		$this->patchJson("/api/v1/scope-objects/{$authorized}", ['parent_id' => $missing])->assertUnprocessable();
		$this->postJson("/api/v1/tests/{$this->test->id}/scope-objects", ['type' => 'cloud_resource', 'provider' => 'ovh', 'kind' => 'account', 'identifier' => 'x'])
			->assertUnprocessable()->assertJsonValidationErrors('provider', 'details');
	}

	/**
	 * Une application est hébergée par une machine ou une ressource cloud ; ses
	 * comptes de test s'y rattachent ; supprimer l'hébergement ou l'application
	 * détache ce qui en dépendait.
	 *
	 * @return void
	 */
	public function test_applications_link_their_hosting_and_their_accounts(): void
	{
		$this->activate(['applications', 'cloud']);
		Sanctum::actingAs($this->tester);
		$host = $this->declare(['type' => 'host', 'address' => '203.0.113.10']);
		$service = $this->declare(['type' => 'service', 'parent_id' => $host, 'protocol' => 'tcp', 'port' => 443]);
		$cluster = $this->declare(['type' => 'cloud_resource', 'provider' => 'aws', 'kind' => 'kubernetes_cluster', 'identifier' => 'eks-prod']);

		$onHost = $this->declare(['type' => 'application', 'kind' => 'web', 'locator' => 'https://intranet.example.org', 'parent_id' => $host]);
		$onCloud = $this->declare(['type' => 'application', 'kind' => 'api', 'locator' => 'https://api.example.org', 'parent_id' => $cluster]);
		$this->postJson("/api/v1/tests/{$this->test->id}/scope-objects", ['type' => 'application', 'kind' => 'web', 'locator' => 'https://x.example.org', 'parent_id' => $service])
			->assertUnprocessable()->assertJsonValidationErrors('parent_id', 'details');

		$admin = $this->declare(['type' => 'account', 'username' => 'admin', 'role_description' => 'Administrateur', 'parent_id' => $onCloud]);
		$this->declare(['type' => 'account', 'username' => 'lecteur', 'role_description' => 'Lecture seule', 'parent_id' => $onCloud]);
		$this->postJson("/api/v1/tests/{$this->test->id}/scope-objects", ['type' => 'account', 'username' => 'x', 'parent_id' => $cluster])
			->assertUnprocessable()->assertJsonValidationErrors('parent_id', 'details');

		$this->getJson("/api/v1/tests/{$this->test->id}/scope-objects?filter[parent_id]={$onCloud}")->assertOk()->assertJsonCount(2, 'data');

		$this->deleteJson("/api/v1/scope-objects/{$cluster}")->assertNoContent();
		$this->getJson("/api/v1/scope-objects/{$onCloud}")->assertOk()->assertJsonPath('data.parent_id', null);
		$this->deleteJson("/api/v1/scope-objects/{$onCloud}")->assertNoContent();
		$this->getJson("/api/v1/scope-objects/{$admin}")->assertOk()->assertJsonPath('data.parent_id', null);
		$this->deleteJson("/api/v1/scope-objects/{$host}")->assertNoContent();
		$this->getJson("/api/v1/scope-objects/{$onHost}")->assertOk()->assertJsonPath('data.parent_id', null);
	}

	/**
	 * Un sous-module qui contient des objets ne se désactive pas ; vidé, il se
	 * désactive.
	 *
	 * @return void
	 */
	public function test_a_module_holding_objects_cannot_be_deactivated(): void
	{
		$this->activate(['applications', 'cloud']);
		Sanctum::actingAs($this->tester);
		$application = $this->declare(['type' => 'application', 'kind' => 'web', 'locator' => 'https://app.example.org']);

		Sanctum::actingAs($this->manager);
		$this->putJson("/api/v1/tests/{$this->test->id}/scope-modules", ['modules' => ['cloud']])
			->assertUnprocessable()->assertJsonValidationErrors('modules', 'details');
		$this->putJson("/api/v1/tests/{$this->test->id}/scope-modules", ['modules' => ['applications']])
			->assertOk()->assertJsonPath('data.modules', ['applications']);

		$this->deleteJson("/api/v1/scope-objects/{$application}")->assertNoContent();
		$this->putJson("/api/v1/tests/{$this->test->id}/scope-modules", ['modules' => []])
			->assertOk()->assertJsonPath('data.modules', []);
	}
}
