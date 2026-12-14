# Story: ADR : usage de l'IA (fournisseur, confidentialité, consentement)

**ID:** decisions-9
**Epic:** decisions
**Sprint:** unassigned
**Status:** todo
**Points:** 2

## Context

En tant qu'architecte, je veux fixer les règles d'usage d'un modèle de langage avant tout code de l'assistant, pour ne pas affaiblir le chiffrement de bout en bout ni la confiance des clients ([[53.01 Assistant IA]]).

## Acceptance Criteria

- [ ] Fournisseurs admis : API compatible OpenAI ; modèle auto-hébergé (Ollama, vLLM) par défaut ; fournisseur en nuage seulement sur option explicite de l'administrateur
- [ ] Données envoyables par classe : métadonnées en clair (titres, CVE/CWE, vecteurs), textes saisis, contenus chiffrés (preuves, sorties d'outils, secrets) ; ces derniers jamais par le serveur
- [ ] Chemin des appels : par le serveur pour les données en clair ; depuis le navigateur pour un contenu déchiffré, vers un point d'accès déclaré dans la CSP
- [ ] Consentement du client consigné dans le questionnaire d'engagement, par test ; IA désactivée par défaut
- [ ] Injection d'instructions : sorties d'outils traitées comme hostiles, réponse rendue en texte par le module de rendu ([[13.04 Protection de la clé privée contre le XSS]]), aucune action déclenchée par le modèle
- [ ] Traçabilité : contenu proposé par l'IA marqué jusqu'à validation, appels inscrits au journal d'audit (sans le contenu)
- [ ] Preuve de faisabilité : appel à un Ollama local depuis le navigateur et depuis Laravel, consignée dans l'ADR

## Technical Notes

Dépend de decisions-7, decisions-8.

ADR à créer : 13.08 (prochain identifiant libre de [[13.00 Index des ADR]]). Règles à reporter dans [[11.05 Engagement]] (consentement), [[11.11 Documents et chiffrement]] (points de vigilance), [[11.02 Socle technique]] (configuration) et dans la feuille de route de [[11.01 Cahier des charges]].

Reportée en V2 : fonctionnalité nouvelle, hors du CDC de la V1 ([[53.01 Assistant IA]]).

## Definition of Done

- [ ] Tests written first cover the acceptance criteria
- [ ] Code review and verification loop passed
- [ ] Code merged to main
