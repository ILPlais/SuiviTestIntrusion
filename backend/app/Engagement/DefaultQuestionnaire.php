<?php

namespace App\Engagement;

use Illuminate\Support\Facades\DB;

/**
 * Catalogue initial du questionnaire d'engagement (engagement-3, 11.05).
 *
 * Chaque organisation en reçoit une copie à sa création ; son administrateur
 * la modifie ensuite (ajouter, masquer, réordonner, type de réponse,
 * condition d'affichage). Les conditions de ce catalogue citent des clés de
 * questions, traduites en identifiants à la copie.
 *
 * Rubriques ouvertes au client (décision de Lionel) : contacts d'urgence,
 * équipements fragiles et horaires interdits ; le chef de projet relit et
 * peut tout modifier.
 *
 * Suggestions (bandeau indicatif, aucune activation enregistrée) : une
 * question ou une option porte le sous-module du périmètre qu'une réponse
 * positive suggère (network, applications, cloud, physical, radio, social).
 */
final class DefaultQuestionnaire
{
	/**
	 * Rubriques du catalogue initial, dans l'ordre.
	 *
	 * Question : [clé, libellé, type, options, ouverte au client, aide,
	 * condition, sous-module suggéré]. Une option : [valeur, libellé,
	 * sous-module suggéré]. Une condition : ['question' => clé, 'in' =>
	 * valeurs] ou ['test_type' => types de test].
	 *
	 * @return list<array{title: string, module?: string, condition?: array<string, mixed>, questions: list<array{0: string, 1: string, 2: string, 3?: list<array{0: string, 1: string, 2?: string}>|null, 4?: bool, 5?: string|null, 6?: array<string, mixed>|null, 7?: string|null}>}>
	 */
	public static function sections(): array
	{
		$yes = ['question' => '', 'in' => ['yes']];

		return [
			['title' => 'Test d’intrusion', 'questions' => [
				['why', 'Pourquoi avez-vous besoin d’un test d’intrusion sur votre environnement ?', 'long_text'],
				['type', 'Quel type de test d’intrusion est demandé ?', 'choice', [['red_team', 'Red Team'], ['black_box', 'Boîte noire'], ['grey_box', 'Boîte grise'], ['white_box', 'Boîte blanche']]],
				['exposure', 'Le test est-il interne ou externe ?', 'choice', [['internal', 'Interne'], ['external', 'Externe']]],
				['scope', 'Quel est le périmètre du test ?', 'multi_choice', [['sites', 'Sites physiques', 'physical'], ['ip_ranges', 'Plages d’adresses IP', 'network'], ['applications', 'Applications', 'applications'], ['cloud', 'Ressources cloud et SaaS', 'cloud']]],
				['exclusions', 'Quelles sont les exclusions du test ?', 'long_text'],
				['forbidden_hours', 'Y a-t-il des horaires à exclure pendant l’énumération ou l’exploitation ?', 'long_text', null, true, 'Plages interdites, jours fériés, périodes de clôture…'],
				['availability', 'Certains équipements ont-ils des obligations de disponibilité ? Lesquels ?', 'long_text'],
				['equipment_loan', 'Un prêt de matériel interne est-il prévu ? (poste utilisateur, carte à puce…)', 'long_text'],
			]],
			['title' => 'Contexte d’intrusion', 'questions' => [
				['context', 'Quel est le contexte prévu ? (stagiaire malveillant, ancien collaborateur…)', 'long_text'],
				['motivation', 'Quelles seraient les motivations de l’attaquant ?', 'long_text'],
				['skills', 'Quelles sont les compétences supposées de l’attaquant ?', 'long_text'],
			]],
			['title' => 'Systèmes et réseaux', 'module' => 'network', 'questions' => [
				['fragile', 'Y a-t-il des équipements fragiles ou sauvegardés à ménager ?', 'long_text', null, true, 'Systèmes qui tombent souvent en panne, systèmes d’exploitation anciens ou non mis à jour.'],
				['third_party', 'Des équipements appartiennent-ils à un tiers ? (à inclure au contrat)', 'long_text'],
				['unmanaged', 'Des équipements ne sont-ils ni maîtrisés ni sauvegardés ? (pas de retour arrière possible)', 'long_text'],
				['data_loss', 'Des équipements ont-ils des pertes de données inadmissibles ?', 'long_text'],
				['security_devices', 'Des équipements de sécurité risquent-ils de bloquer ou de signaler l’intrusion ?', 'long_text'],
				['wifi', 'Des réseaux Wi-Fi font-ils partie du périmètre ?', 'yes_no', null, false, null, null, 'radio'],
				['radio', 'Des réseaux radio, Bluetooth ou RFID font-ils partie du périmètre ?', 'yes_no', null, false, null, null, 'radio'],
			]],
			['title' => 'Applications', 'module' => 'applications', 'condition' => ['question' => 'scope', 'in' => ['applications']], 'questions' => [
				['apps', 'Quelles applications web, API ou mobiles sont concernées ? (URL, identifiant de paquet, version)', 'long_text'],
				['environment', 'Sur quel environnement se déroule le test ?', 'choice', [['production', 'Production'], ['staging', 'Préproduction'], ['acceptance', 'Recette']]],
				['real_data', 'Les données de cet environnement sont-elles réelles ?', 'yes_no'],
				['accounts', 'Des comptes de test sont-ils fournis ? Pour quels rôles ?', 'long_text', null, false, 'Ne saisissez ici aucun mot de passe : les secrets se déposent chiffrés dans le périmètre.'],
				['documentation', 'Quelle documentation est fournie ?', 'multi_choice', [['openapi', 'OpenAPI'], ['graphql', 'GraphQL'], ['postman', 'Collection Postman'], ['source', 'Code source']]],
				['mobile', 'Applications mobiles : binaire fourni ou magasins ? Plateformes et versions minimales ?', 'long_text'],
				['waf', 'Un WAF, un anti-bot ou une limite de débit protège-t-il l’application ? Faut-il ajouter les testeurs en liste blanche ?', 'long_text'],
				['excluded_functions', 'Des fonctions sont-elles exclues ? (paiement, envoi réel de courriels ou de SMS, suppression de données…)', 'long_text'],
				['host_agreement', 'L’hébergeur ou l’éditeur doit-il être prévenu ou donner son accord ?', 'long_text'],
			]],
			['title' => 'Cloud et SaaS', 'module' => 'cloud', 'condition' => ['question' => 'scope', 'in' => ['cloud']], 'questions' => [
				['providers', 'Quels fournisseurs (AWS, Azure, GCP, autre) et quels comptes, abonnements ou projets ?', 'long_text'],
				['regions', 'Quelles régions et quels services sont inclus ou exclus ?', 'long_text'],
				['cloud_mode', 'Le test porte-t-il sur la configuration ou sur l’exposition externe ? Quel accès est fourni ?', 'long_text'],
				['identity', 'Des tenants d’identité (Entra ID / Microsoft 365, Google Workspace) font-ils partie du périmètre ?', 'long_text'],
				['containers', 'Des clusters Kubernetes, registres de conteneurs ou chaînes CI/CD font-ils partie du périmètre ?', 'long_text'],
				['saas', 'Des services SaaS tiers sont-ils inclus ? Leur éditeur autorise-t-il les tests ?', 'long_text'],
				['provider_policy', 'La politique de test du fournisseur est-elle respectée ? (préavis, services interdits, déni de service exclu)', 'yes_no'],
				['cost', 'Y a-t-il des contraintes de coût ? (facturation à l’usage, mise à l’échelle automatique)', 'long_text'],
			]],
			['title' => 'Attaque physique', 'module' => 'physical', 'condition' => ['test_type' => ['red_team']], 'questions' => [
				['sites', 'Combien de sites sont inclus dans le périmètre ?', 'number'],
				['shared', 'L’emplacement est-il une installation partagée ?', 'yes_no', null, false, null, null, 'physical'],
				['floors_count', 'Combien d’étages sont dans le périmètre ?', 'number', null, false, null, ['question' => 'shared'] + $yes],
				['floors', 'Quels étages sont dans le périmètre ?', 'text', null, false, null, ['question' => 'shared'] + $yes],
				['guards', 'Des gardes de sécurité devront-ils être contournés ?', 'yes_no'],
				['guards_third_party', 'Les agents de sécurité sont-ils employés par une tierce partie ?', 'yes_no', null, false, null, ['question' => 'guards'] + $yes],
				['lockpicking', 'Le crochetage ou l’attaque matérielle sont-ils autorisés ?', 'yes_no'],
				['theft', 'Le vol de matériel fait-il partie des pratiques autorisées ?', 'yes_no'],
				['theft_list', 'Tout matériel, ou seulement une liste autorisée ? Laquelle ?', 'long_text', null, false, null, ['question' => 'theft'] + $yes],
			]],
			['title' => 'Ingénierie sociale', 'module' => 'social', 'questions' => [
				['social', 'L’ingénierie sociale est-elle autorisée ?', 'yes_no', null, false, null, null, 'social'],
				['allowed_emails', 'Liste des adresses de courriel autorisées', 'long_text', null, false, null, ['question' => 'social'] + $yes],
				['forbidden_emails', 'Liste des adresses de courriel interdites', 'long_text', null, false, null, ['question' => 'social'] + $yes],
				['phones', 'Numéros de téléphone à cibler', 'long_text', null, false, null, ['question' => 'social'] + $yes],
				['physical_access', 'L’ingénierie sociale vise-t-elle un accès physique non autorisé ?', 'yes_no', null, false, null, ['question' => 'social'] + $yes],
				['targets', 'Combien de personnes sont ciblées ?', 'number', null, false, null, ['question' => 'physical_access'] + $yes],
			]],
			['title' => 'Managers', 'questions' => [
				['managers_aware', 'Les managers savent-ils qu’un test va être exécuté ?', 'yes_no'],
				['critical_data', 'Quelle donnée créerait le plus grand risque si elle était exposée, corrompue ou supprimée ?', 'long_text'],
				['announced', 'Le test est-il annoncé ou secret pour les utilisateurs du périmètre ?', 'choice', [['announced', 'Annoncé'], ['secret', 'Secret']]],
			]],
			['title' => 'Rapport final', 'questions' => [
				['presentation', 'Une présentation du rapport final sera-t-elle faite ?', 'yes_no'],
				['evidence', 'Le rapport contiendra-t-il les preuves récoltées ou seulement un résumé ?', 'choice', [['evidence', 'Les preuves'], ['summary', 'Un résumé']]],
			]],
			['title' => 'Clause de non-responsabilité', 'questions' => [
				['disclaimer', 'J’ai pris connaissance des risques possibles pendant les tests et des limites des résultats.', 'acknowledgement', null, true, 'Les tests peuvent perturber les systèmes du périmètre. Malgré les tests effectués, des failles peuvent ne pas être détectées (failles inconnues, hors périmètre, etc.) : les résultats ne garantissent ni l’exactitude ni l’exhaustivité.'],
			]],
			['title' => 'Contacts d’urgence', 'questions' => [
				['emergency', 'En cas de problème majeur pendant les tests, qui faut-il contacter impérativement ?', 'long_text', null, true, 'Nom, fonction, téléphone et plages où chaque personne est joignable.'],
			]],
		];
	}

	/**
	 * Copie le catalogue initial dans une organisation : rubriques puis
	 * questions, conditions traduites des clés vers les identifiants.
	 *
	 * Écrit par le constructeur de requêtes, pour servir aussi dans une
	 * migration (organisations existantes).
	 *
	 * @param string $tenantId Organisation qui reçoit la copie.
	 * @return void
	 */
	public static function copyTo(string $tenantId): void
	{
		DB::transaction(function () use ($tenantId): void {
			$now = now();
			/** @var array<string, int> $ids Clé de question → identifiant. */
			$ids = [];
			foreach (self::sections() as $position => $section) {
				$sectionId = (int) DB::table('questionnaire_sections')->insertGetId([
					'tenant_id' => $tenantId,
					'title' => $section['title'],
					'module' => $section['module'] ?? null,
					'position' => $position + 1,
					'hidden' => false,
					'condition' => isset($section['condition']) ? json_encode(self::resolve($section['condition'], $ids)) : null,
					'created_at' => $now,
					'updated_at' => $now,
				]);
				foreach ($section['questions'] as $index => $question) {
					$options = isset($question[3]) ? array_map(fn (array $option) => array_filter([
						'value' => $option[0],
						'label' => $option[1],
						'suggests' => $option[2] ?? null,
					], fn ($value) => $value !== null), $question[3]) : null;
					$ids[$question[0]] = (int) DB::table('questionnaire_questions')->insertGetId([
						'tenant_id' => $tenantId,
						'section_id' => $sectionId,
						'label' => $question[1],
						'answer_type' => $question[2],
						'options' => $options === null ? null : json_encode($options),
						'client_editable' => $question[4] ?? false,
						'help' => $question[5] ?? null,
						'condition' => isset($question[6]) ? json_encode(self::resolve($question[6], $ids)) : null,
						'suggests' => $question[7] ?? null,
						'position' => $index + 1,
						'hidden' => false,
						'created_at' => $now,
						'updated_at' => $now,
					]);
				}
			}
		});
	}

	/**
	 * Traduit la clé de question d'une condition en identifiant ; la question
	 * citée précède toujours celle qui en dépend.
	 *
	 * @param array<string, mixed> $condition Condition du catalogue.
	 * @param array<string, int> $ids Identifiants déjà créés, par clé.
	 * @return array<string, mixed>
	 */
	private static function resolve(array $condition, array $ids): array
	{
		if (isset($condition['question'])) {
			$condition['question'] = $ids[(string) $condition['question']];
		}

		return $condition;
	}
}
