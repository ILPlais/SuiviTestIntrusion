# Story: Stockage S3-compatible des preuves

**ID:** ged-chiffree-10
**Epic:** ged-chiffree
**Sprint:** unassigned
**Status:** todo
**Points:** 3

## Context

En tant qu'exploitant, je veux stocker les blobs chiffrés de la GED sur un stockage objet S3-compatible plutôt que sur le disque local, au choix à l'installation ([[11.11 Documents et chiffrement]], Organisation du stockage).

## Acceptance Criteria

- [ ] Disque `ged` configurable en S3 (point d'accès, région, compartiment, clés) par variables d'environnement ; local par défaut
- [ ] Même convention de chemin `{tenant}/{test}/{yyyy}/{mm}/{uuid}.bin`
- [ ] Téléversement et téléchargement en flux, sans charger le blob en mémoire du serveur
- [ ] Documentation d'installation (13.06) et test d'intégration contre un S3 compatible (MinIO ou équivalent)

## Technical Notes

Dépend de ged-chiffree-3. Décidée le 2026-12-14 (option « Local seulement ») : ged-chiffree-3 ne livre que le disque local ; le S3 passe dans cette story (dépendance `league/flysystem-aws-s3-v3`).

## Definition of Done

- [ ] Tests written first cover the acceptance criteria
- [ ] Code review and verification loop passed
- [ ] Code merged to main
