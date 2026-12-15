<?php

return [

	/*
	|--------------------------------------------------------------------------
	| Default Filesystem Disk
	|--------------------------------------------------------------------------
	|
	| Here you may specify the default filesystem disk that should be used
	| by the framework. The "local" disk, as well as a variety of cloud
	| based disks are available to your application for file storage.
	|
	*/

	'default' => env('FILESYSTEM_DISK', 'local'),

	/*
	|--------------------------------------------------------------------------
	| Filesystem Disks
	|--------------------------------------------------------------------------
	|
	| Below you may configure as many filesystem disks as necessary, and you
	| may even configure multiple disks for the same driver. Examples for
	| most supported storage drivers are configured here for reference.
	|
	| Supported drivers: "local", "ftp", "sftp", "s3"
	|
	*/

	'disks' => [

		'local' => [
			'driver' => 'local',
			'root' => storage_path('app/private'),
			'serve' => true,
			'throw' => false,
			'report' => false,
		],

		// Blobs chiffrés de la GED (ged-chiffree-3, 11.11) : hors base, jamais servis
		// directement. Disque local par défaut ; GED_STORAGE_DRIVER=s3 le place sur
		// un stockage objet S3-compatible (ged-chiffree-10, 13.06), même convention
		// de chemin {tenant}/{test}/{yyyy}/{mm}/{uuid}.bin.
		'ged' => env('GED_STORAGE_DRIVER', 'local') === 's3' ? [
			'driver' => 's3',
			'key' => env('GED_S3_KEY'),
			'secret' => env('GED_S3_SECRET'),
			'region' => env('GED_S3_REGION', 'us-east-1'),
			'bucket' => env('GED_S3_BUCKET'),
			// Point d'accès d'un S3 compatible (MinIO, Garage, Ceph…) ; vide pour AWS.
			'endpoint' => env('GED_S3_ENDPOINT') ?: null,
			// Adressage par chemin (http://hôte/compartiment), attendu par MinIO.
			'use_path_style_endpoint' => (bool) env('GED_S3_PATH_STYLE', true),
			// Préfixe facultatif, pour partager un compartiment.
			'root' => env('GED_S3_PREFIX', ''),
			'visibility' => 'private',
			'throw' => true,
			'report' => false,
		] : [
			'driver' => 'local',
			// Variable vide dans .env : dossier par défaut.
			'root' => env('GED_STORAGE_PATH') ?: storage_path('app/ged'),
			'serve' => false,
			'throw' => true,
			'report' => false,
		],

		// Dépôts en cours de la GED (ged-chiffree-10) : les parties s'assemblent
		// toujours sur le disque local du serveur, où la taille et le SHA-256 sont
		// vérifiés, avant l'écriture en flux du blob sur le disque « ged ». Un
		// stockage objet n'accepte pas l'ajout en fin de fichier.
		'ged_staging' => [
			'driver' => 'local',
			'root' => env('GED_STAGING_PATH') ?: storage_path('app/ged-staging'),
			'serve' => false,
			'throw' => true,
			'report' => false,
		],

		'public' => [
			'driver' => 'local',
			'root' => storage_path('app/public'),
			'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
			'visibility' => 'public',
			'throw' => false,
			'report' => false,
		],

		's3' => [
			'driver' => 's3',
			'key' => env('AWS_ACCESS_KEY_ID'),
			'secret' => env('AWS_SECRET_ACCESS_KEY'),
			'region' => env('AWS_DEFAULT_REGION'),
			'bucket' => env('AWS_BUCKET'),
			'url' => env('AWS_URL'),
			'endpoint' => env('AWS_ENDPOINT'),
			'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
			'throw' => false,
			'report' => false,
		],

	],

	/*
	|--------------------------------------------------------------------------
	| Symbolic Links
	|--------------------------------------------------------------------------
	|
	| Here you may configure the symbolic links that will be created when the
	| `storage:link` Artisan command is executed. The array keys should be
	| the locations of the links and the values should be their targets.
	|
	*/

	'links' => [
		public_path('storage') => storage_path('app/public'),
	],

];
