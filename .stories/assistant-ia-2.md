# Story: Rédaction assistée d'une fiche de vulnérabilité

**ID:** assistant-ia-2
**Epic:** assistant-ia
**Sprint:** unassigned
**Status:** todo
**Points:** 3

## Context

En tant que testeur, je veux un brouillon de description, d'impact et de remédiation à partir du titre, des CVE/CWE et de mes notes, pour rédiger plus vite des fiches homogènes ([[11.09 Vulnérabilités et remédiation]]).

## Acceptance Criteria

- [ ] Bouton « Proposer un brouillon » sur la fiche : description, remédiation, références
- [ ] Contexte envoyé limité aux données en clair de la fiche ; aucun secret ni contenu chiffré
- [ ] Proposition affichée à côté du texte existant ; le testeur accepte, modifie ou rejette chaque champ
- [ ] Champ accepté marqué « proposé par l'IA » jusqu'à sa première modification ; marque visible dans l'historique, pas dans le rapport
- [ ] Langue de la proposition : celle du test

## Technical Notes

Dépend de assistant-ia-1, vulnerabilites-3, vulnerabilites-5.

Reportée en V2 : fonctionnalité nouvelle, hors du CDC de la V1 ([[53.01 Assistant IA]]).

## Definition of Done

- [ ] Tests written first cover the acceptance criteria
- [ ] Code review and verification loop passed
- [ ] Code merged to main
