<?php

namespace Tests\Feature\Progress;

use App\Enums\PhaseCode;
use App\Enums\TenantRole;
use App\Models\ChangeHistoryEntry;
use App\Models\DocumentLink;
use App\Models\Tenant;
use App\Models\TestMember;
use App\Models\Tool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Ged\GedFixtures;
use Tests\TestCase;

/**
 * Catalogue d'outils et exécutions (deroulement-6, 11.08 « Outils ») :
 * catalogue pré-rempli et complété par l'équipe ; exécutions numérotées, liées
 * aux tâches, vulnérabilités et cibles du test ; contenu chiffré dans la GED,
 * un seul document par exécution, figé pour une exécution importée ;
 * métadonnées seules dans la recherche et l'historique ; client final exclu.
 */
class ToolExecutionsTest extends TestCase
{
	use RefreshDatabase;
	use GedFixtures;

	/**
	 * Identifiant d'une phase du test.
	 *
	 * @param PhaseCode $code Code de la phase.
	 * @return string
	 */
	private function phase(PhaseCode $code): string
	{
		return (string) $this->getJson("/api/v1/tests/{$this->test->id}/phases")
			->collect('data')->firstWhere('code', $code->value)['id'];
	}

	/**
	 * Identifiant d'un outil du catalogue, par son nom.
	 *
	 * @param string $name Nom de l'outil.
	 * @return string
	 */
	private function tool(string $name): string
	{
		return (string) $this->getJson("/api/v1/tests/{$this->test->id}/tools")
			->collect('data')->firstWhere('name', $name)['id'];
	}

	/**
	 * Déclare une exécution de Nmap et renvoie sa représentation.
	 *
	 * @param array<string, mixed> $fields Champs ajoutés ou remplacés.
	 * @return array<string, mixed>
	 */
	private function execution(array $fields = []): array
	{
		return $this->postJson("/api/v1/tests/{$this->test->id}/executions", [
			'tool_id' => $this->tool('Nmap'),
			'tool_version' => '7.95',
			'phase_id' => $this->phase(PhaseCode::Reconnaissance),
			'started_at' => '2026-12-21T10:00:00+01:00',
			'ended_at' => '2026-12-21T10:05:00+01:00',
			'command_language' => 'bash',
			...$fields,
		])->assertCreated()->json('data');
	}

	/**
	 * Dépose un contenu chiffré (blob complet) lié à une exécution.
	 *
	 * @param string $executionId Exécution du contenu.
	 * @return string Identifiant du document.
	 */
	private function depositContent(string $executionId): string
	{
		$blob = random_bytes(600);
		$id = (string) $this->postJson("/api/v1/tests/{$this->test->id}/documents", $this->payload($blob, [
			'name' => 'execution.json',
			'mime' => 'text/plain',
			'links' => [['type' => 'tool_execution', 'id' => $executionId]],
		]))->assertCreated()->json('data.id');
		$this->sendPart($id, 0, $blob)->assertOk();
		$this->postJson("/api/v1/documents/{$id}/complete", $this->completion($blob))->assertOk();

		return $id;
	}

	/**
	 * Le catalogue est pré-rempli à la création de l'organisation, avec les
	 * langages minimaux du CDC ; l'équipe le complète, sans doublon, avec des
	 * langages connus ; le client final n'y a pas accès.
	 *
	 * @return void
	 */
	public function test_the_catalogue_is_prefilled_and_completed_by_the_team(): void
	{
		Sanctum::actingAs($this->tester);
		$response = $this->getJson("/api/v1/tests/{$this->test->id}/tools")->assertOk();
		$this->assertSame(count(Tool::DEFAULTS), count($response->json('data')));
		$response->assertJsonPath('meta.languages', Tool::LANGUAGES)
			->assertJsonPath('meta.display_limit', 1024 * 1024);
		$this->assertContains('Metasploit', $response->collect('data')->pluck('name')->all());

		$this->postJson("/api/v1/tests/{$this->test->id}/tools", ['name' => 'Responder', 'url' => 'https://github.com/lgandx/Responder', 'command_language' => 'bash'])
			->assertCreated()->assertJsonPath('data.name', 'Responder');
		$this->postJson("/api/v1/tests/{$this->test->id}/tools", ['name' => 'Responder'])
			->assertUnprocessable()->assertJsonValidationErrors('name', 'details');
		$this->postJson("/api/v1/tests/{$this->test->id}/tools", ['name' => 'X', 'output_language' => 'cobol'])
			->assertUnprocessable()->assertJsonValidationErrors('output_language', 'details');
		$this->postJson("/api/v1/tests/{$this->test->id}/tools", ['name' => 'Y', 'url' => 'javascript:alert(1)'])
			->assertUnprocessable()->assertJsonValidationErrors('url', 'details');

		// Une autre organisation a son propre catalogue, pré-rempli.
		$other = Tenant::factory()->create();
		$this->assertSame(count(Tool::DEFAULTS), Tool::withoutTenantRestriction(fn () => Tool::query()->where('tenant_id', $other->id)->count()));

		Sanctum::actingAs($this->member(TenantRole::Client));
		$this->getJson("/api/v1/tests/{$this->test->id}/tools")->assertForbidden();
		$this->postJson("/api/v1/tests/{$this->test->id}/tools", ['name' => 'Z'])->assertForbidden();
	}

	/**
	 * Une exécution reçoit la référence suivante du test et ses liens ; la
	 * dernière version saisie pré-remplit l'outil ; liens, outil et dates sont
	 * contrôlés ; seule l'équipe du test en déclare, l'équipe de l'organisation
	 * les lit, le client final non.
	 *
	 * @return void
	 */
	public function test_an_execution_is_numbered_linked_and_checked(): void
	{
		Sanctum::actingAs($this->tester);
		$task = (string) $this->postJson("/api/v1/tests/{$this->test->id}/tasks", ['title' => 'Cartographie', 'phase_id' => $this->phase(PhaseCode::Reconnaissance)])
			->assertCreated()->json('data.id');
		$host = (string) $this->postJson("/api/v1/tests/{$this->test->id}/scope-objects", ['type' => 'host', 'address' => '203.0.113.10'])
			->assertCreated()->json('data.id');

		$first = $this->execution(['task_ids' => [$task], 'scope_object_ids' => [$host]]);
		$this->assertSame('X-001', $first['reference']);
		$this->assertSame('2026-12-21T09:00:00Z', $first['started_at']);
		$this->assertSame('T-001', $first['tasks'][0]['reference']);
		$this->assertSame($host, $first['scope_objects'][0]['id']);
		$this->assertNull($first['content']);
		$this->assertTrue($first['can_edit']);
		$second = $this->execution(['tool_version' => '7.96', 'origin' => 'import', 'import_format' => 'nmap_xml', 'import_name' => 'scan.xml']);
		$this->assertSame('X-002', $second['reference']);
		$this->assertSame('import', $second['origin']);

		$tools = $this->getJson("/api/v1/tests/{$this->test->id}/tools")->collect('data');
		$this->assertSame('7.96', $tools->firstWhere('name', 'Nmap')['last_version']);
		$this->assertNull($tools->firstWhere('name', 'sqlmap')['last_version']);

		$this->getJson("/api/v1/tests/{$this->test->id}/executions?filter[task_id]={$task}")
			->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.reference', 'X-001');
		$this->getJson("/api/v1/tests/{$this->test->id}/executions?search=scan")
			->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.reference', 'X-002');
		$this->getJson("/api/v1/tests/{$this->test->id}/executions?search=nmap")->assertOk()->assertJsonCount(2, 'data');

		$other = $this->openTest('PT-2');
		Sanctum::actingAs($this->manager);
		$foreignHost = (string) $this->postJson("/api/v1/tests/{$other->id}/scope-objects", ['type' => 'host', 'address' => '198.51.100.1'])
			->assertCreated()->json('data.id');
		$foreignTool = Tool::withoutTenantRestriction(fn () => Tool::query()->where('tenant_id', Tenant::factory()->create()->id)->value('id'));
		$valid = ['tool_id' => $this->tool('Nmap'), 'phase_id' => $this->phase(PhaseCode::Reconnaissance), 'started_at' => '2026-12-21T10:00:00Z'];
		foreach ([
			'scope_object_ids' => ['scope_object_ids' => [$foreignHost]],
			'tool_id' => ['tool_id' => $foreignTool],
			'ended_at' => ['ended_at' => '2026-12-21T09:00:00Z'],
			'command_language' => ['command_language' => 'brainfuck'],
			'import_name' => ['origin' => 'import', 'import_format' => 'nmap_xml'],
		] as $field => $fields) {
			$this->postJson("/api/v1/tests/{$this->test->id}/executions", [...$valid, ...$fields])
				->assertUnprocessable()->assertJsonValidationErrors($field, 'details');
		}

		// Testeur de l'organisation hors de l'équipe : lit, mais ne déclare pas.
		Sanctum::actingAs($this->member(TenantRole::Tester));
		$this->getJson("/api/v1/tests/{$this->test->id}/executions")->assertOk()->assertJsonCount(2, 'data')
			->assertJsonPath('data.0.can_edit', false);
		$this->postJson("/api/v1/tests/{$this->test->id}/executions", $valid)->assertForbidden();
		$this->putJson("/api/v1/executions/{$first['id']}", ['tool_version' => '1'])->assertForbidden();
		$this->deleteJson("/api/v1/executions/{$first['id']}")->assertForbidden();

		Sanctum::actingAs($this->member(TenantRole::Client));
		$this->getJson("/api/v1/tests/{$this->test->id}/executions")->assertForbidden();
		$this->getJson("/api/v1/executions/{$first['id']}")->assertForbidden();
	}

	/**
	 * Le contenu est un document unique de la GED, remplacé par versions, figé
	 * pour une exécution importée ; l'historique trace les métadonnées et les
	 * liens, jamais le contenu ; à la suppression, le document reste dans la
	 * GED, rattaché au test.
	 *
	 * @return void
	 */
	public function test_the_content_is_one_encrypted_document_and_history_stays_metadata(): void
	{
		Sanctum::actingAs($this->tester);
		$entry = $this->execution();
		$document = $this->depositContent($entry['id']);
		$this->getJson("/api/v1/executions/{$entry['id']}")->assertOk()
			->assertJsonPath('data.content.document_id', $document)
			->assertJsonPath('data.content.has_key', true);
		// Un second document est refusé : le contenu se remplace par une version.
		$this->postJson("/api/v1/tests/{$this->test->id}/documents", $this->payload(random_bytes(600), [
			'links' => [['type' => 'tool_execution', 'id' => $entry['id']]],
		]))->assertConflict();
		$version = ['name' => 'execution.json', 'mime' => 'text/plain', 'plain_size' => 500, 'schema_crypto' => 'openpgp-v6/seipd2-aes256-gcm'];
		$this->postJson("/api/v1/documents/{$document}/versions", $version)->assertCreated();

		// Un dépôt en cours compte aussi : un double envoi ne crée pas deux contenus.
		$pending = $this->execution();
		$this->postJson("/api/v1/tests/{$this->test->id}/documents", $this->payload(random_bytes(600), [
			'links' => [['type' => 'tool_execution', 'id' => $pending['id']]],
		]))->assertCreated();
		$this->postJson("/api/v1/tests/{$this->test->id}/documents", $this->payload(random_bytes(600), [
			'links' => [['type' => 'tool_execution', 'id' => $pending['id']]],
		]))->assertConflict();

		$imported = $this->execution(['origin' => 'import', 'import_format' => 'nmap_xml', 'import_name' => 'scan.xml']);
		$importedDocument = $this->depositContent($imported['id']);
		$this->postJson("/api/v1/documents/{$importedDocument}/versions", $version)->assertForbidden();

		$task = (string) $this->postJson("/api/v1/tests/{$this->test->id}/tasks", ['title' => 'Balayage', 'phase_id' => $this->phase(PhaseCode::Reconnaissance)])
			->assertCreated()->json('data.id');
		$this->putJson("/api/v1/executions/{$imported['id']}", ['tool_version' => '7.97', 'task_ids' => [$task]])
			->assertOk()->assertJsonPath('data.tool_version', '7.97');
		$history = $this->getJson("/api/v1/tests/{$this->test->id}/history?filter[subject_type]=execution&filter[subject_id]={$imported['id']}")
			->assertOk()->collect('data')->keyBy('field');
		$this->assertSame(['7.95', '7.97'], [$history['tool_version']['old_value'], $history['tool_version']['new_value']]);
		$this->assertNull($history['tasks']['old_value']);
		$this->assertSame('T-001', $history['tasks']['new_value']);
		$this->assertSame(0, ChangeHistoryEntry::query()->where('subject_id', $imported['id'])->whereNotIn('field', ['tool_version', 'tasks'])->count());

		// Un autre membre de l'équipe n'écrit pas le contenu d'une exécution qui n'est pas la sienne.
		$colleague = $this->member(TenantRole::Tester);
		$member = new TestMember(['user_id' => $colleague->id, 'role' => TenantRole::Tester]);
		$member->tenant_id = $this->client->id;
		$this->test->members()->save($member);
		$foreign = $this->execution();
		Sanctum::actingAs($colleague);
		$this->postJson("/api/v1/tests/{$this->test->id}/documents", $this->payload(random_bytes(600), [
			'links' => [['type' => 'tool_execution', 'id' => $foreign['id']]],
		]))->assertForbidden();
		$this->postJson("/api/v1/documents/{$document}/versions", $version)->assertForbidden();
		Sanctum::actingAs($this->tester);


		// Le chef de projet supprime l'exécution d'un testeur.
		Sanctum::actingAs($this->manager);
		$this->deleteJson("/api/v1/executions/{$entry['id']}")->assertNoContent();
		$this->getJson("/api/v1/executions/{$entry['id']}")->assertNotFound();
		$this->assertTrue(DocumentLink::query()->where('document_id', $document)->where('linkable_type', 'test')->where('linkable_id', $this->test->id)->exists());
		$this->assertFalse(DocumentLink::query()->where('linkable_type', 'tool_execution')->where('linkable_id', $entry['id'])->exists());
	}
}
