# 0026 — Suppression d'un adhérent, quel que soit son statut

- **Statut** : acceptée — choix du porteur du projet le 08/12/2026 (« Tous, sans condition » ;
  suppression « Logique » ; droit du « Gérant du CGA »)
- **Date** : 08/12/2026
- **Références** : 05-BACKEND-SCHEMA §17 (durées de vie et suppressions) et `members.deleted_at` ; 01-PRD
  RG-ADH-01, RG-ADH-17, RG-DOC-08, RG-FOR-03, RG-PTF-02, RG-ROLE-07, PRD §7 (conservation) ; décision 0024

## Contexte

Jusqu'ici, seul un brouillon se supprimait (RG-ADH-01) ; un adhérent actif ou radié ne sortait du
portefeuille que par une radiation, un dossier du Cabinet que par sa clôture (05-BACKEND-SCHEMA §17). Le
porteur du projet demande de pouvoir supprimer un adhérent, par exemple un doublon ou un dossier ouvert
par erreur.

## Décisions

1. **Qui, quoi** — tout dossier, quels que soient son statut (brouillon, actif, radiation en cours, radié,
   clos), son portefeuille et son historique. Nouveau droit `members.delete` (« Supprimer un adhérent »),
   donné par défaut au **gérant du CGA**, ajustable par centre et par utilisateur (RG-ROLE-07), non
   verrouillé. Le dossier du Cabinet reste réservé à qui voit ce portefeuille (RG-PTF-02). Un brouillon
   reste supprimable, sans motif, par ceux qui modifient le dossier (RG-ADH-01 inchangé).
2. **Comment** — `DELETE /api/v1/cga/members/{member}` (`MemberController::destroy`, action
   `members.destroy`), Action `DeleteMember` dans une transaction. **Suppression logique**
   (`deleted_at`) : le dossier quitte les listes, la fiche (404), les recherches et les traitements ; rien
   n'est effacé. **Motif obligatoire** hors brouillon (1 000 caractères au plus), écrit au journal des
   modifications (`audit_logs`, événement `member_deleted`, avec le statut et le portefeuille du dossier).
   Pas de restauration à l'écran.
3. **Ce qui s'arrête dans la même transaction** :
   - accès en ligne de l'adhérent désactivés (connexion, sessions ouvertes et invitations refusées) ;
   - droit d'adhésion non payé annulé ;
   - demande de radiation en attente annulée (« Adhérent supprimé : motif ») : elle ne pourrait plus être
     validée ;
   - documents en production ou en échec annulés (ils ne seraient jamais produits), ainsi que
     l'attestation d'adhésion encore valide, comme à la radiation (RG-DOC-08) ;
   - inscriptions aux formations publiées qui n'ont pas commencé annulées, sans notification ; la place
     libérée revient à la liste d'attente (RG-FOR-03).
4. **Ce qui reste, sans le dossier** — factures, paiements, documents produits, échéances, campagnes et
   demandes restent en base, rattachés au dossier : la comptabilité n'est pas réécrite. Un document reste
   consultable avec le portefeuille du dossier supprimé (RG-PTF-02) ; de même pour une demande.
5. **Ce qui ignore désormais le dossier** :
   - planning des échéances, indicateur « Échéances sous n jours », mobilisation des recettes, export des
     échéances ;
   - états du rapport trimestriel (effectifs, surclassements, résiliations), statistiques recalculées ;
   - campagne de clôture (tableau, liste, nombres du rapport, rappels), alertes du tableau de bord ;
   - demandes « en attente de réponse » (alerte `reminders:concerns`, indicateur, tableau de bord) ;
   - honoraires (`statuses:refresh` ne les passe plus en impayé) ;
   - certification FNE (`fne:retry` ne soumet plus une facture qui serait certifiée sans client : elle
     attend son annulation par le centre) ;
   - nombre de dossiers du recalcul de bancabilité, comme le recalcul lui-même.

   Les états, rapports et statistiques **déjà produits** ne changent pas ; un recalcul ultérieur ne
   compte plus le dossier.
6. **Conservation** (PRD §7) — un dossier supprimé est anonymisé par `retention:purge` après la même
   durée que celui d'un radié (`retention.radiated_member_years`), comptée depuis la suppression ; radié
   puis supprimé, depuis la radiation. *À confirmer par le porteur du projet.*

## Ce qui remplace 05-BACKEND-SCHEMA §17

| Objet | Avant | Désormais |
|---|---|---|
| Adhérent brouillon sans document | `deleted_at` (RG-ADH-01) | inchangé |
| Adhérent actif ou radié | Interdite ; radiation seulement | `deleted_at`, avec motif, droit `members.delete` |
| Dossier Cabinet | Interdite ; clôture | `deleted_at`, avec motif, droit `members.delete` et `members.cabinet.view` |

## Restes à faire

- Le NCC d'un dossier supprimé peut de nouveau être inscrit (index unique partiel et contrôles
  d'exclusivité ignorent les dossiers supprimés) ; ses numéros d'adhésion et de client ne sont jamais
  réutilisés. Ses identifiants Flow (décision 0025) restent pris dans le centre.
- L'archive d'un CGA résilié (`ExportTerminatedCgaArchive`) ne liste pas les dossiers supprimés, alors
  que leurs paiements et échéances y figurent sans nom.
- Confirmer la durée de conservation d'un dossier supprimé (point 6).
