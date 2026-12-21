<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Outil du catalogue d'une organisation (deroulement-6, 11.08 « Catalogue
 * d'outils »), table `tools`.
 *
 * Le catalogue est pré-rempli (DEFAULTS) à la création de l'organisation et
 * complété par les testeurs. Une entrée porte un nom unique dans
 * l'organisation, un lien et les langages PrismJS par défaut de la commande et
 * de la sortie (null : texte brut). La version ne figure pas au catalogue :
 * elle se saisit à chaque exécution.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string|null $url
 * @property string|null $command_language
 * @property string|null $output_language
 * @property int|null $created_by
 * @property \Carbon\CarbonImmutable|\Illuminate\Support\Carbon|null $created_at
 * @property \Carbon\CarbonImmutable|\Illuminate\Support\Carbon|null $updated_at
 */
#[Fillable(['name', 'url', 'command_language', 'output_language'])]
class Tool extends Model
{
	use BelongsToTenant;
	use HasUlids;

	/**
	 * Langages PrismJS minimaux du CDC (11.08 « Affichage ») : les seuls admis
	 * pour une commande ou une sortie ; null vaut texte brut.
	 *
	 * @var list<string>
	 */
	public const LANGUAGES = ['bash', 'shell', 'powershell', 'python', 'php', 'javascript', 'sql', 'json', 'xml', 'yaml', 'markup', 'http', 'diff', 'ini'];

	/**
	 * Catalogue pré-rempli d'une organisation (11.08).
	 *
	 * @var list<array{name: string, url: string|null, command_language: string|null, output_language: string|null}>
	 */
	public const DEFAULTS = [
		['name' => 'Nmap', 'url' => 'https://nmap.org/', 'command_language' => 'bash', 'output_language' => null],
		['name' => 'Metasploit', 'url' => 'https://www.metasploit.com/', 'command_language' => 'bash', 'output_language' => null],
		['name' => 'Burp Suite', 'url' => 'https://portswigger.net/burp', 'command_language' => null, 'output_language' => 'http'],
		['name' => 'sqlmap', 'url' => 'https://sqlmap.org/', 'command_language' => 'bash', 'output_language' => null],
		['name' => 'Impacket', 'url' => 'https://github.com/fortra/impacket', 'command_language' => 'bash', 'output_language' => null],
		['name' => 'Hashcat', 'url' => 'https://hashcat.net/hashcat/', 'command_language' => 'bash', 'output_language' => null],
		['name' => 'curl', 'url' => 'https://curl.se/', 'command_language' => 'bash', 'output_language' => 'http'],
		['name' => 'PowerShell', 'url' => 'https://learn.microsoft.com/powershell/', 'command_language' => 'powershell', 'output_language' => null],
		['name' => 'Terminal', 'url' => null, 'command_language' => 'bash', 'output_language' => null],
	];

	/**
	 * Pré-remplit le catalogue d'une organisation. Requête de base : appelée à
	 * la création de l'organisation (Tenant::booted()) et par la migration, hors
	 * du contexte d'organisation de la requête.
	 *
	 * @param string $tenantId Organisation à doter du catalogue.
	 * @return void
	 */
	public static function seedDefaults(string $tenantId): void
	{
		$now = now();
		DB::table('tools')->insert(array_map(fn (array $tool): array => [
			'id' => (string) Str::ulid(),
			'tenant_id' => $tenantId,
			...$tool,
			'created_at' => $now,
			'updated_at' => $now,
		], self::DEFAULTS));
	}
}
