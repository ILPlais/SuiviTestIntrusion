# Story: Connecteur de modèle de langage et activation par test

**ID:** assistant-ia-1
**Epic:** assistant-ia
**Sprint:** unassigned
**Status:** todo
**Points:** 5

## Context

En tant qu'administrateur, je veux brancher un modèle de langage choisi par l'organisation et ne l'activer que sur les tests dont le client l'accepte ([[53.01 Assistant IA]]).

## Acceptance Criteria

- [ ] Paramètres d'instance : URL compatible OpenAI, modèle, clé d'API chiffrée en base (chiffrement Laravel), délai et taille maximale ; test de connexion
- [ ] Service Laravel d'appel unique (file d'attente, limite de débit, erreurs dans l'enveloppe de l'API v1)
- [ ] Client du navigateur pour les contenus déchiffrés, vers le même point d'accès, ajouté à la CSP
- [ ] Activation par test conditionnée au consentement du questionnaire d'engagement ; IA désactivée sinon, boutons masqués
- [ ] Journal d'audit : appel, utilisateur, test, fonction, modèle, taille ; jamais le texte envoyé ni reçu
- [ ] Tests avec un faux serveur compatible OpenAI ; aucun appel réseau réel en CI

## Technical Notes

Dépend de decisions-9, engagement-3, identite-6.

Reportée en V2 : fonctionnalité nouvelle, hors du CDC de la V1 ([[53.01 Assistant IA]]).

## Definition of Done

- [ ] Tests written first cover the acceptance criteria
- [ ] Code review and verification loop passed
- [ ] Code merged to main
