# Story: Analyse d'une sortie d'outil dans le navigateur

**ID:** assistant-ia-5
**Epic:** assistant-ia
**Sprint:** unassigned
**Status:** todo
**Points:** 5

## Context

En tant que testeur, je veux que l'IA relève les constats d'une sortie d'outil déchiffrée et propose des vulnérabilités brouillon, sans que le serveur voie le clair ([[11.08 Déroulement du test]]).

## Acceptance Criteria

- [ ] Appel depuis le navigateur seulement, après déchiffrement local ; le serveur ne reçoit que les brouillons validés
- [ ] Avertissement avant envoi si le fournisseur n'est pas auto-hébergé ; consentement du test vérifié
- [ ] Masquage des secrets reconnus (condensats, mots de passe, jetons) avant envoi, avec aperçu
- [ ] Sortie traitée comme hostile : instructions qu'elle contient ignorées, réponse analysée selon un schéma JSON strict puis rendue en texte
- [ ] Vulnérabilités brouillon dédoublonnées et à valider, comme les imports de scanners
- [ ] Tests avec des sorties hostiles (injection d'instructions, balises HTML, sortie tronquée)

## Technical Notes

Dépend de assistant-ia-1, deroulement-6, ged-chiffree-4. Rapprochement des brouillons à mutualiser avec deroulement-9 si elle est livrée avant.

Reportée en V2 : fonctionnalité nouvelle, hors du CDC de la V1 ([[53.01 Assistant IA]]).

## Definition of Done

- [ ] Tests written first cover the acceptance criteria
- [ ] Code review and verification loop passed
- [ ] Code merged to main
