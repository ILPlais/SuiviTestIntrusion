# Story: Téléversement chiffré

**ID:** ged-chiffree-3
**Epic:** ged-chiffree
**Sprint:** 7
**Status:** done
**Points:** 5

## Context

En tant que testeur, je veux déposer une preuve chiffrée.

## Acceptance Criteria

- [x] CEK aléatoire, chiffrement local, trousseau initial : équipe du test (auteur, chef de projet, testeurs affectés), client final exclu (13.05)
- [x] Stockage hors base sur le disque local (disque Laravel `ged`), chemin `{tenant}/{test}/{yyyy}/{mm}/{uuid}.bin` ; S3 dans [[ged-chiffree-10]]
- [x] Lien vers un ou plusieurs objets métier
- [x] Classe de rate limiting Écriture lourde appliquée

## Technical Notes

Dépend de ged-chiffree-1 et engagement-9 (équipe du test). Trousseau d'équipe : [[13.05 Trousseau d'équipe et départ d'un utilisateur]].

## Definition of Done

- [x] Tests written first cover the acceptance criteria
- [x] Code review and verification loop passed
- [x] Code merged to main
