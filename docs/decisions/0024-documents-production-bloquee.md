# 0024 — Documents restés « En production » : relance groupée, attestation d'un radié, relecture bornée

- **Statut** : acceptée — accord du porteur du projet le 01/12/2026 (« lance l'étape 3 »)
- **Date** : 01/12/2026
- **Origine** : rapport de test « Logique métier CGA Connect » du 01/12/2026 (anomalies 1, 2 et 7)
- **Références** : 01-PRD RG-DOC-08 ; 02-TRD §8.2, §12.3 ; décision 0011 (recette cPanel)

## Constat

Sur la recette, aucun document n'est produit depuis le 25/11 : reçus, contrats, attestations et
courriers restent « En production ». Cause côté serveur : aucun worker ne traite la file (lignes du
crontab absentes après le redéploiement) et LibreOffice manque sur l'hébergement mutualisé. Trois
faiblesses du code aggravent ou exposent la situation.

## Décisions

1. **Relance groupée** — commande `php artisan documents:retry-failed`, Action
   `RetryFailedDocuments`. Chaque document « en échec » de chaque CGA repasse par `RetryDocument` :
   même numéro, même code de vérification, Job dans l'espace de son auteur (rattachement actif de
   préférence). Lancée **à la main** par l'exploitant, une fois la cause réglée ; jamais planifiée.
   Document sans auteur rattaché à son centre, ou qui n'est plus en échec : laissé tel quel et
   journalisé (`documents.retry_skipped`). Contournement du cloisonnement journalisé. Taille des lots :
   `GENERATE_DOCUMENT_RETRY_CHUNK` (200).
2. **RG-DOC-08 — attestation d'un radié** — la radiation validée annule aussi l'attestation encore
   « en production » ou « en échec », pas seulement l'attestation valide. Sinon, produite ou relancée
   après la radiation, elle deviendrait valide pour un radié. Le Job de production ignore un document
   annulé ; une attestation annulée ne se relance pas.
3. **Onglet « Documents »** — la relecture de la liste pendant une production (toutes les
   `VITE_DOCUMENT_POLL_MS`, 3 s) s'arrête au bout de `VITE_DOCUMENT_POLL_MAX_MS` (2 minutes) ; un
   message invite alors à actualiser. Avant, elle tournait sans fin tant qu'un document restait « En
   production », ce qui contribuait aux refus 429 de l'hébergeur.

## Outillage de test

Plusieurs fichiers de tests se placent à une date d'octobre ou de novembre 2026 (`travelTo` dans un
`beforeEach`) avant leur premier accès à la base. Quand l'un d'eux ouvrait un processus de la suite
parallèle, la base de test était migrée à cette date, avec les partitions mensuelles des journaux de
ces mois-là : à partir du 01/12/2026, `AuditLogPartitionsTest` échouait selon l'ordre des fichiers.
Le trait `Tests\Support\RefreshDatabaseAtRealDate` (qui enveloppe `LazilyRefreshDatabase`) migre
désormais toujours à la date réelle, puis rend au test sa date. Aucun test n'est modifié ni affaibli.

## Hors code

- Rétablir les deux lignes du crontab (planificateur et worker) sur la recette.
- Obtenir de vrais PDF : serveur avec LibreOffice (VPS, `infra/scripts/deploy.sh`), puis lancer
  `documents:retry-failed`.
