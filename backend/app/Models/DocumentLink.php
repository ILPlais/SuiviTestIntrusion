<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Lien d'un document vers un objet métier du même test (ged-chiffree-3, 14.01) :
 * le test lui-même, une phase ou une vulnérabilité en V1, et un compte de test
 * du périmètre (engagement-7) : son secret est un document chiffré dans le
 * navigateur (13.01), lié au compte. Une exécution d'outil (deroulement-6) :
 * sa commande et sa sortie forment un document chiffré, lié à l'exécution.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $document_id
 * @property string $linkable_type
 * @property string $linkable_id
 */
#[Fillable(['linkable_type', 'linkable_id'])]
class DocumentLink extends Model
{
	use BelongsToTenant;
	use HasUlids;

	/**
	 * Types d'objets rattachables en V1 et leur modèle.
	 *
	 * @var array<string, class-string<Model>>
	 */
	public const TYPES = [
		'test' => PenetrationTest::class,
		'phase' => Phase::class,
		'vulnerability' => Vulnerability::class,
		'scope_object' => ScopeObject::class,
		'tool_execution' => ToolExecution::class,
	];

	/**
	 * Rattache au test les documents liés à un compte de test qui va être
	 * supprimé : le secret reste dans la GED, visible avec les documents du test,
	 * sans lien vers un objet disparu. Un document déjà lié au test perd
	 * seulement son lien vers le compte (le couple document, objet est unique).
	 *
	 * @param ScopeObject $account Compte de test supprimé.
	 * @return void
	 */
	public static function relinkToTest(ScopeObject $account): void
	{
		$links = self::query()->where('linkable_type', 'scope_object')->where('linkable_id', $account->id)->get();
		foreach ($links as $link) {
			$linked = self::query()
				->where('document_id', $link->document_id)
				->where('linkable_type', 'test')
				->where('linkable_id', $account->test_id)
				->exists();
			if ($linked) {
				$link->delete();
			} else {
				$link->update(['linkable_type' => 'test', 'linkable_id' => $account->test_id]);
			}
		}
	}
}
