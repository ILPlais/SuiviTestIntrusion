# Story: Mise à jour des dépendances (avis de sécurité)

**ID:** socle-10
**Epic:** socle
**Sprint:** 9
**Status:** in-progress
**Points:** 2

## Context

En tant qu'administrateur de l'instance, je veux des dépendances sans faille connue : `composer audit` signale 25 avis antérieurs sur 7 paquets (guzzle, laravel/framework, league/commonmark, nesbot/carbon, symfony/http-kernel, symfony/mailer, symfony/routing) et `npm audit` des avis sur la SPA.

## Acceptance Criteria

- [ ] Dépendances PHP mises à jour dans leurs contraintes (correctifs et versions mineures) : `composer audit` ne signale plus d'avis
- [ ] Dépendances de la SPA mises à jour : `npm audit --omit=dev` ne signale plus d'avis, ou chaque avis restant est justifié
- [ ] Audit des dépendances PHP et npm exécuté par la CI, qui échoue sur un avis
- [ ] Licences tierces régénérées (THIRD-PARTY-NOTICES.md) ; tests et CI verts sur les quatre SGBD

## Technical Notes

Ajoutée au sprint 9 le 2026-12-15, à la demande de Lionel, après la clôture du sprint 8. Une montée de version majeure éventuelle fait l'objet d'une story à part.

## Definition of Done

- [ ] Tests written first cover the acceptance criteria
- [ ] Code review and verification loop passed
- [ ] Code merged to main
