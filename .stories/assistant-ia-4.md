# Story: Synthèse exécutive des résultats

**ID:** assistant-ia-4
**Epic:** assistant-ia
**Sprint:** unassigned
**Status:** todo
**Points:** 3

## Context

En tant que chef de projet, je veux un brouillon de synthèse et de conclusions à partir des vulnérabilités validées, pour préparer le rapport exécutif ([[11.12 Résultats]]).

## Acceptance Criteria

- [ ] Entrée : risque global, vulnérabilités validées (titre, note, impact business, remédiation), objectifs du test ; aucun contenu chiffré
- [ ] Brouillon des conclusions, mesures et contre-mesures, à valider champ par champ
- [ ] Vulnérabilités citées par leur référence ; référence inconnue signalée (hallucination)
- [ ] Marque « proposé par l'IA » comme pour la fiche de vulnérabilité

## Technical Notes

Dépend de assistant-ia-2, resultats-3.

Reportée en V2 : fonctionnalité nouvelle, hors du CDC de la V1 ([[53.01 Assistant IA]]).

## Definition of Done

- [ ] Tests written first cover the acceptance criteria
- [ ] Code review and verification loop passed
- [ ] Code merged to main
