<?php

namespace Tests\Feature\Ged;

use App\Models\Document;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Stockage S3-compatible des blobs (ged-chiffree-10, 13.06) : test d'intégration
 * contre un vrai service S3 (S3Mock en CI, MinIO ou équivalent en local).
 *
 * Ne tourne que si GED_S3_TEST_ENDPOINT désigne le point d'accès ; les
 * variables GED_S3_TEST_KEY, GED_S3_TEST_SECRET et GED_S3_TEST_BUCKET sont
 * facultatives. Le disque d'assemblage reste local et factice.
 */
class S3StorageTest extends TestCase
{
	use RefreshDatabase;
	use GedFixtures {
		GedFixtures::setUp as fixturesSetUp;
	}

	/**
	 * Compartiment du test.
	 *
	 * @var string
	 */
	private string $bucket;

	/**
	 * Prépare l'organisation et l'équipe, puis place le disque « ged » sur le
	 * service S3 de test, compartiment créé au besoin.
	 *
	 * @return void
	 */
	protected function setUp(): void
	{
		$this->fixturesSetUp();
		$endpoint = (string) getenv('GED_S3_TEST_ENDPOINT');
		if ($endpoint === '') {
			$this->markTestSkipped('GED_S3_TEST_ENDPOINT non défini : pas de service S3 de test.');
		}

		$this->bucket = (string) (getenv('GED_S3_TEST_BUCKET') ?: 'ged-test');
		Storage::forgetDisk('ged');
		config(['filesystems.disks.ged' => [
			'driver' => 's3',
			'key' => (string) (getenv('GED_S3_TEST_KEY') ?: 'test'),
			'secret' => (string) (getenv('GED_S3_TEST_SECRET') ?: 'test'),
			'region' => 'us-east-1',
			'bucket' => $this->bucket,
			'endpoint' => $endpoint,
			'use_path_style_endpoint' => true,
			// Préfixe propre à l'exécution : les relances ne se mélangent pas.
			'root' => 'ci-'.bin2hex(random_bytes(4)),
			'visibility' => 'private',
			'throw' => true,
		]]);

		$disk = Storage::disk('ged');
		$this->assertInstanceOf(AwsS3V3Adapter::class, $disk);
		$client = $disk->getClient();
		if (! $client->doesBucketExistV2($this->bucket)) {
			$client->createBucket(['Bucket' => $this->bucket]);
		}
	}

	/**
	 * Un blob déposé en deux parties arrive sur S3 au chemin convenu, se relit en
	 * flux à l'identique, puis s'efface.
	 *
	 * @return void
	 */
	public function test_a_blob_is_stored_and_streamed_from_s3(): void
	{
		// Deux parties, dont une de plusieurs Mio : copie en flux, sans ajout sur S3.
		$blob = random_bytes(5 * 1024 * 1024 + 123);
		Sanctum::actingAs($this->tester);
		$id = $this->open($blob);
		$this->sendPart($id, 0, substr($blob, 0, 4 * 1024 * 1024))->assertOk();
		$this->sendPart($id, 1, substr($blob, 4 * 1024 * 1024))->assertOk();
		$this->assertSame([], Storage::disk('ged')->allFiles());
		$this->postJson("/api/v1/documents/{$id}/complete", $this->completion($blob))->assertOk()->assertJsonPath('data.status', 'ready');

		$document = Document::query()->findOrFail($id);
		$expected = sprintf('%s/%s/%s/%s.bin', strtolower($this->client->id), strtolower($this->test->id), now()->format('Y/m'), strtolower($id));
		$this->assertSame($expected, $document->storage_path);
		$this->assertTrue(Storage::disk('ged')->exists($expected));
		$this->assertSame(strlen($blob), Storage::disk('ged')->size($expected));
		$this->assertSame([], Storage::disk('ged_staging')->allFiles());

		$response = $this->get("/api/v1/documents/{$id}/blob");
		$response->assertOk()->assertHeader('Content-Length', (string) strlen($blob));
		$this->assertSame(hash('sha256', $blob), hash('sha256', (string) $response->streamedContent()));

		$document->deleteBlob();
		$this->assertFalse(Storage::disk('ged')->exists($expected));
	}
}
