# 0022 — Bancabilité (lot 10) : activation, consentement, pièces, score, banques, demandes, dossier PDF

- **Statut** : acceptée — arbitrages du porteur du projet le 28/11/2026 (tranches de chiffre d'affaires, ancienneté, retrait du consentement, texte du consentement) ; périmètre M18 validé par le bureau du CNCGA le 05/11/2026
- **Date** : 28/11/2026
- **Étapes** : 06-IMPLEMENTATION-PLAN, Lot 10, étapes 10.1 et 10.2 (backend) ; 10.3 (frontend) suit
- **Références** : 01-PRD M18 (RG-BNK-00 à 05, F-BNK-01 à 08), CR-17 ; 03-APPFLOW §3.2, §4.4, §5 ; 05-BACKEND-SCHEMA §15 ; 02-TRD §6.2, §7.5, §8.

## 1. Activation par CGA (RG-BNK-00)

- `organizations.banking_enabled`, faux par défaut. Activée ou désactivée par la Présidente ou le gestionnaire du CNCGA (`PUT /network/organizations/{id}/banking`) et par l'administrateur de la plateforme (`PUT /platform/organizations/{id}/banking`), avec le droit `organizations.manage`. Avant / après tracé.
- Dans un CGA où le module est désactivé, **toutes ses routes répondent 404** (middleware `banking`), pour les agents comme pour les adhérents. Désactiver masque le module sans rien effacer.
- Le frontend lit l'état dans `/me` (`memberships[].organization.banking_enabled`).

## 2. Écarts au 05-BACKEND-SCHEMA §15 (ajouts)

| Table | Ajout | Raison |
|---|---|---|
| `banking_consents` | `method` (`online`, `written`), `consent_text`, `consent_text_sha256`, `withdrawn_by_user_id` | Prouver ce qui a été accepté, par qui et comment (RG-BNK-01) ; tracer le retrait. Un seul consentement en cours par dossier (index unique partiel). |
| `banking_piece_types` | `vintage_offset` (1 = N-1, 2 = N-2) au lieu de `vintage_based` | Le millésime dit quel exercice est attendu. |
| `banking_pieces` | `fiscal_year`, `uploaded_by` | Millésime des états financiers ; auteur du dépôt. |
| `banking_scores` | `computed_by` | Auteur du calcul (ou de son lancement global). |
| `banks` | `active` | Une banque se désactive ; elle reste sur les demandes passées. |
| `financing_requests` | `created_by` | Auteur de la demande. |

La source automatique `revenue_12m` du schéma n'est pas utilisée : le CA mensuel n'arrive qu'avec Compta Flow (lot 11). La pièce « CA mensualisé 12 mois » est déposée en attendant.

## 3. Consentement et dossier gelé (RG-BNK-01)

- En ligne : l'**accès principal** de l'adhérent (`member.banking.consent`, verrouillée), après avoir lu le texte (case cochée). Par écrit : le CGA dépose l'accord signé (PDF, JPG ou PNG).
- Texte présenté : paramètre `banking.consent_text` (**provisoire**, à valider par le CNCGA). Chaque consentement garde le texte accepté et son empreinte SHA-256.
- Retrait par l'adhérent ou par le CGA. **Arbitrage du 28/11/2026 : dossier gelé.** Sans consentement en cours : aucun dépôt de pièce, aucun score, aucune demande, aucun changement de statut, aucun PDF (409 `banking_consent_required`) ; l'existant reste lisible par le CGA ; l'adhérent ne voit plus que le texte et « Donner mon accord ». Un nouveau consentement dégèle le dossier.
- Un dossier sans consentement jamais donné n'est pas constitué : l'onglet ne montre que l'enregistrement du consentement.

## 4. Pièces (F-BNK-02, RG-BNK-02, RG-BNK-03)

- Les 13 pièces du PRD (seeder, toutes obligatoires ; régularité fiscale et CNPS valables 3 mois ; états financiers N-1 et N-2 par millésime). Liste modifiable par le CNCGA (ajout, libellé, catégorie, obligatoire, validité en mois, désactivation, ordre) ; une pièce ne se supprime pas.
- Expiration : délivrance + validité en mois ; états financiers : expirés quand l'exercice déposé est antérieur à « année en cours − millésime ». Une durée de validité remplace le millésime (les deux ne vont pas ensemble).
- Pièces établies par la plateforme : l'attestation d'adhésion (dernière attestation valide émise, expirée après sa date de validité) et la fiche de conformité (disponible dès qu'un niveau de conformité a été déclaré au calcul d'un score). Elles ne se déposent pas.
- **État du dossier** : « incomplet » si une pièce obligatoire manque, sinon « pièces expirées » si une pièce obligatoire a expiré, sinon « complet ». Les pièces facultatives ne comptent pas.

## 5. Score (F-BNK-03, RG-BNK-03 à 05)

Paramètres du registre (niveau réseau, `network_settings.manage`, avant / après tracé, « Revenir aux valeurs par défaut ») :

- `banking.criteria` : critères, sous-critères et poids (somme = 100 pour les critères **et** pour les sous-critères de chaque critère, contrôlée à l'enregistrement : règle `weights_total`) ; barème des tranches de chiffre d'affaires. **Arbitrage du 28/11/2026 : tranches provisoires** < 10 M = 25, 10 à 50 M = 50, 50 à 150 M = 75, ≥ 150 M = 100 (F CFA), à fixer avec les banques ;
- `banking.grades` : A ≥ 85, B ≥ 65 (B < A contrôlé) ; `banking.compliance_scale` : conforme 100, partiellement 50, non conforme 0 ;
- `banking.seniority` : **arbitrage du 28/11/2026 : paramètre réservé**, modifiable mais n'entrant dans aucun critère tant que le CNCGA ne l'a pas rattaché à un critère.

Mesures (12 mois avant le calcul) :

| Critère | Sous-critère | Mesure |
|---|---|---|
| Solvabilité (60) | Tranche de CA (50) | CA le plus récent jusqu'à l'année en cours (réel de préférence au prévisionnel) ; **0 sans CA connu** |
| | Recouvrement des impôts (50) | Payé (plafonné au dû) / dû des échéances de paiement d'impôts passées, hors annulées |
| Conformité (15) | Pièces (50) | Pièces obligatoires disponibles et valides / pièces obligatoires |
| | Niveau déclaré (50) | Grille de conformité, niveau choisi par le CGA au calcul |
| Assiduité (15) | Déclarations dans les délais (50) | Déclarations échues faites au plus tard à leur date limite / déclarations échues |
| | Honoraires à jour (25) | 100 sans échéance d'honoraires impayée, 0 sinon |
| | Pièces de clôture à temps (25) | Dernière campagne dont l'étape « pièces » est échue : 100 si remises à temps, 0 sinon |
| Avis bancaire (10) | — | Favorable 100, réservé 50, défavorable 0, sans avis 50 |

- **Sous-critère sans objet** (aucune échéance d'impôt, aucune déclaration, aucune campagne) : écarté, son poids reporté sur les autres sous-critères du critère. Un critère sans aucun sous-critère applicable vaut 0.
- Score = somme des points des critères, arrondie ; note selon les seuils.
- Chaque score est **historisé** avec ses mesures, ses points et le paramétrage utilisé (critères, seuils, grille, `settings_version`). Un score n'est jamais modifié ; une modification du paramétrage ne recalcule rien.
- « Recalculer tous les scores » (CNCGA) : tâche de fond qui crée un nouveau score pour chaque dossier ayant déjà un score et un consentement en cours, avec le niveau de conformité et l'avis de son dernier score. Elle renvoie seulement le nombre de dossiers ; aucune donnée nominative ne remonte au CNCGA.
- Le score est une aide à la préparation du dossier : il ne vaut ni décision ni garantie de crédit (mention du dossier PDF). Aucune décision automatique.

## 6. Banques, demandes, dossier PDF (F-BNK-04 à 06)

- Banques sous convention réseau (organisation nulle, gérées par le CNCGA avec `network_settings.manage`, dans l'onglet « Bancabilité » des paramètres) et partenaires locaux d'un CGA (`banking.manage`). Un CGA voit les banques du réseau en lecture et ses partenaires ; une banque d'un autre CGA répond 404.
- Demande de financement : banque visible et active, objet, montant, date ; naît « en préparation ». Changement de statut avec motif obligatoire (en préparation, déposée, accordée, rejetée) : le CGA saisit ce que la banque a décidé, sans règle de transition.
- Dossier PDF (`banking_file`, modèle **provisoire**) : identité du centre et de l'adhérent, dernier score (critères, poids, points), niveau de conformité, avis, état des pièces, et la demande si le dossier est produit pour elle (la demande garde le document). Cachet de vérification (QR code). Jamais le portefeuille ni l'apporteur. Document de travail du CGA : non montré dans l'espace de l'adhérent.

## 7. Droits

- CGA : `banking.manage` (gérant, expert-comptable, comptables, juriste, fiscaliste), sur les dossiers que l'agent voit (portefeuille Cabinet avec `members.cabinet.view`).
- Adhérent : `member.banking.view` (accès principal et secondaire), `member.banking.consent` (accès principal, verrouillée).
- CNCGA : `network_settings.manage` (Présidente, gestionnaire) pour les paramètres, les pièces, les banques du réseau et le recalcul.

## 8. Points ouverts

- Texte du consentement et tranches de chiffre d'affaires : provisoires, à valider par le CNCGA et les banques partenaires.
- Rattachement de l'ancienneté à un critère du score.
- Modèle du dossier PDF : à valider par le CNCGA (F-ADM-02).
- « CA mensualisé 12 mois » automatique quand Compta Flow fournira le CA mensuel (lot 11).
