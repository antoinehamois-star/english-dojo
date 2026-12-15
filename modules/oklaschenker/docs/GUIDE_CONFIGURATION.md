# Guide de configuration — oklaschenker (Phase 1)

## 1. Accès à la page de configuration

Back-office > **Modules** > rechercher « Schenker - OK-LA » > bouton **Configurer**.

## 2. Importer la grille tarifaire

Section « Import de la grille tarifaire » :
1. Cliquer sur **Contrôler le fichier de référence embarqué**. Le module lit
   `data/schenker_tarifs_extraits.json` (fourni avec le module) et affiche un
   aperçu (nombre de départements, de paliers < 100 kg, de paliers > 100 kg).
2. Vérifier ces chiffres par rapport à `data/schenker_tarifs_extraits.csv`
   (lisible dans un tableur) si un contrôle humain supplémentaire est souhaité.
3. Cliquer sur **Confirmer l'import**. Cette action remplace intégralement les
   données tarifaires existantes en base.

Chaque import est journalisé (table `oklaschenker_import_log` et écran
« Journaux techniques »).

## 3. Configurer le transporteur

Section « Transporteur » :
- **Groupe de règles de taxe** : obligatoire avant activation. C'est le moteur
  de taxes standard de PrestaShop qui calcule la TVA/TTC affichée au client — le
  module ne calcule jamais de TVA lui-même.
- **Délai annoncé au client** : texte libre affiché sous le nom du transporteur
  dans le tunnel de commande (ex. « 2 à 4 jours ouvrés »).
- **Activer le transporteur** : bouton dédié en bas de la section. Bloqué tant
  qu'aucun groupe de taxe n'est sélectionné.

## 4. Suppléments appliqués automatiquement

Six suppléments au déclencheur non ambigu (cf.
`docs/ANALYSE_TECHNIQUE.md` §2.1) peuvent être activés/désactivés
individuellement :
- `URBAN_ZONE` — zone urbaine. Se déclenche par département (liste
  initialement fournie par Schenker, modifiable ensuite par le gestionnaire —
  voir section 4bis) **ou** par code postal exact (nouvelle liste fournie par
  Schenker le 05/10/2026, non modifiable depuis l'écran — voir section 4quater),
  les deux étant cumulatifs sans jamais déclencher un double supplément.
- `SEASONAL` — ajustement saisonnier (1er juin → 31 août).
- `SAFETY_QUALITY` — contribution sûreté et qualité.
- `ENERGY_CONTRIBUTION` — contribution Transition Énergétique.
- `FUEL_ADJUSTMENT` — ajustement gazole, 19,8 %, ajouté le 22/09/2026 (taux
  communiqué directement par le gestionnaire — absent du fichier source
  initial, voir `docs/RAPPORT_POINTS_BLOQUANTS.md`). Base de calcul précisée
  le 23/09/2026 : **tarif de base + sûreté/qualité + Région Parisienne**
  (quand applicable) — PAS la Transition Énergétique. Calculé après ces
  suppléments, jamais avant (voir `OklaSchenkerRateCalculator::calculate()`).
- `PARIS_REGION` — Région Parisienne, 6,67 € forfait par expédition (Table 4
  du 05/10/2026 ; 6,36 € jusqu'au 22/09/2026), liste de départements
  **distincte** de la zone urbaine (75, 76, 77, 78, 91, 92, 93, 94, 95 — voir
  section 4ter). Les deux suppléments se cumulent si un département figure
  dans les deux listes.

Tous les autres suppléments identifiés dans la grille (contre-remboursement,
RDV, magasinage, etc.) sont stockés en base pour information mais **ne sont
jamais appliqués automatiquement** : leur déclencheur ne peut pas être déduit
de façon fiable du panier PrestaShop.

## 4bis. Modifier la liste des départements en zone urbaine

Section « Zone urbaine (supplément URBAN_ZONE) » : liste actuelle affichée
sous forme d'étiquettes, chacune avec un bouton « × » pour la retirer
(confirmation demandée). Pour ajouter un ou plusieurs départements, saisir
leur(s) code(s) (ex. `77, 95`) dans le champ et cliquer sur « Ajouter ».
Cette liste est une décision du gestionnaire, indépendante d'un nouvel
import de la grille tarifaire (un import ne touche ni ne réinitialise cette
liste — seuls les paliers de poids/prix sont remplacés).

## 4ter. Modifier la liste des départements en Région Parisienne

Même mécanique que la section 4bis, dans le bloc « Région Parisienne
(supplément PARIS_REGION) » juste en dessous — liste indépendante de la zone
urbaine, avec ses propres boutons ajouter/retirer.

## 4quater. Zones précises par code postal exact (altitude, îles, centre urbain)

Depuis la grille Schenker du 05/10/2026, trois listes de **codes postaux
exacts** (et non plus seulement de départements) sont fournies par Schenker
et importées automatiquement avec la grille tarifaire (section 2) :
- codes postaux « centre urbain » (complète la liste par département du
  supplément `URBAN_ZONE`, voir ci-dessus) ;
- codes postaux « altitude » — change la ligne de prix utilisée dans la
  grille (ligne « Localités d'altitude » du département concerné au lieu de
  la ligne standard) ;
- codes postaux « îles » — même mécanique que l'altitude, avec la ligne
  « Iles » du département concerné.

Ces trois listes sont **intégralement remplacées à chaque import** de la
grille tarifaire (contrairement aux listes de départements des sections
4bis/4ter, qui peuvent être complétées manuellement et ne sont jamais
effacées par un import) : elles ne sont pas modifiables depuis cet écran.

**Important** : si un code postal est classé « altitude » ou « îles » mais
qu'aucune ligne de prix correspondante n'existe pour son département (cas du
département 20/Corse, classé « îles » sans aucun tarif dédié — la grille ne
couvre pas la livraison en Corse), le module **n'applique jamais** le tarif
standard par défaut : il renvoie explicitement « aucun tarif disponible,
devis manuel requis », visible dans l'outil « Tester un tarif » (section 5)
via la raison `NO_RATE_FOUND`.

## 5. Tester un tarif

Section « Tester un tarif » : saisir un code postal français et un poids en
kg, cliquer sur **Calculer**. Le résultat affiche :
- le tarif HT total et la règle appliquée (`less_100kg_flat_bracket` ou
  `over_100kg_per_100kg`) ;
- le détail des suppléments appliqués ;
- ou, si aucun tarif n'existe (destination hors grille, poids > 999 kg, etc.),
  la raison exacte et la mention « devis manuel requis ».

## 6. Anciens transporteurs Schenker

Section « Anciens transporteurs évoquant Schenker » : liste en lecture seule
des transporteurs existants dont le nom contient « SCHENKER » (hors le
transporteur créé par ce module). Un bouton **Désactiver** est disponible par
ligne, avec confirmation explicite obligatoire. Aucune suppression n'est
jamais proposée.

## 7. Champs réservés à une phase ultérieure

Les champs Mode, URL WSDL Test/Production, Access Key, Group ID, Numéro de
compte sont affichés pour préparer une Phase 2 (réservation SOAP) mais **ne
sont utilisés par aucun calcul en Phase 1**. Ils restent vides tant que
personne ne les renseigne ; aucune valeur n'est pré-remplie.

## Lignes « test tarifaire » dans le journal (depuis la 1.1.1)

Le bloc « Tester un tarif » est un simulateur en lecture seule : depuis la
version 1.1.1, il n'écrit plus rien, ni dans le journal technique
(`oklaschenker_log`), ni dans la table des calculs des paniers réels
(`oklaschenker_calc_log`).

Les lignes laissées par les versions précédentes (contexte `test_rate`,
message « Test tarifaire manuel exécuté », par exemple les ~1 440 lignes des
simulations du 14/12/2026) se retirent avec le bloc « Nettoyer les lignes de
test du journal » : il affiche leur nombre et leur période, puis demande une
case à cocher et une confirmation. La purge ne supprime que les lignes dont le
contexte ET le message correspondent exactement ; tout le reste (configuration,
imports, transporteurs, calculs des paniers et commandes) est conservé. Une
ligne `test_rate_purge` est ajoutée au journal pour garder la trace de la purge
(si la journalisation est activée).
