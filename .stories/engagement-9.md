# Story: Affectation des membres d'un test

**ID:** engagement-9
**Epic:** engagement
**Sprint:** 7
**Status:** in-progress
**Points:** 3

## Context

En tant que chef de projet, je veux affecter des testeurs et des chefs de projet à un test, pour former l'équipe qui détient les CEK de ses contenus chiffrés ([[13.05 Trousseau d'équipe et départ d'un utilisateur]]).

## Acceptance Criteria

- [ ] Table `test_members` (test, utilisateur, rôle dans le test) ; l'auteur et le chef de projet créateur y entrent à la création du test
- [ ] Seuls les chefs de projet et testeurs de l'organisation du test sont affectables ; le client final ne l'est jamais
- [ ] API : liste, affectation et désaffectation, réservées au chef de projet de l'organisation et à l'administrateur ; clés publiques et empreintes de l'équipe fournies pour le chiffrement
- [ ] Petit écran sur la fiche du test : liste de l'équipe, ajout et retrait
- [ ] Affectation et désaffectation auditées

## Technical Notes

Dépend de engagement-2 et ged-chiffree-1. Décidée le 2026-12-14 (option « Affectation par test ») : aucune affectation par test n'existait, alors que 13.05 chiffre pour « l'auteur, le chef de projet et les testeurs affectés ».

Le partage groupé déclenché par une affectation relève de [[ged-chiffree-5]] ; les règles de désaffectation sur les trousseaux, de [[ged-chiffree-9]].

## Definition of Done

- [ ] Tests written first cover the acceptance criteria
- [ ] Code review and verification loop passed
- [ ] Code merged to main
