<?php

namespace Tests\Feature\Engagement;

use App\Enums\PhaseCode;
use App\Enums\TenantRole;
use App\Models\PenetrationTest;
use App\Models\Phase;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Diagramme réseau, objectifs et méthodologies d'un test (engagement-6, 11.07,
 * 11.08, 11.13) : objectifs numérotés O-n sans réattribution, catalogue des
 * méthodologies avec état de maintenance, correspondance des phases internes,
 * source Mermaid conservée telle quelle ; écriture par l'équipe du test,
 * lecture pour l'organisation, 404 hors organisation.
 */
class ObjectivesMethodologiesDiagramTest extends TestCase
{
	use RefreshDatabase;

	/**
	 * Organisation cliente du test.
	 *
	 * @var Tenant
	 */
	private Tenant $client;

	/**
	 * Organisation étrangère à l'utilisateur.
	 *
	 * @var Tenant
	 */
	private Tenant $foreign;

	/**
	 * Test d'intrusion de l'organisation cliente, avec ses cinq phases.
	 *
	 * @var PenetrationTest
	 */
	private PenetrationTest $test;

	/**
	 * Crée deux organisations et un test, avec ses phases, dans la première.
	 *
	 * @return void
	 */
	protected function setUp(): void
	{
		parent::setUp();

		$this->client = Tenant::factory()->create(['name' => 'Alpha']);
		$this->foreign = Tenant::factory()->create(['name' => 'Bêta']);
		$this->test = $this->existingTest($this->client);
	}

	/**
	 * Crée un membre d'une organisation avec un rôle.
	 *
	 * @param TenantRole $role Rôle dans l'organisation.
	 * @param Tenant|null $tenant Organisation ; par défaut, l'organisation cliente.
	 * @return User
	 */
	private function member(TenantRole $role, ?Tenant $tenant = null): User
	{
		$user = User::factory()->create();
		$user->tenants()->attach(($tenant ?? $this->client)->id, ['role' => $role->value]);

		return $user;
	}

	/**
	 * Crée un test et ses cinq phases dans une organisation, sans passer par l'API.
	 *
	 * @param Tenant $tenant Organisation du test.
	 * @return PenetrationTest
	 */
	private function existingTest(Tenant $tenant): PenetrationTest
	{
		return PenetrationTest::withoutTenantRestriction(function () use ($tenant): PenetrationTest {
			$test = PenetrationTest::factory()->create(['tenant_id' => $tenant->id]);
			foreach (PhaseCode::defaults() as $position => $code) {
				$phase = new Phase(['code' => $code, 'position' => $position + 1]);
				$phase->tenant_id = $tenant->id;
				$test->phases()->save($phase);
			}

			return $test;
		});
	}

	/**
	 * Identifiant d'une phase d'un test.
	 *
	 * @param PhaseCode $code Code de la phase.
	 * @param PenetrationTest|null $test Test ; par défaut, celui de l'organisation cliente.
	 * @return string
	 */
	private function phaseId(PhaseCode $code, ?PenetrationTest $test = null): string
	{
		return PenetrationTest::withoutTenantRestriction(
			fn () => Phase::query()->where('test_id', ($test ?? $this->test)->id)->where('code', $code->value)->value('id'),
		);
	}

	/**
	 * Un testeur déclare des objectifs, numérotés à la suite ; un numéro supprimé
	 * n'est jamais réattribué.
	 *
	 * @return void
	 */
	public function test_objectives_are_numbered_and_never_renumbered(): void
	{
		Sanctum::actingAs($this->member(TenantRole::Tester));

		$this->postJson("/api/v1/tests/{$this->test->id}/objectives", [
			'title' => 'Prendre la main sur le site vitrine',
			'description' => 'Depuis Internet, sans compte.',
		])->assertCreated()
			->assertJsonPath('data.reference', 'O-1')
			->assertJsonPath('data.number', 1)
			->assertJsonPath('data.description', 'Depuis Internet, sans compte.')
			->assertJsonPath('data.can_manage', true);

		$second = $this->postJson("/api/v1/tests/{$this->test->id}/objectives", ['title' => 'Lire les relevés d\'un autre client'])
			->assertCreated()
			->assertJsonPath('data.reference', 'O-2')
			->json('data.id');

		$this->deleteJson("/api/v1/objectives/{$second}")->assertNoContent();

		$this->postJson("/api/v1/tests/{$this->test->id}/objectives", ['title' => 'Atteindre le réseau interne'])
			->assertCreated()
			->assertJsonPath('data.reference', 'O-3');

		$this->getJson("/api/v1/tests/{$this->test->id}/objectives")
			->assertOk()
			->assertJsonCount(2, 'data')
			->assertJsonPath('data.0.reference', 'O-1')
			->assertJsonPath('data.1.reference', 'O-3');
	}

	/**
	 * Un objectif demande un titre ; sa modification garde son numéro.
	 *
	 * @return void
	 */
	public function test_an_objective_needs_a_title_and_keeps_its_number(): void
	{
		Sanctum::actingAs($this->member(TenantRole::ProjectManager));

		$this->postJson("/api/v1/tests/{$this->test->id}/objectives", ['title' => ''])
			->assertUnprocessable()
			->assertJsonValidationErrors('title', 'details');

		$id = $this->postJson("/api/v1/tests/{$this->test->id}/objectives", ['title' => 'Objectif'])->json('data.id');

		$this->patchJson("/api/v1/objectives/{$id}", ['title' => 'Objectif précisé', 'number' => 9])
			->assertOk()
			->assertJsonPath('data.title', 'Objectif précisé')
			->assertJsonPath('data.reference', 'O-1');

		$this->getJson("/api/v1/objectives/{$id}")->assertOk()->assertJsonPath('data.title', 'Objectif précisé');

		$this->patchJson("/api/v1/objectives/{$id}", ['title' => ''])
			->assertUnprocessable()
			->assertJsonValidationErrors('title', 'details');
	}

	/**
	 * Le client final lit les objectifs, les méthodologies et le diagramme sans
	 * pouvoir les modifier.
	 *
	 * @return void
	 */
	public function test_a_client_reads_but_cannot_write(): void
	{
		Sanctum::actingAs($this->member(TenantRole::Tester));
		$objective = $this->postJson("/api/v1/tests/{$this->test->id}/objectives", ['title' => 'Objectif'])->json('data.id');
		$methodology = $this->postJson("/api/v1/tests/{$this->test->id}/methodologies", ['code' => 'owasp_wstg'])->json('data.id');

		Sanctum::actingAs($this->member(TenantRole::Client));

		$this->getJson("/api/v1/tests/{$this->test->id}/objectives")->assertOk()->assertJsonPath('data.0.can_manage', false);
		$this->getJson("/api/v1/tests/{$this->test->id}/methodologies")->assertOk()->assertJsonPath('data.0.can_manage', false);
		$this->getJson("/api/v1/tests/{$this->test->id}/network-diagram")->assertOk()->assertJsonPath('data.can_manage', false);

		$this->postJson("/api/v1/tests/{$this->test->id}/objectives", ['title' => 'Autre'])->assertForbidden();
		$this->patchJson("/api/v1/objectives/{$objective}", ['title' => 'Changé'])->assertForbidden();
		$this->deleteJson("/api/v1/objectives/{$objective}")->assertForbidden();
		$this->postJson("/api/v1/tests/{$this->test->id}/methodologies", ['code' => 'ptes'])->assertForbidden();
		$this->patchJson("/api/v1/test-methodologies/{$methodology}", ['version' => 'v5.0'])->assertForbidden();
		$this->deleteJson("/api/v1/test-methodologies/{$methodology}")->assertForbidden();
		$this->putJson("/api/v1/tests/{$this->test->id}/network-diagram", ['source' => 'flowchart LR'])->assertForbidden();
	}

	/**
	 * Les objectifs, méthodologies et diagramme d'une organisation étrangère sont
	 * introuvables, en lecture comme en écriture.
	 *
	 * @return void
	 */
	public function test_a_foreign_organisation_is_not_found(): void
	{
		$foreignTest = $this->existingTest($this->foreign);
		Sanctum::actingAs($this->member(TenantRole::Tester, $this->foreign));
		$objective = $this->postJson("/api/v1/tests/{$foreignTest->id}/objectives", ['title' => 'Objectif'])->json('data.id');
		$methodology = $this->postJson("/api/v1/tests/{$foreignTest->id}/methodologies", ['code' => 'ptes'])->json('data.id');

		Sanctum::actingAs($this->member(TenantRole::ProjectManager));

		$this->getJson("/api/v1/tests/{$foreignTest->id}/objectives")->assertNotFound();
		$this->getJson("/api/v1/objectives/{$objective}")->assertNotFound();
		$this->patchJson("/api/v1/objectives/{$objective}", ['title' => 'Changé'])->assertNotFound();
		$this->getJson("/api/v1/tests/{$foreignTest->id}/methodologies")->assertNotFound();
		$this->patchJson("/api/v1/test-methodologies/{$methodology}", ['version' => 'v2'])->assertNotFound();
		$this->deleteJson("/api/v1/test-methodologies/{$methodology}")->assertNotFound();
		$this->getJson("/api/v1/tests/{$foreignTest->id}/network-diagram")->assertNotFound();
		$this->putJson("/api/v1/tests/{$foreignTest->id}/network-diagram", ['source' => 'flowchart LR'])->assertNotFound();
	}

	/**
	 * Le catalogue reprend les méthodologies de 11.13, avec leur état de
	 * maintenance : PTES n'est plus maintenue, NIST SP 800-115 n'est plus révisée.
	 *
	 * @return void
	 */
	public function test_the_catalog_lists_the_methodologies_with_their_maintenance(): void
	{
		Sanctum::actingAs($this->member(TenantRole::Client));

		/** @var list<array<string, mixed>> $entries */
		$entries = $this->getJson('/api/v1/methodologies')->assertOk()->json('data');
		$catalog = collect($entries)->keyBy('code');

		$this->assertSame(['ptes', 'owasp_wstg', 'owasp_mastg', 'passi', 'nist_sp_800_115', 'osstmm', 'other'], $catalog->keys()->all());
		$this->assertSame('unmaintained', $catalog['ptes']['maintenance']);
		$this->assertSame('active', $catalog['owasp_wstg']['maintenance']);
		$this->assertSame('v4.2', $catalog['owasp_wstg']['version']);
		$this->assertSame('not_revised', $catalog['nist_sp_800_115']['maintenance']);
		$this->assertNull($catalog['other']['maintenance']);
		$this->assertSame('Vulnerability Analysis', $catalog['ptes']['phase_mapping'][PhaseCode::Enumeration->value]);
		$this->assertSame([], $catalog['owasp_wstg']['phase_mapping']);
	}

	/**
	 * Déclarer PTES recopie son nom et sa version, signale son état de
	 * maintenance et propose la correspondance des phases de 11.13, rattachée
	 * aux phases du test ; une même entrée du catalogue n'est déclarée qu'une fois.
	 *
	 * @return void
	 */
	public function test_a_catalog_methodology_is_declared_once_with_its_phase_mapping(): void
	{
		Sanctum::actingAs($this->member(TenantRole::ProjectManager));

		$response = $this->postJson("/api/v1/tests/{$this->test->id}/methodologies", ['code' => 'ptes', 'name' => 'Ignoré'])
			->assertCreated()
			->assertJsonPath('data.name', 'PTES')
			->assertJsonPath('data.version', 'v1.1')
			->assertJsonPath('data.maintenance', 'unmaintained')
			->assertJsonPath('data.url', 'http://www.pentest-standard.org/');

		// Dictionnaire : MySQL peut réordonner ses clés, d'où assertEquals.
		$this->assertEquals([
			$this->phaseId(PhaseCode::Reconnaissance) => 'Intelligence Gathering, Threat Modeling',
			$this->phaseId(PhaseCode::Enumeration) => 'Vulnerability Analysis',
			$this->phaseId(PhaseCode::Exploitation) => 'Exploitation',
			$this->phaseId(PhaseCode::PostExploitation) => 'Post Exploitation',
		], $response->json('data.phase_mapping'));

		$this->postJson("/api/v1/tests/{$this->test->id}/methodologies", ['code' => 'ptes'])
			->assertUnprocessable()
			->assertJsonValidationErrors('code', 'details');
	}

	/**
	 * « Autre » demande un libellé, garde la version et la date saisies, n'a pas
	 * d'état de maintenance et peut être déclarée plusieurs fois.
	 *
	 * @return void
	 */
	public function test_another_methodology_is_described_by_the_user(): void
	{
		Sanctum::actingAs($this->member(TenantRole::Tester));

		$this->postJson("/api/v1/tests/{$this->test->id}/methodologies", ['code' => 'other'])
			->assertUnprocessable()
			->assertJsonValidationErrors('name', 'details');

		$this->postJson("/api/v1/tests/{$this->test->id}/methodologies", [
			'code' => 'other',
			'name' => 'TIBER-EU',
			'version' => '2025',
			'published' => '2025-02',
		])->assertCreated()
			->assertJsonPath('data.name', 'TIBER-EU')
			->assertJsonPath('data.version', '2025')
			->assertJsonPath('data.published', '2025-02')
			->assertJsonPath('data.maintenance', null)
			->assertJsonPath('data.phase_mapping', []);

		$this->postJson("/api/v1/tests/{$this->test->id}/methodologies", ['code' => 'other', 'name' => 'Méthode interne'])
			->assertCreated();

		$this->getJson("/api/v1/tests/{$this->test->id}/methodologies")->assertOk()->assertJsonCount(2, 'data');
	}

	/**
	 * La correspondance des phases se modifie : un libellé vide retire la phase,
	 * une phase d'un autre test est refusée ; le nom d'une entrée du catalogue
	 * ne se modifie pas.
	 *
	 * @return void
	 */
	public function test_the_phase_mapping_is_edited_on_the_phases_of_the_test(): void
	{
		Sanctum::actingAs($this->member(TenantRole::Tester));
		$id = $this->postJson("/api/v1/tests/{$this->test->id}/methodologies", ['code' => 'nist_sp_800_115'])->json('data.id');

		$response = $this->patchJson("/api/v1/test-methodologies/{$id}", [
			'version' => 'Rev. 1',
			'phase_mapping' => [
				$this->phaseId(PhaseCode::Reconnaissance) => 'Discovery',
				$this->phaseId(PhaseCode::Exploitation) => '',
				$this->phaseId(PhaseCode::Cleanup) => ' Reporting ',
			],
		])->assertOk()->assertJsonPath('data.version', 'Rev. 1');

		$this->assertEquals([
			$this->phaseId(PhaseCode::Reconnaissance) => 'Discovery',
			$this->phaseId(PhaseCode::Cleanup) => 'Reporting',
		], $response->json('data.phase_mapping'));

		$other = $this->existingTest($this->client);
		$this->patchJson("/api/v1/test-methodologies/{$id}", [
			'phase_mapping' => [$this->phaseId(PhaseCode::Reconnaissance, $other) => 'Discovery'],
		])->assertUnprocessable()->assertJsonValidationErrors('phase_mapping', 'details');

		$this->patchJson("/api/v1/test-methodologies/{$id}", ['name' => 'Renommée'])
			->assertUnprocessable()
			->assertJsonValidationErrors('name', 'details');

		$this->patchJson("/api/v1/test-methodologies/{$id}", ['phase_mapping' => null])
			->assertOk()
			->assertJsonPath('data.phase_mapping', []);

		$this->deleteJson("/api/v1/test-methodologies/{$id}")->assertNoContent();
		$this->getJson("/api/v1/tests/{$this->test->id}/methodologies")->assertOk()->assertJsonCount(0, 'data');
	}

	/**
	 * La source Mermaid est conservée telle quelle, y compris un libellé hostile
	 * (le rendu, strict et assaini, a lieu dans le navigateur) ; une source vide
	 * efface le diagramme ; la taille est bornée.
	 *
	 * @return void
	 */
	public function test_the_network_diagram_source_is_stored_as_typed(): void
	{
		Sanctum::actingAs($this->member(TenantRole::Tester));

		$this->getJson("/api/v1/tests/{$this->test->id}/network-diagram")
			->assertOk()
			->assertJsonPath('data.source', null)
			->assertJsonPath('data.can_manage', true);

		$source = "flowchart LR\n\tinternet((Internet)) --- h1[\"<img src=x onerror=alert(1)>\"]";
		$this->putJson("/api/v1/tests/{$this->test->id}/network-diagram", ['source' => $source])
			->assertOk()
			->assertJsonPath('data.source', $source);

		$this->getJson("/api/v1/tests/{$this->test->id}/network-diagram")->assertJsonPath('data.source', $source);

		// 50 000 caractères de deux octets : au-delà d'un TEXT de MySQL, admis.
		$this->putJson("/api/v1/tests/{$this->test->id}/network-diagram", ['source' => str_repeat('é', 50000)])
			->assertOk();
		$this->assertSame(50000, mb_strlen((string) $this->getJson("/api/v1/tests/{$this->test->id}/network-diagram")->json('data.source')));

		$this->putJson("/api/v1/tests/{$this->test->id}/network-diagram", ['source' => str_repeat('a', 50001)])
			->assertUnprocessable()
			->assertJsonValidationErrors('source', 'details');

		$this->putJson("/api/v1/tests/{$this->test->id}/network-diagram", [])
			->assertUnprocessable()
			->assertJsonValidationErrors('source', 'details');

		$this->putJson("/api/v1/tests/{$this->test->id}/network-diagram", ['source' => '   '])
			->assertOk()
			->assertJsonPath('data.source', null);
	}

	/**
	 * Supprimer le test emporte ses objectifs et ses méthodologies.
	 *
	 * @return void
	 */
	public function test_deleting_the_test_removes_objectives_and_methodologies(): void
	{
		Sanctum::actingAs($this->member(TenantRole::Tester));
		$this->postJson("/api/v1/tests/{$this->test->id}/objectives", ['title' => 'Objectif'])->assertCreated();
		$this->postJson("/api/v1/tests/{$this->test->id}/methodologies", ['code' => 'ptes'])->assertCreated();

		PenetrationTest::withoutTenantRestriction(fn () => $this->test->delete());

		$this->assertDatabaseCount('objectives', 0);
		$this->assertDatabaseCount('test_methodologies', 0);
	}
}
