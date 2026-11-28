# Revue de sécurité OWASP — lot 9, étape 9.3 (backend)

- **Date** : 27/11/2026
- **Périmètre** : API Laravel (dépôt `cga-backend`, branche `lot9-3-securite`, partie de `main` au 25/11 + correctifs).
- **Référentiel** : OWASP Top 10 2025 et mesures obligatoires du 02-TRD §6.7.
- **Méthode** : revue du code, tests automatisés, scan OWASP ZAP 2.17.0 en mode passif sur l'API locale, audit des dépendances.
- **Remplace** : `security-review-lot9-backend.md` du 05/11/2026 (revue statique seule).

## Synthèse

**Aucune anomalie haute ni moyenne non traitée** sur ce qui peut être vérifié hors de l'environnement déployé. La revue a trouvé et corrigé **9 anomalies** (§2) ; pour la 9ᵉ, la purge de l'historique Git reste à décider. Les contrôles qui dépendent du serveur réel (HTTPS, cookies `Secure`, en-têtes du SPA, test d'intrusion) restent à faire en recette (§5).

## 1. Revue par catégorie

| Risque | Mesures en place | Preuve | État |
|---|---|---|---|
| **A01 Contrôle d'accès** | Policy sur chaque route ; scope `BelongsToOrganization` ; 404 hors périmètre ; ULID ; liens signés temporaires | `TenantIsolationTest` (objets d'un autre CGA → 403/404) ; **nouveau** `DefaultDenyTest` : plus de 300 appels route × espace avec un compte sans aucun droit → 403/404 hors liste justifiée | ✅ 2 anomalies corrigées |
| **A02 Configuration** | `APP_DEBUG=false` hors local ; erreurs JSON sans détail ; **en-têtes posés par l'application** (CSP, nosniff, frames, référent, permissions, HSTS en HTTPS) ; CORS limité à `CORS_ALLOWED_ORIGINS` ; Scramble coupé sans `APP_DEBUG` ; cookies `Secure`, `HttpOnly`, `SameSite=lax` | `SecurityHeadersTest`, `CorsTest` ; scan ZAP | ✅ 2 anomalies corrigées |
| **A03 Chaîne d'approvisionnement** | `composer.lock` et `package-lock.json` versionnés ; audits bloquants en CI | `composer audit` et `npm audit` : 0 faille au 27/11 après mise à jour | ✅ 5 failles Symfony et 10 alertes npm corrigées |
| **A04 Cryptographie** | Argon2id ; jetons et codes en SHA-256 ; champs sensibles et identifiants de fournisseurs chiffrés (`encrypted`) ; sauvegardes chiffrées (9.1) | Revue de `config/hashing.php` et des modèles ; tests des sauvegardes | ✅ |
| **A05 Injection** | Eloquent et paramètres liés ; règles PHPStan (`$request->all()`, SQL brut avec variable, `unserialize`, `env()`) ; listes blanches de tri et de filtre ; **protection contre les formules dans Excel et CSV** | `tests/Arch/CodeRulesTest.php`, PHPStan ; **nouveaux** `FormulaGuardTest` et tests d'export | ✅ 1 anomalie corrigée |
| **A06 Conception** | Règles de confidentialité dans le code ; permissions verrouillées ; limites métier côté serveur | Tests des règles RG- de chaque lot | ✅ |
| **A07 Authentification** | Limitation des essais (connexion, codes, vérification) ; messages neutres ; expiration d'inactivité ; invitations à usage unique ; CSRF Sanctum ; **e-mails comparés sans tenir compte de la casse** | Tests `Auth`, `AgentsApiTest`, `ProfileTest` | ✅ 1 anomalie corrigée |
| **A08 Intégrité** | SHA-256 de chaque document et vérification publique ; liens signés ; fichiers contrôlés par leur contenu | Tests `Documents`, règles d'architecture | ✅ |
| **A09 Journalisation et alertes** | Journal d'activité intégral, journal d'audit, alertes de sécurité (`CheckSecurityAlertsCommand`), Sentry ; aucun secret journalisé | Tests `ActivityLoggingTest`, alertes du 9.2 | ✅ (réception des alertes Sentry à vérifier en recette) |
| **A10 Conditions exceptionnelles** | `BaseApiController::handle()` ; accès refusé en cas d'erreur pendant un contrôle de droit ; délais maximaux des appels externes | Tests génériques du socle (0.7b) | ✅ 1 anomalie corrigée (erreur 500 remplacée par un refus 422) |

## 2. Anomalies trouvées et corrigées

| # | Gravité | Catégorie | Anomalie | Correction | Test |
|---|---|---|---|---|---|
| 1 | Haute | A02 | CORS ouvert à toutes les origines (`['*']`, fusion du 25/11) avec les cookies de session | Retour à `CORS_ALLOWED_ORIGINS` | `CorsTest` (3 tests) |
| 2 | Moyenne | A01 | Un **adhérent** pouvait lire et exporter le journal des accès techniques de son CGA | Réservé aux agents du CGA | `PlatformAccessLogTest` |
| 3 | Moyenne | A05 | Une saisie commençant par `=` devenait une **formule active** dans les exports Excel (OpenSpout) et les classeurs du rapport (PhpSpreadsheet) ; idem dans les CSV | `FormulaGuard` sur tous les fichiers produits | `FormulaGuardTest`, `ExportsTest`, `PlatformAccessLogTest` |
| 4 | Moyenne | A07 / A10 | E-mail déjà pris à la casse près → **erreur 500** ; e-mail enregistré en majuscules → connexion par e-mail impossible | E-mails enregistrés et comparés en minuscules | `ProfileTest`, `AgentsApiTest`, `SchemaTest` |
| 5 | Faible | A01 | « Actualiser » acceptait la route de l'autre espace (`/network/…` appelé par un CGA) | Contrôle de l'espace de la route | `DashboardsTest` |
| 6 | Faible | A02 | En-têtes de sécurité absents des réponses de l'API hors Nginx / `.htaccess` | Middleware `SecurityHeaders` | `SecurityHeadersTest` |
| 7 | Faible | A02 | Version de PHP annoncée (`X-Powered-By`) | En-tête retiré | `SecurityHeadersTest`, scan ZAP |
| 9 | Haute | A02 / A04 | **Dump complet de la base de développement versionné** (`database/backup_cga_plateforme.sql` : 16 comptes avec empreintes de mots de passe, adhérents, sessions, invitations, codes) ; jeu de démonstration contenant un nom, un téléphone et un e-mail réels | Fichier retiré du suivi et ignoré (`.gitignore`) ; `DemoSeeder` entièrement fictif. **Reste** : changer le mot de passe du compte réel exposé ; décider avec l'équipe d'une purge de l'historique Git | `DemoSeederTest` (données fictives vérifiées) |
| 8 | Faible | A05 / A09 | Journal des accès support : `per_page` et `organization_id` lus sans validation (`$request->input()`) ; nom de l'administrateur jamais affiché (propriété `full_name` inexistante), ce qui vidait le journal de son information principale | Requête validée `ListPlatformAccessLogsRequest` ; `fullName()` | `PlatformAccessLogTest`, PHPStan |

Corrigés dans la même branche, hors sécurité : test et commande de purge du lot 9 rétablis (décision 0018), fins de ligne (`.gitattributes`), invitation qui modifiait l'e-mail d'un compte d'un autre CGA (branche `fix/invitation-agent-cloisonnement`).

## 3. Scan OWASP ZAP (local)

- ZAP 2.17.0 (empreinte SHA-256 vérifiée), mode passif, 363 adresses importées depuis l'OpenAPI de l'API (293 chemins) ; API lancée avec `APP_ENV=production`, `APP_DEBUG=false`.
- Plan et rapports : `docs/securite/zap-2026-11-27/`.

| Alerte | Risque | Décision |
|---|---|---|
| Version de PHP dans `X-Powered-By` | Faible | **Corrigée** (anomalie 7) ; second scan sans l'alerte |
| Cookie `XSRF-TOKEN` sans `HttpOnly` | Faible | **Accepté** : Sanctum exige que le SPA lise ce cookie pour renvoyer le jeton CSRF (02-TRD §6.1) ; il ne porte pas la session |
| Requête d'authentification repérée ; réponse de gestion de session repérée | Informatif | Sans objet |

## 4. Dépendances

- Backend : mise à jour de correctif de `symfony/http-kernel`, `mailer`, `routing` et de leurs dépendances (7.4.22–23 → 7.4.24–25) : 5 avis (CVE-2026-133743, -133746, -133751, -133754, -133755) corrigés. `composer audit` : aucun avis.
- Frontend : `npm audit fix` sans changement de version majeure (`follow-redirects` élevé, `minimatch` et outils ESLint modérés). `npm audit` : 0 faille.

## 5. Reste à faire sur l'environnement déployé (recette)

1. Scan ZAP passif de la recette (HTTPS, cookie de session `Secure`, en-têtes réels du SPA servis par le serveur web).
2. Test d'intrusion léger : authentification, cloisonnement entre deux CGA réels, téléversements.
3. Réception des alertes Sentry et limites de débit sur le serveur réel.
4. Renseigner `CORS_ALLOWED_ORIGINS` et `SESSION_SECURE_COOKIE=true` dans le `.env` de la recette ; `expose_php=Off` dans le `php.ini`.

## 6. Analyse statique

PHPStan (Larastan) comptait 29 erreurs sur `main` au 27/11. Celles des fichiers revus ici sont corrigées. Il en reste 19, antérieures et sans effet de sécurité, dans `ExportTerminatedCgaArchive` (types nullables), `BusinessCalendar`, `ProcessUserInactivity`, `OpenClosingCampaign`, `OpenDuesYear`, `ListMembersRequest` et `DemoSeeder` : le contrôle PHPStan de la CI reste rouge tant qu'elles ne sont pas traitées.

## 7. Points ouverts

- Rôle autorisé à lire le journal des accès support (RG-SEC-04) : tout agent du CGA aujourd'hui ; à réserver au gérant ? (décision 0020).
- Dossier `infra/` resté dans l'ancien monorepo : à rattacher à un dépôt.
