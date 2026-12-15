<?php

use App\Ged\KeyringDeparture;
use App\Models\AuditEvent;
use App\Models\Document;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
	$this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Purge quotidienne du journal d'audit selon la rétention (identite-6, suivi.audit.retention_days).
Schedule::command('model:prune', ['--model' => [AuditEvent::class]])->daily();

// Purge horaire des dépôts GED inachevés (ged-chiffree-3, suivi.ged.pending_hours).
Artisan::command('suivi:purge-uploads', function () {
	$purged = Document::purgeAbandonedUploads();
	$this->info("🧹 {$purged} dépôt(s) inachevé(s) purgé(s).");
})->purpose('Purge les sessions de téléversement de la GED abandonnées');
Schedule::command('suivi:purge-uploads')->hourly();

// Relance quotidienne des rechiffrements en attente depuis plus de 24 h
// (ged-chiffree-9) : la demande s'ouvre à tous les détenteurs.
Artisan::command('suivi:remind-reencryptions', function (KeyringDeparture $departure) {
	$reminded = $departure->remind();
	$this->info("🔔 {$reminded} demande(s) de rechiffrement relancée(s).");
})->purpose('Relance les demandes de rechiffrement en attente');
Schedule::command('suivi:remind-reencryptions')->daily();

// Purge quotidienne des preuves arrivées à échéance de rétention (ged-chiffree-8, 11.11).
Artisan::command('suivi:purge-retention', function () {
	$purged = Document::purgeExpired();
	$this->info("🧹 {$purged} document(s) purgé(s) à l'échéance de rétention.");
})->purpose('Purge les preuves dont la durée de rétention est échue');
Schedule::command('suivi:purge-retention')->daily();
