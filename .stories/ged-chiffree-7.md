# Story: Validation des fichiers et antivirus

**ID:** ged-chiffree-7
**Epic:** ged-chiffree
**Sprint:** 8
**Status:** in-progress
**Points:** 3

## Context

En tant qu'exploitant, je veux bloquer les fichiers dangereux (12.01 Rapport d'analyse du CDC §4.5).

## Acceptance Criteria

- [ ] Vrai type déterminé dans le navigateur sur les magic bytes, avant chiffrement, et vérifié contre la liste MIME paramétrable de l'instance ; extension contradictoire refusée
- [ ] Exécutables et charges (PE, ELF, Mach-O, MSI, scripts, JAR, raccourcis) détectés et refusés par défaut
- [ ] Paramètre de l'organisation, désactivé par défaut et audité, qui les autorise : confirmation explicite au dépôt et étiquette « Contenu potentiellement malveillant » sur le document
- [ ] Pas d'antivirus ([[13.08 Contrôle des fichiers face au chiffrement de bout en bout]]) ; refus signalés au serveur et audités, type et indicateur revérifiés côté serveur
- [ ] Taille maximale paramétrable, 100 Mio par défaut, contrôlée avant chiffrement puis sur la taille chiffrée ([[13.06 Infrastructure, e-mail et sécurité HTTP]])
- [ ] Téléchargement en `application/octet-stream` ; aperçus limités aux images matricielles et au texte, jamais pour un contenu étiqueté

## Technical Notes

Dépend de ged-chiffree-3. Décidé le 2026-12-15 ([[13.08 Contrôle des fichiers face au chiffrement de bout en bout]]) : contrôles dans le navigateur seuls, sans ClamAV (ni sur le serveur, qui verrait le clair, ni en WebAssembly, pour le poids des signatures) ; exécutables refusés par défaut, autorisables par organisation.

## Definition of Done

- [ ] Tests written first cover the acceptance criteria
- [ ] Code review and verification loop passed
- [ ] Code merged to main
