<?php

/**
 * Réglages propres à SuiviTestIntrusion, hors API REST (config/api.php).
 */
return [

	/*
	| Authentification des comptes locaux (13.03, identite-1). Les valeurs par
	| défaut sont celles de l'ADR ; elles se règlent à l'installation.
	*/
	'authentication' => [
		// Échecs consécutifs à partir desquels chaque tentative impose un délai croissant.
		'slowdown_after' => (int) env('AUTH_SLOWDOWN_AFTER', 5),
		// Délai maximal entre deux tentatives pendant le ralentissement (secondes).
		'slowdown_max_seconds' => (int) env('AUTH_SLOWDOWN_MAX_SECONDS', 240),
		// Échecs consécutifs qui verrouillent le compte, et durée du verrouillage (minutes).
		'lockout_failures' => (int) env('AUTH_LOCKOUT_FAILURES', 10),
		'lockout_minutes' => (int) env('AUTH_LOCKOUT_MINUTES', 15),
		// Durée de validité d'un lien d'activation ou d'invitation (heures, 72 selon 11.06).
		'activation_hours' => (int) env('AUTH_ACTIVATION_HOURS', 72),
		// Durée de validité d'un lien de réinitialisation du mot de passe (heures, identite-7).
		'reset_hours' => (int) env('AUTH_RESET_HOURS', 24),
		// Double authentification imposée à tous les comptes (identite-3, politique d'instance).
		'two_factor_required' => (bool) env('AUTH_TWO_FACTOR_REQUIRED', false),
	],

	/*
	| Coffre de clés dans le navigateur (ged-chiffree-2, 12.01 §4.3, 13.04) : la
	| clé privée déchiffrée est effacée (Worker crypto arrêté) après ce nombre de
	| minutes sans clic ni frappe, et dès que le navigateur met l'onglet en veille.
	*/
	'vault' => [
		'idle_minutes' => (int) env('VAULT_IDLE_MINUTES', 30),
	],

	/*
	| Journal d'audit (identite-6, 11.02). Les événements plus anciens que la
	| rétention sont purgés chaque jour par `php artisan model:prune` (service
	| scheduler) ; 0 conserve tout. Une année par défaut : assez pour retracer
	| une campagne et ses retests.
	*/
	'audit' => [
		'retention_days' => (int) env('AUDIT_RETENTION_DAYS', 365),
	],

	/*
	| GED chiffrée (ged-chiffree-3, 13.01, 13.06) : taille maximale d'un fichier
	| en clair (100 Mio par défaut), taille d'une partie envoyée (16 Mio, preuve
	| de faisabilité de 13.01) et durée de vie d'une session de téléversement
	| abandonnée avant sa purge, types acceptés (ged-chiffree-7, 13.08). Les
	| blobs vont sur le disque « ged ».
	*/
	'ged' => [
		'max_file_size' => (int) env('GED_MAX_FILE_SIZE', 100 * 1024 * 1024),
		'part_size' => 16 * 1024 * 1024,
		'pending_hours' => (int) env('GED_PENDING_HOURS', 24),
		// Types réels acceptés (13.08), reconnus par le navigateur sur les
		// premiers octets du fichier ; liste par défaut de 11.11.
		'allowed_types' => array_values(array_filter(array_map('trim', explode(',', (string) env(
			'GED_ALLOWED_TYPES',
			'image/png,image/jpeg,image/webp,image/gif,application/pdf,text/plain,text/csv,application/zip,application/gzip,application/vnd.tcpdump.pcap,application/octet-stream',
		))))),
	],

	/*
	| Exécutions d'outils (deroulement-6, 11.08 « Affichage ») : au-delà de cette
	| taille en octets (1 Mio par défaut), la sortie déchiffrée s'affiche tronquée
	| dans le navigateur ; le texte complet reste téléchargeable. Un fichier
	| importé (Nmap XML, deroulement-7) est refusé au-delà de `import_max_size`
	| octets (20 Mio par défaut), avant son analyse.
	*/
	'executions' => [
		'display_limit' => (int) env('EXECUTIONS_DISPLAY_LIMIT', 1024 * 1024),
		'import_max_size' => (int) env('EXECUTIONS_IMPORT_MAX_SIZE', 20 * 1024 * 1024),
	],

];
