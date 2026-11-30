# 0020 — Sécurité du lot 9 (étape 9.3) : extensions facultatives, formules, en-têtes, refus par défaut

- **Statut** : acceptée — choix des extensions confirmé par le porteur du projet le 27/11/2026 ; points ouverts ci-dessous
- **Date** : 27/11/2026
- **Étape** : 06-IMPLEMENTATION-PLAN, Lot 9, étape 9.3 (backend)
- **Références** : 02-TRD §6.7 (OWASP Top 10, règle « ne jamais faire confiance au frontend »), §12.1 ; 01-PRD RG-SEC-04 ; décisions 0011 (recette cPanel), 0016, 0017, 0018 ; rapport `docs/securite/revue-owasp-lot9.md`.

> Numérotation : suite du registre `docs/decisions/` de l'ancien monorepo (dernière fiche : 0019, boutons « Exporter »).

## 1. Extensions PostgreSQL facultatives (écart assumé au 02-TRD)

Le 02-TRD prévoit `citext`, `pg_trgm` et `unaccent`. L'hébergement de recette (cPanel, PostgreSQL mutualisé) ne les fournit pas. La fusion du 25/11 (`main`) a retiré `citext` et rendu les deux autres facultatives (`App\Support\Database\Extensions`). Ce choix est **maintenu** :

- `citext` n'est plus utilisée. Les e-mails des utilisateurs sont **toujours enregistrés en minuscules** (`User::email()`), comparés en minuscules (connexion, invitation, modification du profil) et uniques sur `lower(email)` (index de base).
- `pg_trgm` et `unaccent` sont utilisées si le serveur les propose (`php artisan db:extensions`), avec un repli en SQL standard sinon.

Corrigé à cette occasion : un e-mail déjà pris à la casse près provoquait une **erreur 500** à la modification du profil, et un e-mail saisi en majuscules empêchait ensuite la connexion par e-mail.

## 2. Injection de formules dans les fichiers produits (A05)

Toute valeur venue d'une saisie, écrite dans un classeur Excel ou un CSV, passe par `App\Support\Spreadsheets\FormulaGuard` :

- préfixe `'` devant une valeur qui commence par `=`, `+`, `-`, `@`, une tabulation ou un retour chariot (02-TRD §6.7) ;
- **sauf** un nombre ou un téléphone normalisé (`+2250707070707`, `-1500`) : il ne peut porter aucune formule et reste lisible tel quel ;
- les formules écrites par le serveur (totaux `=SUM(…)` du classeur de compatibilité) ne passent pas par cette protection.

Générateurs concernés : exports Excel (F-EXP-01), rapports d'import, classeur de compatibilité et classeur officiel du rapport trimestriel, journal des accès support (CSV), archive d'un CGA résilié (CSV).

## 3. En-têtes de sécurité posés par l'application (A02)

Le middleware `SecurityHeaders` pose sur **chaque réponse**, erreurs comprises : `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy`, `Permissions-Policy`, une CSP qui n'autorise aucune ressource (l'API ne sert que du JSON et des fichiers), et HSTS sur HTTPS. Il retire `X-Powered-By`. Les valeurs sont dans `config/security.php` (variables `HSTS_MAX_AGE_SECONDS`, `API_CSP_POLICY`, `REFERRER_POLICY`, `PERMISSIONS_POLICY`).

Raison : depuis la séparation des dépôts (27/11/2026), les configurations Nginx et cPanel de `infra/` ne sont plus livrées avec le backend. Les en-têtes de l'API ne doivent pas dépendre de la seule configuration du serveur. Le SPA, servi par le serveur web, garde les en-têtes de `infra/`.

## 4. Refus par défaut et routes ouvertes à tout l'espace (A01)

Le test `DefaultDenyTest` appelle chaque route sans paramètre de chaque espace (CNCGA, CGA, adhérent) avec un compte privé de tous ses droits : la route doit répondre 403 ou 404, sauf si elle figure dans une liste justifiée :

- partout : le compte de la personne (`/me…`), ses notifications, la déconnexion, la lecture des référentiels ;
- CNCGA et CGA : le tableau de bord et « Actualiser » de l'espace (décision 0016) ;
- CGA : annonces reçues et formations de l'agent, journal des accès support (voir point ouvert) ;
- adhérent : accueil et tableau de bord de l'adhérent, annonces reçues.

Corrigé à cette occasion :
- « Actualiser » acceptait l'appel de la route de l'autre espace (`/network/…` par un agent de CGA) ;
- **un adhérent pouvait lire et exporter le journal des accès techniques de son CGA** (RG-SEC-04) : désormais réservé aux agents du CGA.

## 5. CORS

Le CORS lit de nouveau `CORS_ALLOWED_ORIGINS` (aucune origine par défaut, jamais `*`). La valeur `['*']` introduite le 25/11 est retirée. **À faire en recette** : renseigner `CORS_ALLOWED_ORIGINS` avec l'adresse du SPA si celui-ci n'est pas servi sur le même domaine que l'API.

## Points ouverts

- **Journal des accès support (RG-SEC-04)** : « un CGA peut obtenir le journal », sans préciser le rôle. Il est lisible par tout agent du CGA, et refusé aux adhérents. À confirmer : faut-il le réserver au gérant ?
- **Dossier `infra/`** (Nginx, cPanel, sauvegardes, déploiement) : il reste dans l'ancien monorepo. À rattacher à l'un des deux dépôts.
- **Scan ZAP sur la recette** (HTTPS, cookies `Secure`, en-têtes réels du SPA) : à faire sur l'environnement déployé ; seul le scan local a été fait (choix du 27/11/2026).
