<?php

namespace App\Enums;

/**
 * Catalogue des méthodologies de test (engagement-6, 11.13 « Méthodologies »,
 * état vérifié le 26/10/2026).
 *
 * Chaque entrée porte un nom, une version, une date de publication, un lien, un
 * état de maintenance et, quand 11.13 la donne, la correspondance des phases
 * internes avec celles de la méthodologie. Le catalogue vit dans le code : il
 * évolue avec les versions de l'application, et un test garde la version qu'il
 * a recopiée à la sélection. « Autre » laisse l'utilisateur saisir un libellé,
 * une version et une date. ISSAF, abandonnée, n'est pas proposée.
 */
enum MethodologyCode: string
{
	/** Penetration Testing Execution Standard : générique, non maintenue. */
	case Ptes = 'ptes';

	/** OWASP Web Security Testing Guide : applications Web. */
	case OwaspWstg = 'owasp_wstg';

	/** OWASP Mobile Application Security Testing Guide : applications mobiles. */
	case OwaspMastg = 'owasp_mastg';

	/** Référentiel d'exigences PASSI de l'ANSSI. */
	case Passi = 'passi';

	/** NIST SP 800-115 : évaluation et test de sécurité. */
	case NistSp800115 = 'nist_sp_800_115';

	/** OSSTMM : sécurité opérationnelle et métriques. */
	case Osstmm = 'osstmm';

	/** Méthodologie hors catalogue, décrite par l'utilisateur. */
	case Other = 'other';

	/**
	 * Nom de la méthodologie (libellé saisi par l'utilisateur pour « Autre »).
	 *
	 * @return string
	 */
	public function label(): string
	{
		return match ($this) {
			self::Ptes => 'PTES',
			self::OwaspWstg => 'OWASP WSTG',
			self::OwaspMastg => 'OWASP MASTG',
			self::Passi => 'Référentiel PASSI (ANSSI)',
			self::NistSp800115 => 'NIST SP 800-115',
			self::Osstmm => 'OSSTMM',
			self::Other => 'Autre',
		};
	}

	/**
	 * Version de référence du catalogue ; null pour « Autre ».
	 *
	 * @return string|null
	 */
	public function version(): ?string
	{
		return match ($this) {
			self::Ptes => 'v1.1',
			self::OwaspWstg => 'v4.2',
			self::OwaspMastg => 'publication continue',
			self::Passi => 'v2.2',
			self::NistSp800115 => 'SP 800-115',
			self::Osstmm => 'v3',
			self::Other => null,
		};
	}

	/**
	 * Date de publication connue, en texte (mois ou année) ; null si 11.13 ne la donne pas.
	 *
	 * @return string|null
	 */
	public function published(): ?string
	{
		return match ($this) {
			self::OwaspWstg => '2020-12',
			self::NistSp800115 => '2008-09',
			self::Osstmm => '2010',
			default => null,
		};
	}

	/**
	 * Lien vers la méthodologie ; null pour « Autre ».
	 *
	 * @return string|null
	 */
	public function url(): ?string
	{
		return match ($this) {
			self::Ptes => 'http://www.pentest-standard.org/',
			self::OwaspWstg => 'https://owasp.org/www-project-web-security-testing-guide/',
			self::OwaspMastg => 'https://mas.owasp.org/MASTG/',
			self::Passi => 'https://cyber.gouv.fr/sites/default/files/document/PASSI_Referentiel-exigences_v2.2.pdf',
			self::NistSp800115 => 'https://csrc.nist.gov/pubs/sp/800/115/final',
			self::Osstmm => 'https://www.isecom.org/OSSTMM.3.pdf',
			self::Other => null,
		};
	}

	/**
	 * État de maintenance ; null pour « Autre », que l'outil ne connaît pas.
	 *
	 * @return MethodologyMaintenance|null
	 */
	public function maintenance(): ?MethodologyMaintenance
	{
		return match ($this) {
			self::Ptes => MethodologyMaintenance::Unmaintained,
			self::NistSp800115, self::Osstmm => MethodologyMaintenance::NotRevised,
			self::Other => null,
			default => MethodologyMaintenance::Active,
		};
	}

	/**
	 * Correspondance par défaut des phases internes avec celles de la
	 * méthodologie (11.13) ; une phase absente n'a pas d'équivalent décrit.
	 *
	 * @return array<string, string> Libellé de la méthodologie par code de phase interne.
	 */
	public function defaultPhaseMapping(): array
	{
		return match ($this) {
			self::Ptes => [
				PhaseCode::Reconnaissance->value => 'Intelligence Gathering, Threat Modeling',
				PhaseCode::Enumeration->value => 'Vulnerability Analysis',
				PhaseCode::Exploitation->value => 'Exploitation',
				PhaseCode::PostExploitation->value => 'Post Exploitation',
			],
			self::NistSp800115 => [
				PhaseCode::Reconnaissance->value => 'Discovery',
				PhaseCode::Enumeration->value => 'Discovery',
				PhaseCode::Exploitation->value => 'Attack',
				PhaseCode::PostExploitation->value => 'Attack',
			],
			default => [],
		};
	}

	/**
	 * Représentation d'une entrée du catalogue pour l'API.
	 *
	 * @return array<string, mixed>
	 */
	public function toCatalogEntry(): array
	{
		return [
			'code' => $this->value,
			'name' => $this->label(),
			'version' => $this->version(),
			'published' => $this->published(),
			'url' => $this->url(),
			'maintenance' => $this->maintenance()?->value,
			'phase_mapping' => (object) $this->defaultPhaseMapping(),
		];
	}
}
