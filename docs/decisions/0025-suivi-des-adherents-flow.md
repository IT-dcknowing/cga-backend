# 0025 — « Suivi des adhérents » : accès aux applications Flow par dossier

- **Statut** : acceptée — demande du porteur du projet le 07/12/2026
- **Date** : 07/12/2026
- **Origine** : écran « Suivi des adhérents — accès aux outils par dossier » de la maquette v4.1
- **Références** : 01-PRD §2.2 (écran jusque-là hors V1), §2.3 (interconnexion Flow en évolution) ;
  02-TRD §6.7 (OWASP), §10 bis ; décision T-09

## Constat

Le PRD (§2.2) laissait l'écran « Suivi des adhérents » hors de la V1. Le porteur du projet l'y fait
entrer : depuis la liste des adhérents actifs, un agent du CGA ouvre l'espace de l'entreprise dans
Sell Flow, Compta Flow et RH Flow. Legal Flow n'est pas encore relié.

## Décisions

1. **Écran** — `/cga/suivi-adherents`, entrée de menu « Suivi des adhérents », sous le droit
   `members.view`. Adhérents actifs, tous portefeuilles visibles (le Cabinet seulement avec
   `members.cabinet.view`, RG-PTF-02). Sell Flow, Compta Flow et RH Flow : boutons d'action
   « Accéder », qui demandent le lien d'accès du dossier au serveur (point 3) et l'ouvrent **dans un
   nouvel onglet** (ouvert au clic pour ne pas être bloqué par le navigateur, sans `opener`, refermé si
   le lien n'arrive pas). Un dossier sans identifiant pour une application a son bouton grisé
   (« Ce dossier n'a pas encore de compte … »). Legal Flow : bouton grisé.
2. **Identifiants Flow du dossier** — trois colonnes de `members` (la table des adhérents) :
   `rhflow_id`, `comptaflow_id`, `sellflow_id`, chaînes de 100 caractères au plus, facultatives,
   chacune unique dans un centre (`organization_id`). `MemberResource` les renvoie (liste et fiche).
3. **Lien d'une application Flow** — `GET /api/v1/flow/{app}/{flowId}/link`
   (`MemberAccessController::flowLink`, route `flow.link`), `app` valant `rhflow`, `sellflow` ou
   `comptaflow` (404 sinon). Selon `app`, le serveur prend l'adresse du service et appelle
   `GET {<APP>_BAKEND_URL}/cga_connect/link/{flowId}`, sans authentification, l'identifiant étant
   **transmis tel quel, sans recherche en base** ; l'application renvoie le lien en texte brut ; la
   réponse est `{ data: { app, link } }`. Action journalisée `members.flow.link`. Sell Flow et Compta
   Flow suivent par hypothèse le même contrat que RH Flow, seul décrit à ce jour.
4. **Sécurité** — l'identifiant est encodé dans l'adresse appelée et limité à 100 caractères ; seul un
   lien `http(s)` est rendu, et le SPA le vérifie encore avant de l'ouvrir (pas de `javascript:`).
   N'étant pas cherché en base, l'identifiant n'est pas rattaché au centre de l'agent : c'est
   l'application Flow qui contrôle l'accès au dossier par le lien qu'elle délivre. Le lien rendu est écrit
   dans le journal applicatif (`Log::info('Lien Flow généré', { app, flow_id, link })`), à la demande du
   porteur du projet le 07/12/2026, signature comprise : exception à la règle « jamais de secret en clair
   dans un journal » (02-TRD §6.5), le lien étant signé et de courte durée. En cas d'erreur, `FlowClient`
   écrit aussi au journal applicatif (`Log::info`) l'adresse appelée avec le statut et la réponse du service
   (500 caractères au plus), l'erreur de connexion, ou l'adresse non réglée. Rien de cela ne va dans
   `activity_logs`. Adresse absente, application
   injoignable ou réponse inattendue : 502 `external_service_unavailable`, que l'écran annonce en nommant
   l'application. En CI, aucun appel réel (`Http::fake`).
5. **Réglages** — `RHFLOW_BAKEND_URL`, `SELLFLOW_BAKEND_URL`, `COMPTAFLOW_BAKEND_URL` (adresse de chaque
   service) et `FLOW_HTTP_TIMEOUT` (10 s), lus par `config/integrations.php` (`integrations.flow`).

## Restes à faire

- **Accès à la route** : réservée à un agent d'un CGA qui voit les adhérents (`auth`, `tenant`,
  `MemberPolicy::viewAny`), choix du porteur du projet le 07/12/2026 ; dans le code de travail du même
  jour, la route est sans `auth` ni `tenant` et le contrôle `Gate` est en commentaire. À rétablir, ou à
  acter ici comme exception à la règle « chaque requête est autorisée par une Policy ».
- Saisie des trois identifiants dans le dossier (formulaire, import) et données de démonstration
  (CORPORATION GROUPE, SOFTWARE AUDITING).
- Confirmer le contrat de Sell Flow et de Compta Flow, et leurs adresses.
