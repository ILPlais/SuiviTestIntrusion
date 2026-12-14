# Story: Téléversement chiffré

**ID:** ged-chiffree-3
**Epic:** ged-chiffree
**Sprint:** 7
**Status:** in-progress
**Points:** 5

## Context

En tant que testeur, je veux déposer une preuve chiffrée.

## Acceptance Criteria

- [ ] CEK aléatoire, chiffrement local, trousseau initial : équipe du test (auteur, chef de projet, testeurs affectés), client final exclu (13.05)
- [ ] Stockage hors base sur le disque local (disque Laravel `ged`), chemin `{tenant}/{test}/{yyyy}/{mm}/{uuid}.bin` ; S3 dans [[ged-chiffree-10]]
- [ ] Lien vers un ou plusieurs objets métier
- [ ] Classe de rate limiting Écriture lourde appliquée

## Technical Notes

Dépend de ged-chiffree-1 et engagement-9 (équipe du test). Trousseau d'équipe : [[13.05 Trousseau d'équipe et départ d'un utilisateur]].

## Definition of Done

- [ ] Tests written first cover the acceptance criteria
- [ ] Code review and verification loop passed
- [ ] Code merged to main
