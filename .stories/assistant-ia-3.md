# Story: Suggestion du vecteur CVSS v3.1

**ID:** assistant-ia-3
**Epic:** assistant-ia
**Sprint:** unassigned
**Status:** todo
**Points:** 2

## Context

En tant que testeur, je veux une proposition de vecteur CVSS justifiée métrique par métrique, pour coter plus vite sans perdre la main sur la note ([[11.10 Cotation CVSS]]).

## Acceptance Criteria

- [ ] Vecteur proposé validé par le moteur CVSS v3.1 ; vecteur invalide rejeté
- [ ] Justification courte pour chaque métrique
- [ ] Le testeur applique tout ou partie ; la note reste calculée par le moteur, jamais par le modèle
- [ ] Écart signalé quand un vecteur existe déjà

## Technical Notes

Dépend de assistant-ia-1, vulnerabilites-1. Moteur v4.0 pris en compte si vulnerabilites-2 est livrée.

Reportée en V2 : fonctionnalité nouvelle, hors du CDC de la V1 ([[53.01 Assistant IA]]).

## Definition of Done

- [ ] Tests written first cover the acceptance criteria
- [ ] Code review and verification loop passed
- [ ] Code merged to main
