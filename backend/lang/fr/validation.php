<?php

/**
 * Messages de validation en français (13.07).
 *
 * Seules les règles utilisées par l'API figurent ici ; chaque story qui
 * emploie une nouvelle règle ajoute son message. Une règle sans message
 * afficherait sa clé (« validation.xxx ») : les tests le détectent.
 */
return [
	'array' => 'Le champ :attribute doit être une liste.',
	'boolean' => 'Le champ :attribute doit être vrai ou faux.',
	'date' => 'Le champ :attribute n\'est pas une date valide.',
	'email' => 'Le champ :attribute doit être une adresse e-mail valide.',
	'enum' => 'La valeur du champ :attribute n\'est pas autorisée.',
	'in' => 'La valeur du champ :attribute n\'est pas autorisée.',
	'integer' => 'Le champ :attribute doit être un nombre entier.',
	'max' => [
		'array' => 'Le champ :attribute ne peut pas contenir plus de :max éléments.',
		'file' => 'Le fichier :attribute ne peut pas dépasser :max kilo-octets.',
		'numeric' => 'Le champ :attribute ne peut pas être supérieur à :max.',
		'string' => 'Le champ :attribute ne peut pas dépasser :max caractères.',
	],
	'min' => [
		'array' => 'Le champ :attribute doit contenir au moins :min éléments.',
		'file' => 'Le fichier :attribute doit faire au moins :min kilo-octets.',
		'numeric' => 'Le champ :attribute doit être supérieur ou égal à :min.',
		'string' => 'Le champ :attribute doit contenir au moins :min caractères.',
	],
	'numeric' => 'Le champ :attribute doit être un nombre.',
	'required' => 'Le champ :attribute est obligatoire.',
	'string' => 'Le champ :attribute doit être une chaîne de caractères.',
	'unique' => 'La valeur du champ :attribute est déjà utilisée.',
	'uuid' => 'Le champ :attribute doit être un identifiant UUID valide.',

	// Messages propres aux paramètres des listes (ApiListQuery) et aux tests
	// d'intrusion (engagement-2).
	'custom' => [
		// Dépôt d'une preuve chiffrée (ged-chiffree-3).
		'cipher_size' => [
			'inconsistent' => 'La taille du fichier chiffré ne correspond pas à celle du fichier.',
		],
		'cipher_hash' => [
			'mismatch' => 'Le fichier reçu ne correspond pas au fichier chiffré : dépôt annulé, recommencez.',
		],
		// Contrôle des fichiers (ged-chiffree-7, 13.08).
		'mime' => [
			'not_allowed' => 'Ce type de fichier n\'est pas accepté dans la GED.',
		],
		'executable' => [
			'refused' => 'Les exécutables et les scripts ne sont pas acceptés par cette organisation.',
		],
		'confirm_malicious' => [
			'required' => 'Confirmez le dépôt de ce contenu potentiellement malveillant.',
		],
		// Départ d'un utilisateur (ged-chiffree-9, 11.11).
		'confirm_last_holder' => [
			'required' => 'Ce compte est le dernier détenteur de documents, qui deviendront illisibles : confirmez explicitement.',
		],
		'links' => [
			'foreign' => 'Un des objets liés n\'appartient pas à ce test.',
		],
		// Questionnaire d'engagement (engagement-3, 11.05).
		'options' => [
			'required_for_choices' => 'Une question à choix demande au moins une option.',
		],
		'condition' => [
			'self' => 'Une question ne peut pas dépendre d\'elle-même.',
		],
		'answers' => [
			'not_answerable' => 'Une des questions n\'existe pas dans ce questionnaire ou ne vous est pas ouverte.',
		],
		// Méthodologies d'un test (engagement-6, 11.13).
		'code' => [
			'methodology_taken' => 'Cette méthodologie est déjà déclarée pour ce test.',
		],
		'phase_mapping' => [
			'unknown_phase' => 'La correspondance cite une phase qui n\'appartient pas à ce test.',
		],
		'keyring' => [
			'holders_mismatch' => 'Le nouveau trousseau doit couvrir exactement les détenteurs restants du document.',
			'team_mismatch' => 'L\'équipe du test a changé pendant le dépôt : rechargez la page et recommencez.',
		],
		'part' => [
			'too_large' => 'Cette partie dépasse la taille annoncée du fichier chiffré.',
		],
		'user_id' => [
			// Même message pour un compte inconnu, étranger, client final ou déjà
			// membre : aucune énumération des comptes (engagement-9, 14.01).
			'not_assignable' => 'Ce compte ne peut pas être affecté à l\'équipe de ce test.',
			'not_grantable' => 'Ce compte ne peut pas recevoir l\'accès à ce document.',
			'not_revocable' => 'Ce compte n\'a pas d\'accès ouvert sur ce document.',
			'not_holder' => 'La propriété ne se transfère qu\'à un autre détenteur de la clé du document.',
		],
		'mode' => [
			'not_holder' => 'La révocation forte rechiffre le document dans votre navigateur : il faut en détenir la clé.',
		],
		'entries' => [
			'not_shareable' => 'Une entrée ne correspond à aucun document que vous pouvez partager à ce compte.',
		],
		'tenant_id' => [
			// Même message pour une organisation inconnue et une organisation
			// étrangère : aucune énumération des autres clients (11.06).
			'unknown' => 'L\'organisation choisie est introuvable.',
		],
		'reference' => [
			'unique' => 'Cette référence est déjà employée par un autre test de l\'organisation.',
		],
		'planned_end' => [
			'before_start' => 'La fin prévue ne peut pas précéder le début prévu.',
		],
		'planned' => [
			'range' => 'La date doit être comprise entre les années 2000 et 2099.',
		],
		'status' => [
			'unchanged' => 'Le test a déjà ce statut.',
			'already_fixed' => 'La correction de cette vulnérabilité est déjà déclarée ou vérifiée.',
		],
		'address' => [
			'ip_or_cidr' => 'L\'adresse doit être une adresse IPv4 ou IPv6, ou une plage CIDR (203.0.113.0/24).',
		],
		'parent_id' => [
			// Même message pour un objet inconnu, d'un autre test ou d'une autre organisation.
			'host' => 'L\'objet parent doit être une machine du périmètre de ce test.',
			'account' => 'Le compte se rattache à une machine ou à une application du périmètre de ce test.',
			'hosting' => 'L\'hébergement doit être une machine ou une ressource cloud du périmètre de ce test.',
		],
		'type' => [
			'module_inactive' => 'Ce sous-module du périmètre n\'est pas activé pour ce test.',
		],
		'modules' => [
			'in_use' => 'Un sous-module qui contient des objets du périmètre ne peut pas être désactivé : supprimez-les d\'abord.',
		],
		'port' => [
			'taken' => 'Ce port est déjà déclaré pour ce protocole sur cette machine.',
		],
		'phase_id' => [
			'of_test' => 'La phase doit être une phase de ce test.',
			'inactive' => 'Cette phase est désactivée pour ce test.',
		],
		// Phases et tâches du déroulement (deroulement-1).
		'phase' => [
			'default_name' => 'Le nom d\'une phase par défaut ne se modifie pas.',
			'in_use' => 'Une phase qui contient des tâches ou des vulnérabilités ne peut pas être désactivée.',
		],
		'vulnerability' => [
			'only_proof' => 'Cette vulnérabilité est la seule liée à une tâche au résultat « Vulnérable » (:tasks) : corrigez d\'abord le résultat ou les liens de la tâche.',
		],
		'task_links' => [
			// Même message pour une entité inconnue, d'un autre test ou d'une autre organisation.
			'objective' => 'Chaque objectif lié doit être un objectif de ce test.',
			'scope_object' => 'Chaque cible doit être un objet du périmètre de ce test.',
			'vulnerability' => 'Chaque vulnérabilité liée doit être une vulnérabilité de ce test.',
		],
		'execution_links' => [
			// Exécutions d'outils (deroulement-6) : même message pour une entité inconnue ou étrangère.
			'phase' => 'La phase doit être une phase de ce test.',
			'task' => 'Chaque tâche liée doit être une tâche de ce test.',
			'scope_object' => 'Chaque cible doit être un objet du périmètre de ce test.',
			'vulnerability' => 'Chaque vulnérabilité liée doit être une vulnérabilité de ce test.',
		],
		'excluded_targets' => [
			// Même message pour un objet inconnu, étranger, inclus ou qui n'est pas une machine.
			'not_excluded' => 'Chaque cible signalée doit être une machine exclue du périmètre de ce test.',
		],
		'tool_id' => [
			'of_tenant' => 'L\'outil doit figurer au catalogue de l\'organisation du test.',
		],
		'ended_at' => [
			'before_start' => 'La fin ne peut pas précéder le début.',
		],
		'mentions' => [
			// Commentaires d'équipe (deroulement-4) : même message pour un compte inconnu ou étranger.
			'not_member' => 'Chaque personne mentionnée doit être un membre de l\'équipe du test au compte actif.',
		],
		'user_ids' => [
			// Même message pour un compte inconnu, étranger ou désactivé : aucune énumération (14.01).
			'not_available' => 'Chaque assigné doit être un membre de l\'équipe du test au compte actif.',
		],
		'task_status' => [
			'transition' => 'Ce changement de statut n\'est pas possible depuis le statut actuel de la tâche.',
			'project_manager' => 'Seul le chef de projet vérifie une tâche ou rouvre une tâche vérifiée.',
			'reason' => 'Un motif est obligatoire pour bloquer ou abandonner une tâche, et un commentaire pour rouvrir une tâche vérifiée.',
			'result' => 'Le résultat est obligatoire pour terminer une tâche.',
			'closed' => 'Seule une tâche à faire, en cours ou bloquée peut être prise.',
		],
		'result' => [
			'vulnerable' => 'Le résultat « Vulnérable » exige au moins une vulnérabilité liée à la tâche.',
			'abandoned' => 'Une tâche abandonnée n\'a pas de résultat.',
		],
		'scope_object_ids' => [
			// Même message pour un objet inconnu, d'un autre test ou d'une autre organisation.
			'of_test' => 'Le composant doit être un objet du périmètre de ce test.',
		],
		'cvss_vector' => [
			'invalid' => 'Le vecteur doit être un vecteur CVSS v3.1 complet (CVSS:3.1/AV:…/A:…), sans métrique temporelle ni environnementale.',
		],
		'cve_ids.*' => [
			'regex' => 'Un identifiant CVE s\'écrit CVE-AAAA-NNNN.',
		],
		'cwe_ids.*' => [
			'regex' => 'Un identifiant CWE s\'écrit CWE-NNN.',
		],
		'resources.*' => [
			'url' => 'Une ressource doit être une adresse web (http ou https).',
		],
		'retest_result' => [
			'required_if' => 'Le résultat du retest est obligatoire pour marquer la correction vérifiée.',
		],
		'sort' => [
			'in' => 'Le tri n\'est pas autorisé sur ce champ.',
		],
		'filter' => [
			'array' => 'Un des filtres demandés n\'est pas autorisé.',
		],
		'cursor' => [
			'invalid' => 'Le curseur est invalide ou ne correspond pas au tri demandé.',
		],
	],

	// Noms des champs dans les messages.
	'attributes' => [
		'tenant_id' => 'organisation',
		'reference' => 'référence',
		'title' => 'titre',
		'exposure' => 'exposition',
		'status' => 'statut',
		'planned_start' => 'début prévu',
		'planned_end' => 'fin prévue',
		'comment' => 'commentaire',
		'label' => 'libellé',
		'included' => 'inclusion',
		'constraints' => 'contraintes',
		'parent_id' => 'objet parent',
		'address' => 'adresse',
		'hostname' => 'nom de la machine',
		'operating_system' => 'système d\'exploitation',
		'protocol' => 'protocole',
		'port' => 'port',
		'name' => 'nom',
		'version' => 'version',
		'username' => 'identifiant',
		'role_description' => 'rôle',
		'kind' => 'type',
		'locator' => 'URL ou identifiant de paquet',
		'environment' => 'environnement',
		'platforms' => 'plateformes',
		'documentation' => 'documentation fournie',
		'excluded_functions' => 'fonctions exclues',
		'provider' => 'fournisseur',
		'identifier' => 'identifiant',
		'regions' => 'régions',
		'services_included' => 'services inclus',
		'services_excluded' => 'services exclus',
		'access' => 'accès fourni',
		'authorization_reference' => 'référence de l\'autorisation',
		'authorization_date' => 'date de l\'autorisation',
		'cost_constraints' => 'contraintes de coût',
		'modules' => 'sous-modules',
		'description' => 'description',
		'phase_id' => 'phase',
		'active' => 'activation',
		'reason' => 'motif',
		'result' => 'résultat',
		'time_spent' => 'temps passé',
		'objective_ids' => 'objectifs',
		'scope_object_ids' => 'cibles',
		'vulnerability_ids' => 'vulnérabilités',
		'user_ids' => 'assignés',
		'body' => 'texte',
		'mentions' => 'mentions',
		'tool_id' => 'outil',
		'tool_version' => 'version',
		'started_at' => 'début',
		'ended_at' => 'fin',
		'command_language' => 'langage de la commande',
		'output_language' => 'langage de la sortie',
		'task_ids' => 'tâches',
		'import_format' => 'format d\'import',
		'import_name' => 'nom du fichier importé',
		'url' => 'lien',
	],
];
