# Story: Partage de CEK piloté par ACL

**ID:** ged-chiffree-5
**Epic:** ged-chiffree
**Sprint:** 7
**Status:** in-progress
**Points:** 5

## Context

En tant que chef de projet, je veux donner accès à un document à un collègue.

## Acceptance Criteria

- [ ] ACL accordée → demande de partage → notification aux détenteurs
- [ ] Ajout de l'entrée de trousseau côté client
- [ ] Partage groupé par test à l'affectation d'un membre : une seule demande, traitée par le navigateur d'un détenteur (13.05)
- [ ] Document visible mais non déchiffrable tant que le partage n'est pas fait
- [ ] Vérification des empreintes de clés hors bande

## Technical Notes

Dépend de ged-chiffree-4 et identite-5.

Décisions du 2026-12-14 : les demandes de partage sont une table, présentée aux détenteurs dans un encadré « Partages à traiter » de l'écran Documents, avec un compteur dans le menu du test (exploitation-1 en fera des notifications) ; chaque partage est confirmé par un détenteur, qui voit le bénéficiaire et l'empreinte de sa clé à vérifier hors bande ; une seule confirmation couvre tous les documents du test pour un membre affecté plus tard.

## Definition of Done

- [ ] Tests written first cover the acceptance criteria
- [ ] Code review and verification loop passed
- [ ] Code merged to main
