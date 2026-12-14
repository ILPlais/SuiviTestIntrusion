# Story: Téléchargement et déchiffrement

**ID:** ged-chiffree-4
**Epic:** ged-chiffree
**Sprint:** 7
**Status:** done
**Points:** 3

## Context

En tant qu'utilisateur autorisé, je veux consulter une preuve.

## Acceptance Criteria

- [x] Déchiffrement local de la CEK puis du fichier
- [x] Vérification du hash du ciphertext
- [x] Aperçu en ligne limité aux images PNG, JPEG, WebP et GIF et au texte ; autres types téléchargés seulement (13.04)

## Technical Notes

Dépend de ged-chiffree-3.

Règles d'aperçu et de téléchargement : [[13.04 Protection de la clé privée contre le XSS]].

## Definition of Done

- [x] Tests written first cover the acceptance criteria
- [x] Code review and verification loop passed
- [x] Code merged to main
