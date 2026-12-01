# 0023 — Agrément exigé pour le portefeuille CGA ; consultation d'un radié prolongée par le CGA

- **Statut** : acceptée — arbitrage du porteur du projet le 01/12/2026 (« seulement le portefeuille CGA »)
- **Date** : 01/12/2026
- **Origine** : contrôle de conformité aux réponses du Directeur (questionnaire, Q18 et Q38) et au PRD
- **Références** : 01-PRD RG-ORG-03, RG-ADH-12, CR-11 ; 02-TRD §6.7 ; PRD §7 (conservation)

## 1. RG-ORG-03 — agrément du centre et portefeuille CGA

**Constat** : seul le bouton « Inscrire » du frontend était désactivé quand l'agrément était « en cours » ; le serveur acceptait l'inscription, la validation, l'import et la bascule (entorse à « ne jamais faire confiance au frontend »).

**Décision** :
- Toute entrée au portefeuille CGA exige un agrément **accordé** (`agreement_status = granted`) : inscription (`CreateMemberDraft`), validation (`ValidateMembership`), import (lignes CGA rejetées dès l'aperçu, puis par `CreateMemberDraft`), bascule depuis le Cabinet (`MoveToCgaPortfolio`). Refus : 409 `agreement_not_granted`.
- « Non accordé » couvre l'agrément en cours et l'agrément retiré : sans agrément en vigueur, aucune adhésion au portefeuille CGA.
- Le portefeuille Cabinet n'en dépend pas (arbitrage du 01/12/2026).
- L'annulation d'une radiation n'est pas concernée : elle restaure un dossier, elle n'en inscrit pas un nouveau.
- Contrôle unique : `App\Domain\Members\Support\EnrolmentAgreement`. La ressource du dossier ne propose plus « Basculer vers le portefeuille CGA » sans agrément.
- Frontend : « Inscrire » reste ouvert si l'agent peut inscrire au Cabinet ; dans l'assistant, « Portefeuille CGA » est désactivé et le Cabinet choisi d'office. Un centre suspendu (RG-ORG-08) garde « Inscrire » désactivé.

## 2. RG-ADH-12 — prolonger la consultation d'un adhérent radié

**Constat** : la règle prévoit 6 mois de consultation « prolongeables par le CGA » ; aucune action ne le permettait.

**Décision** :
- `POST /api/v1/cga/members/{member}/accesses/extend` `{ until: AAAA-MM-JJ }`, par le gérant (droit `members.access.manage`), Action `ExtendReadOnlyAccess`.
- Le gérant choisit la nouvelle date de fin. Elle s'applique à **tous** les accès encore en consultation du dossier (accès principal et secondaires).
- Contrôles : date postérieure à aujourd'hui et au terme actuel (422) ; au plus tard à la fin de la conservation d'un dossier radié (`retention.radiated_member_years`, 10 ans) : un accès ne survit pas aux données qu'il ouvre (422). Aucun accès en consultation : 409 `no_read_only_access`.
- Un accès déjà fermé au terme ne se rouvre pas par cette action.
- Avant / après de chaque accès dans `audit_logs` (modèle `Membership` audité) ; requête dans `activity_logs`.
- Frontend : bouton « Prolonger la consultation » de l'onglet « Accès en ligne », visible quand un accès porte `can.extend_read_only`.
