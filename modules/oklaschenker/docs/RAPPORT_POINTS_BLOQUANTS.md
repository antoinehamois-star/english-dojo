# Rapport des points bloquants — oklaschenker (Phase 1)

## Bloquants pour une mise en production directe

1. **Aucune instance PrestaShop réelle disponible pendant ce développement.**
   Ni le dépôt du site OK-LA, ni une base de données, ni un environnement
   d'exécution PrestaShop n'étaient accessibles. Conséquence directe :
   - l'installation du module (`install()`, création du transporteur, création
     des tables) n'a **jamais été exécutée réellement** ;
   - l'intégration au tunnel de commande (`getOrderShippingCost*`) n'a **jamais
     été exécutée réellement** ;
   - le rapport des anciens transporteurs « AD SCHENKER » n'a **jamais été
     généré sur des données réelles**.
   Seul le moteur de calcul tarifaire pur PHP a été exécuté et vérifié (25
   tests, voir `RAPPORT_TESTS.md`).

   **Confirmation concrète de ce risque** : lors du premier essai d'installation
   sur un vrai PrestaShop 1.7.8.11 par le gestionnaire OK-LA, l'installation a
   échoué avec `PrestaShopException: La propriété Carrier->delay est vide.`
   Le champ `delay` du transporteur est obligatoire côté cœur PrestaShop
   (validation `ObjectModel`) ; `createOwnCarrier()` l'initialisait à tort avec
   une chaîne vide. Corrigé (commit suivant) en l'initialisant à une valeur
   neutre (« Délai à configurer »), remplacée ensuite par le gestionnaire via
   l'écran de configuration. Ce type d'erreur — invisible sans exécution
   réelle — est précisément ce que `README.md` demandait de vérifier en
   recette avant toute mise en production.

   **Deuxième confirmation, plus grave** : après correction du bug ci-dessus,
   l'accès à la page de configuration échouait systématiquement avec
   « Le contrôleur AdminOklaSchenkerController est manquant ou non valable. »,
   y compris après plusieurs purges de cache et réinstallations. Cause
   identifiée : le code utilisait de la syntaxe PHP 7.4+ (fonctions fléchées
   `fn (...) => ...`, propriété de classe typée `private Type $x;`) dans
   `AdminOklaSchenkerController.php`, `oklaschenker.php` et
   `OklaSchenkerArrayTariffRepository.php`. Sur un serveur exécutant une
   version de PHP antérieure à 7.4, ceci provoque une erreur de syntaxe
   fatale et silencieuse au chargement du fichier (les erreurs d'affichage
   sont désactivées en mode production dans `config/defines.inc.php`), que
   PrestaShop traduit en message générique « contrôleur manquant ». Corrigé
   en remplaçant ces constructions par leur équivalent compatible PHP 7.1+
   (closures classiques `function (...) { return ...; }`, propriété non
   typée avec annotation `@var`). Ce diagnostic n'aurait pas pu être posé
   sans les retours d'installation réels du gestionnaire OK-LA — la
   compatibilité PHP exacte du serveur cible n'était pas connue au moment du
   développement initial.

   **Troisième confirmation, la plus grave, ayant conduit à un changement
   d'architecture** : après correction du bug PHP 7.4 ci-dessus, l'accès à la
   page de configuration continuait à échouer avec le même message
   « Le contrôleur ... est manquant ou non valable. », de façon strictement
   reproductible à 100 % (à chaque tentative, tous les jours). Les hypothèses
   suivantes ont été testées puis **toutes écartées** avec le gestionnaire :
   - cache applicatif PrestaShop (`var/cache/{prod,dev}`) — vidé plusieurs
     fois, aucun effet ;
   - cache de classes PrestaShop (`class_index.php`) — supprimé, aucun effet ;
   - permissions ACL (`ps_tab` / `ps_authorization_role` / `ps_access`) —
     vérifiées en base, présentes et correctement liées au profil ;
   - OPcache serveur figé sur un ancien fichier — écarté en testant un
     **deuxième module de diagnostic** (`oklatest`, contrôleur minimal sans
     aucune dépendance) puis un **troisième**, sous un nom de fichier jamais
     vu du serveur (`oklaschenkerv2`) : échec strictement identique dans les
     deux cas ;
   - incident ponctuel de quota base de données OVH (`max_questions` /
     `max_user_connections`) — écarté par le gestionnaire lui-même, qui a fait
     remarquer à juste titre que l'échec est reproductible à 100 % sur
     plusieurs jours alors que les dépassements de quota observés dans les
     journaux sont ponctuels (quelques secondes toutes les 30–45 minutes) ;
     statistiquement incompatible avec un échec systématique.

   **Conclusion retenue** : cette installation PrestaShop spécifique ne
   parvient pas à résoudre/charger un `Tab` + `AdminController` fourni par un
   module tiers, quelle que soit sa simplicité, alors qu'un module tiers déjà
   installé sur ce même site (Smartsupp) fonctionne normalement en utilisant
   **`getContent()`** (formulaire de configuration affiché directement dans
   la liste des modules, via le bouton « Configurer », sans contrôleur
   dédié). Le gestionnaire a lui-même suggéré cette piste après plusieurs
   jours d'échecs identiques (« peut être que la solution est juste que le
   module ne s'affiche pas sur le coté mais d'une façon différente »). Le
   module a donc été refondu : toute la logique métier déjà écrite et testée
   (moteur tarifaire, import, détection des anciens transporteurs, journaux,
   zone dangereuse) est conservée à l'identique, mais son point d'entrée
   back-office est désormais `oklaschenker::getContent()` et non plus un
   `Tab`/`AdminController` séparé. `install()`/`uninstall()` ne créent plus
   aucun `Tab`. Voir l'en-tête de `oklaschenker.php` et `ANALYSE_TECHNIQUE.md`
   §4 pour le détail.

   Cette bascule d'architecture n'a, comme les points précédents, pu être
   décidée qu'à partir des retours d'installation réels — elle n'était pas
   anticipable au moment du développement initial hors ligne.

   **Cinquième confirmation, la plus subtile** : une fois `getContent()`
   fonctionnel et le transporteur activé (taxe/délai enregistrés, grille
   importée, moteur validé sur deux cas réels via l'outil de test — 20 kg et
   110 kg vers Paris), **le transporteur restait invisible dans le tunnel de
   commande**, quelles que soient l'activation, l'association boutique, les
   groupes clients, les zones ou les restrictions par fiche produit — toutes
   vérifiées correctes en base par requêtes SQL directes avec le
   gestionnaire. Une version de diagnostic journalisant systématiquement
   chaque sortie de `getOrderShippingCost()` (y compris les cas jusque-là
   silencieux) a confirmé que **le module n'était jamais appelé du tout**.
   Cause identifiée en lisant directement `classes/Carrier.php` du dépôt
   officiel PrestaShop 1.7.8.11 (`Carrier::getCarriers()`, appelée par
   `getCarriersForOrder()`) : les transporteurs de type module ne sont inclus
   dans la liste des transporteurs éligibles au tunnel de commande que si
   `need_range = 1` (condition SQL exacte :
   `AND (c.is_module = 0 OR c.need_range = 1)`). `createOwnCarrier()`
   initialisait ce champ à `false`, en supposant à tort qu'un transporteur
   externe (`shipping_external = true`) n'en avait pas besoin — alors que
   `need_range` conditionne en réalité l'apparition même du transporteur dans
   la liste, indépendamment de `shipping_external`. Corrigé (mis à `true`),
   avec une correction automatique supplémentaire à chaque activation du
   transporteur (`processActivateCarrier()`) pour rattraper les transporteurs
   déjà créés par une version antérieure sans réinstallation. Ce bug n'avait
   pu être détecté par aucun des 25 tests du moteur tarifaire (qui testent le
   calcul pur, jamais l'éligibilité du transporteur côté PrestaShop), ni par
   une simple relecture du code sans exécution réelle.

   **Sixième confirmation, découverte en corrigeant la cinquième** : après
   correctif `need_range` et un cycle « Désinstaller / Réinstaller » complet
   du module (fait par le gestionnaire pour repartir propre), le transporteur
   restait invisible. Cause : `Module::uninstall()` (méthode du cœur
   PrestaShop, appelée par `parent::uninstall()` dans notre propre
   `uninstall()`) marque automatiquement `deleted = 1` sur tout transporteur
   dont `external_module_name` correspond au module désinstallé — y compris
   quand notre propre code ne supprime rien intentionnellement. Or
   `Carrier::getCarriers()` filtre explicitement `WHERE c.deleted = 0`, donc
   un transporteur marqué supprimé reste invisible même avec `active = 1` et
   `need_range = 1` corrects. Corrigé en restaurant `deleted = false` à la
   fois dans `install()` (si le transporteur existant retrouvé via
   `OKLASCHENKER_CARRIER_ID` est supprimé) et dans `processActivateCarrier()`
   (à chaque clic sur Activer/Désactiver), pour que la réactivation seule
   suffise à rattraper ce cas — le Gestionnaire SQL de PrestaShop
   n'autorisant de toute façon que des requêtes `SELECT`, une correction en
   base directe n'était pas possible pour le gestionnaire.

   **Quatrième confirmation** : une fois la page de configuration effectivement
   accessible via `getContent()`, l'enregistrement du formulaire (groupe de
   taxe + délai) provoquait une erreur 500 Symfony : « Attempted to call an
   undefined method named "hasPermission" of class "Profile". ». Cause :
   `canWrite()` appelait `Profile::hasPermission(...)`, une méthode qui
   n'existe pas dans l'API PrestaShop réelle (confusion avec une API d'un
   autre framework). Corrigé en utilisant `Tab::checkTabRights()`, la
   méthode réellement utilisée par le cœur PrestaShop
   (`AdminController::viewAccess()`) pour vérifier les droits de l'employé
   connecté sur un onglet donné. Ce bug bloquait uniquement l'enregistrement
   (POST), pas l'affichage de la page — d'où sa découverte seulement au
   moment de cliquer sur « Enregistrer ». Comme les points précédents, ce
   diagnostic n'était possible qu'avec un retour d'utilisation réel.

2. **Deux fichiers de la mission initiale jamais fournis** :
   `OKLA-Schenker-tariff-spec-v1.xlsx` et `.json`. Remplacés par
   `schenker_tarifs_extraits.{json,csv}`, qui portent eux-mêmes la mention
   *« Validation humaine requise avant utilisation en production »* — cette
   validation humaine reste à faire par un responsable OK-LA/Schenker avant
   d'utiliser les tarifs en clientèle réelle.

3. ~~**Liste des départements « Région parisienne » non fournie**~~ —
   **résolu le 22/09/2026.** En reconstituant le cas Wissous/91320 avec le
   gestionnaire (voir point 5 ci-dessous), le montant du supplément lui-même
   s'est aussi révélé inexact : la source initiale indiquait 3,36 €, alors
   que le gestionnaire confirme **6,36 €** par expédition. Le périmètre
   géographique a également été confirmé : **75, 76, 77, 78, 91, 92, 93, 94,
   95** — une liste volontairement différente de la zone urbaine (`URBAN_ZONE`,
   supplément distinct, cumulable). Activé comme sixième supplément
   automatique (`PARIS_REGION`), avec sa propre table de départements gérable
   depuis l'écran Configurer (mêmes boutons ajouter/retirer que la zone
   urbaine), et réamorçage automatique de la table et de la liste par défaut
   sur les sites déjà installés (pas de réinstallation requise).

4. ~~**Aucune règle d'altitude, de gabarit ou de poids volumétrique n'est
   appliquée au tarif calculé.**~~ — **résolu partiellement le 05/10/2026**
   pour la composante tarifaire altitude (voir point 7 ci-dessous : la
   nouvelle grille Schenker fournit des lignes de prix dédiées « Localités
   d'altitude » par département, déclenchées par code postal exact). La
   question du gabarit / poids volumétrique reste, elle, non résolue : un
   tableau des contraintes de service DB SCHENKER (fourni par le gestionnaire
   le 14/08/2026 : plafonds de poids, dimensions, volume et une ligne
   « Densité minimale (national) : 50 kg/m³ » par type de service
   system/pallet) a été analysé. Il donne des **limites d'éligibilité
   physiques**, pas une formule de tarification : il ne précise à aucun
   endroit ce qui se passe en dessous de ce seuil de densité (facturation au
   poids volumétrique recalculé ? refus du colis ? autre ?). En l'absence de
   cette information, **le tarif calculé n'est toujours basé que sur le poids
   réel**, hors composante altitude — aucune formule n'a été inventée. Un
   avertissement (pas un correctif de prix) a été ajouté sur la page commande
   du back-office : si les dimensions des produits sont renseignées dans le
   catalogue, le module calcule la densité réelle de la commande et signale
   visuellement quand elle est sous 50 kg/m³, pour une vérification manuelle
   avant expédition. Si les dimensions ne sont pas renseignées en fiche
   produit, aucun avertissement n'est affiché (pas d'estimation sur donnée
   absente). Seul le plafond réel de la grille de prix (999 kg) reste
   appliqué au calcul lui-même.

7. ~~**Précision géographique insuffisante pour l'altitude, les îles et le
   centre urbain**~~ — **résolu le 05/10/2026.** Le gestionnaire a fourni une
   nouvelle grille tarifaire (`TARIF_SCHENKER.xlsx`) avec : (a) des lignes de
   prix dédiées par département pour les zones « Localités d'altitude » et
   « Iles » (en plus de la ligne standard), (b) trois listes de codes postaux
   exacts (pas de simples départements) pour le centre urbain, l'altitude et
   les îles, extraites des feuilles `CENTRE URBAIN` / `ALTITUDE` / `ILES`, et
   (c) une « Table 4 » mise à jour des montants de 19 suppléments fixes
   (notamment sûreté/qualité 1,30→1,36 €, Région Parisienne et zone urbaine
   6,36→6,67 €). Trois points ont été confirmés directement par le
   gestionnaire avant implémentation plutôt que devinés :
   - taux « ajustement gazole » inchangé (19,8 %, absent de la Table 4) ;
   - la zone urbaine se déclenche par département (liste existante) **OU**
     par code postal exact (nouvelle liste), les deux étant cumulatifs sans
     double supplément (« il y a les départements qui restent et quand un
     code postal exact se déclenche alors c'est le prix référent à ce code
     qui fonctionne ») ;
   - aucune livraison en Corse (« nous ne livrons pas en corse ») — les
     codes postaux corses sont bien classés « îles » dans la source, mais
     volontairement **sans aucune ligne de prix dédiée** pour le département
     20 : le moteur ne fait **aucun repli automatique sur le tarif
     standard** dans ce cas, il renvoie explicitement « devis manuel
     requis » (`REASON_NO_RATE_FOUND`), pour ne jamais appliquer un tarif qui
     ne correspond pas à une destination non livrée.

   Implémenté comme une colonne `zone_type` (`standard`/`altitude`/`iles`)
   sur les tables de paliers de prix et trois nouvelles tables de codes
   postaux exacts (`oklaschenker_centre_urbain_postcode`,
   `oklaschenker_altitude_postcode`, `oklaschenker_iles_postcode`), avec
   réamorçage automatique (ajout de colonne + import) à l'ouverture de
   l'écran Configurer pour les sites déjà installés, sans réinstallation.
   Voir `classes/OklaSchenkerRateCalculator.php::resolveZoneType()` et les
   tests 4 et 16 de `tests/RateCalculatorTest.php`.

   **Complément — désambiguïsation département 85 (VENDEE), >100 kg** : le
   fichier source contenait deux lignes `+100KG` intitulées à l'identique
   « 85 VENDEE Iles » avec des montants différents, une erreur de libellé
   manifeste. Plutôt que de deviner laquelle était la vraie ligne « Iles »,
   les données ont été recoupées avec la feuille `-100KG` (où les deux
   lignes sont correctement libellées, avec le même écart de montants) et
   avec le département voisin 86 VIENNE (valeurs standard identiques à la
   ligne 85 mal étiquetée) — confirmé par le gestionnaire le 05/10/2026
   (« dans l'onglet île il y a des codes postaux, ils correspondent aux
   tarifs vendée ile »). Voir `docs/RAPPORT_TESTS.md` pour le détail complet
   du recoupement.

5. ~~**Aucun supplément « carburant » distinct** n'existe dans la source~~ —
   **résolu le 22/09/2026.** Un écart de prix constaté en production
   (28,31 € affiché pour le département 91/23 kg, ne correspondant pas au
   tarif réel attendu par le gestionnaire) a été investigué en comparant deux
   extraits à jour de la grille Schenker fournis par le gestionnaire
   (`-100kg.xlsx`, `+100kg.xlsx`). Ces fichiers font apparaître une ligne
   **« ajustement gazole »** totalement absente du fichier source initial
   (`schenker_tarifs_extraits.json`) et donc jamais appliquée. Les deux
   exemples chiffrés des fichiers donnaient des taux incohérents entre eux
   (~25,6 % et ~26,5 % du tarif de base) — plutôt que de recalculer un taux
   à partir de ces exemples, le taux exact a été demandé et confirmé
   directement par le gestionnaire : **19,8 % du tarif de base HT, par
   expédition, sans restriction saisonnière**. Implémenté comme cinquième
   supplément automatique (`FUEL_ADJUSTMENT`), avec réamorçage automatique de
   sa définition en base à l'ouverture de l'écran Configurer (pas besoin de
   réinstaller le module pour les sites déjà en production). Voir
   `classes/OklaSchenkerRateCalculator.php` (constante
   `SURCHARGE_FUEL_ADJUSTMENT`) et le test 13 mis à jour dans
   `tests/RateCalculatorTest.php`.

   **Complément du 23/09/2026** : après réconciliation du cas Wissous/91320
   avec la facture réelle, le gestionnaire a précisé que la base de calcul du
   gazole n'est pas le seul tarif de base, mais **tarif de base + sûreté/
   qualité + Région Parisienne (quand applicable)** — explicitement PAS la
   Transition Énergétique. `calculate()` calcule désormais `SAFETY_QUALITY`
   et `PARIS_REGION` avant `FUEL_ADJUSTMENT` et transmet leurs montants à
   `computeSurchargeAmount()` via le paramètre `$supplementsByCode`, pour que
   le gazole s'appuie sur les montants réels de ce calcul plutôt que sur une
   base recalculée séparément. Cas Wissous (dept 91, 23 kg) recalculé :
   25,96 (base) + 1,30 (sûreté) + 1,05 (énergie) + 6,36 (Région Parisienne) +
   6,66 (gazole = 19,8 % × (25,96+1,30+6,36)) = **41,33 € HT**.

## Hors périmètre — assumé, pas un manque

6. **Aucun appel SOAP, aucune réservation, aucune étiquette** : exclu
   explicitement de la Phase 1 par `SPEC_MODULE_PRESTASHOP_SCHENKER.md`. La
   documentation `ConnectBookingWebservice_v1.3.3.xlsx` a été analysée et
   synthétisée (`ANALYSE_TECHNIQUE.md` §3) pour préparer une Phase 2 sans
   perte d'information, mais aucun code d'appel n'est livré.

## Non-invention — rappel des choix de conception associés

- Aucun identifiant Schenker (Access Key, numéro de compte) n'est pré-rempli.
- Aucun tarif, aucun seuil, aucune règle non présents dans
  `schenker_tarifs_extraits.json` n'ont été ajoutés.
- Quand une donnée manque pour calculer un tarif fiable, le module renvoie
  explicitement « aucun tarif disponible / devis manuel requis » plutôt que
  d'estimer une valeur.

## Recommandation

Avant toute activation en production : installer sur un environnement de
recette OK-LA réel, exécuter le rapport de détection des anciens
transporteurs, importer et contrôler la grille, faire valider les 4
suppléments automatiques par un responsable métier, puis passer plusieurs
commandes de test avant d'activer le transporteur pour la clientèle.
