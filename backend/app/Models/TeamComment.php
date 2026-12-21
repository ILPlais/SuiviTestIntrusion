<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Commentaire d'équipe (deroulement-4, 11.08 « Collaboration »), table
 * `team_comments` : message d'un fil de discussion sur un test, une tâche, une
 * vulnérabilité ou une mesure.
 *
 * Le sujet est le plus précis des liens renseignés : mesure, sinon tâche,
 * sinon vulnérabilité, sinon le test lui-même. Le texte est en clair et ne
 * contient aucun secret (11.08) ; il est affiché comme du texte, jamais
 * interprété. Les membres mentionnés sont liés dans `team_comment_mentions`.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $test_id
 * @property string|null $task_id
 * @property string|null $vulnerability_id
 * @property string|null $remediation_id
 * @property int|null $user_id
 * @property string $body
 * @property \Carbon\CarbonImmutable|\Illuminate\Support\Carbon|null $created_at
 * @property \Carbon\CarbonImmutable|\Illuminate\Support\Carbon|null $updated_at
 */
#[Fillable(['body'])]
class TeamComment extends Model
{
	use BelongsToTenant;
	use HasUlids;

	/**
	 * Auteur du commentaire.
	 *
	 * @return BelongsTo<User, $this>
	 */
	public function author(): BelongsTo
	{
		return $this->belongsTo(User::class, 'user_id');
	}

	/**
	 * Test du fil.
	 *
	 * @return BelongsTo<PenetrationTest, $this>
	 */
	public function test(): BelongsTo
	{
		return $this->belongsTo(PenetrationTest::class, 'test_id');
	}

	/**
	 * Membres de l'équipe mentionnés par le commentaire.
	 *
	 * @return BelongsToMany<User, $this>
	 */
	public function mentions(): BelongsToMany
	{
		return $this->belongsToMany(User::class, 'team_comment_mentions')->orderBy('users.name');
	}
}
