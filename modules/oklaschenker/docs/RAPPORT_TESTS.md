# Rapport de tests réellement exécutés — oklaschenker (Phase 1)

Commande exécutée : `php tests/RateCalculatorTest.php`
Environnement : PHP 8.4.19 CLI (sandbox de développement, sans PrestaShop).
Date d'exécution : 2026-10-05 14:21:22.
Résultat : **52/52 assertions PASS, 0 FAIL** (sortie brute intégrale ci-dessous, non modifiée).

```
Résultats des tests du moteur tarifaire (Phase 1, exécutés réellement en PHP CLI le 2026-10-05 14:21:22):
==============================================================================
[PASS] 1. Département standard (01, 5kg)
[PASS] 1. Prix HT département standard = fixture JSON — valeur = 30.92
[PASS] 2a. Département 06 est bien listé comme urbain dans la fixture
[PASS] 2b. Supplément zone urbaine appliqué pour le département 06
[PASS] 2c. Total HT = base + zone urbaine + sûreté/qualité + énergie + gazole (tous activés par défaut) — valeur = 66.66
[PASS] 3a. Code postal DOM-TOM (97200) résolu en département "97"
[PASS] 3b. Aucun tarif pour le département 97 (absent de la grille source)
[PASS] 3c. manual_quote_required = true pour destination exclue
[PASS] 4a0. Au moins un code postal altitude trouvé pour le département 04
[PASS] 4a1. Sans code postal précis, zone_type = standard — valeur = 'standard'
[PASS] 4a2. Code postal altitude du département 04 -> zone_type = altitude — valeur = 'altitude'
[PASS] 4a3. Prix HT standard (dept 04) = fixture JSON — valeur = 42.19
[PASS] 4a4. Prix HT altitude (dept 04) = fixture JSON, distinct du standard — valeur = 50.65
[PASS] 4b0. Au moins un code postal îles trouvé pour le département 17
[PASS] 4b1. Code postal îles du département 17 -> zone_type = iles — valeur = 'iles'
[PASS] 4b2. Prix HT standard (dept 17) = fixture JSON — valeur = 29.31
[PASS] 4b3. Prix HT îles (dept 17) = fixture JSON, distinct du standard — valeur = 36.77
[PASS] 4c0. Au moins un code postal corse classé "îles" trouvé (département 20)
[PASS] 4c1. Aucune ligne "Iles" pour le département 20 dans la fixture (vérifie l'absence de données, pas une valeur inventée)
[PASS] 4c2. Corse (code postal îles, dept 20) -> devis manuel requis, aucun repli sur le tarif standard
[PASS] 5. Poids 95kg (< 100kg) utilise la table less_100kg_rates
[PASS] 5. Prix HT palier 80-100 (dept 01) — valeur = 64.93
[PASS] 6a. 100kg exactement -> table less_100kg_rates (borne incluse)
[PASS] 6b. Prix HT à 100kg = palier 80-100 — valeur = 64.93
[PASS] 7a. 150kg (> 100kg) utilise la table over_100kg_rates
[PASS] 7b. Prix HT = poids/100 x prix_aux_100kg_ht (fixture JSON) — valeur = 92.76
[PASS] 8. Poids nul rejeté proprement
[PASS] 9. Poids panier à 0 (produit sans poids) bloque le calcul, aucun tarif inventé
[PASS] 10. Adresse sans code postal -> résolution département refusée
[PASS] 11. Département non couvert par la grille -> pas de tarif affiché
[PASS] 12a. Supplément saisonnier appliqué le 15 juillet
[PASS] 12b. Supplément saisonnier absent le 15 novembre
[PASS] 13a. Supplément ajustement gazole (19,8%) appliqué
[PASS] 13b. Montant gazole = 19,8% x (tarif de base + sûreté/qualité), département hors Région Parisienne — valeur = 6.39
[PASS] 13c. Supplément Région Parisienne appliqué pour le département 91
[PASS] 13d. Montant Région Parisienne = forfait fixe (6,67 €, Table 4 du 05/10/2026) — valeur = 6.67
[PASS] 13e. Supplément Région Parisienne absent pour un département hors liste (01)
[PASS] 13f. Supplément gazole appliqué pour Wissous (dept 91)
[PASS] 13g. Montant gazole = 19,8% x (tarif de base + sûreté/qualité + Région Parisienne), cas réel Wissous — valeur = 6.98
[PASS] 13h. Total HT = tarif de base + sûreté + énergie + Région Parisienne + gazole (formule corrigée) — valeur = 43.27
[PASS] 14. Poids agrégé multicolis traité de façon déterministe (agrégation réelle testée au niveau PrestaShop, non ici) — valeur = 55.27
[PASS] 15. Aucune clé TVA/TTC dans la trace moteur (délégué à PrestaShop)
[PASS] 15b. total_price_ht est bien un float positif
[PASS] 16a0. Département du code postal centre urbain déjà dans urban_departments (fixture réelle)
[PASS] 16a. Département retiré de la liste urbaine + aucun code postal précis -> pas de supplément zone urbaine
[PASS] 16b. Département retiré de la liste urbaine MAIS code postal "centre urbain" précis -> supplément zone urbaine déclenché quand même (OR logique)
[PASS] 17a0. Au moins un code postal îles trouvé pour le département 85
[PASS] 17a. Département 85 (standard), 150kg -> tarif trouvé (plus d'exclusion depuis désambiguïsation)
[PASS] 17b. Département 85 (code postal îles), 150kg -> tarif trouvé
[PASS] 17c. Prix HT standard dept 85 >100kg = fixture (valeurs les plus basses, désambiguïsées) — valeur = 83.1
[PASS] 17d. Prix HT îles dept 85 >100kg = fixture (valeurs les plus hautes, désambiguïsées), distinct du standard — valeur = 105.09
[PASS] 17e. Tarif îles dept 85 strictement supérieur au tarif standard (cohérence avec tous les autres départements îles)
==============================================================================
Total: 52 | PASS: 52 | FAIL: 0
```

## Historique des évolutions de cette suite

- **2026-08-06** : 25 assertions initiales (grille standard uniquement, zone
  urbaine par département, pas de supplément carburant, pas de Région
  Parisienne, pas de distinction altitude/îles).
- **22/09/2026 → 23/09/2026** : ajout des suppléments `FUEL_ADJUSTMENT` et
  `PARIS_REGION` (32 assertions) suite au cas réel Wissous/91320.
- **05/10/2026** : nouvelle grille tarifaire Schenker avec règles précises par
  code postal exact pour l'altitude, les îles et le centre urbain (voir
  `ANALYSE_TECHNIQUE.md`). Les tests 4 (ancien « aucune donnée altitude ») et
  13 (ancien « aucun supplément carburant ») sont remplacés par des tests sur
  données réelles. Ajout des tests 16 (mécanique OR département/code postal
  pour la zone urbaine) et 17 (désambiguïsation du département 85 Vendée
  >100kg, confirmée par recoupement de sources — voir ci-dessous). Total :
  **52 assertions**.

## Désambiguïsation département 85 (VENDEE), >100 kg — 05/10/2026

Le fichier source `+100KG` contenait deux lignes intitulées à l'identique
« 85 VENDEE Iles » (lignes 109 et 110), avec des montants différents :
- ligne 109 : 55,40 / 50,97 / 47,08 / 44,32 (aux 100 kg, paliers 101-299 à
  700-999) ;
- ligne 110 : 70,06 / 64,46 / 59,56 / 56,05.

Plutôt que de deviner laquelle est réellement « Iles », les sources
suivantes ont été recoupées :
1. La feuille `-100KG` du même fichier porte les deux lignes **correctement
   libellées** : « 85 VENDEE » (standard) et « 85 VENDEE Iles », avec un
   écart de prix cohérent (35,03 vs 27,70 € sur le premier palier, Iles >
   standard).
2. Dans `+100KG`, le département voisin « 86 VIENNE » (ligne 111, sans
   problème d'îles) affiche exactement les mêmes montants que la ligne 109
   (55,40 / 50,97 / 47,08 / 44,32) — cohérent avec le fait que Schenker
   regroupe des départements voisins dans la même zone tarifaire standard.
3. Sur tous les autres départements « Iles » de la grille, le tarif Iles est
   systématiquement supérieur au tarif standard (jamais l'inverse).

Conclusion (confirmée par ces trois recoupements, et par le gestionnaire le
05/10/2026 : « dans l'onglet île il y a des codes postaux, ils correspondent
aux tarifs vendée ile ») : la ligne 109 est le tarif standard du département
85 (étiquette erronée dans le fichier source), la ligne 110 est le tarif
« Iles ». Les deux ont été intégrées à `data/schenker_tarifs_extraits.json`
avec `zone_type` correct (`standard` / `iles`), couvertes par les tests 17a-17e.

## Correspondance avec les cas obligatoires de la spécification

| # | Cas demandé | Statut | Détail |
|---|---|---|---|
| 1 | Département standard | ✅ EXÉCUTÉ | Test 1 |
| 2 | Zone urbaine | ✅ EXÉCUTÉ | Test 2a-2c (déclencheur département) + Test 16 (déclencheur code postal exact, cumulatif) |
| 3 | Île | ✅ EXÉCUTÉ | Test 3a-3c (DOM-TOM absent de la grille → devis manuel) + Test 4b (île réelle avec tarif dédié) + Test 4c (Corse, île sans tarif → devis manuel) + Test 17 (désambiguïsation Vendée) |
| 4 | Altitude | ✅ EXÉCUTÉ | Test 4a — code postal d'altitude réel (dept 04), tarif dédié distinct du standard |
| 5 | Moins de 100 kg | ✅ EXÉCUTÉ | Test 5 |
| 6 | Exactement 100 kg | ✅ EXÉCUTÉ | Test 6a-6b |
| 7 | Plus de 100 kg | ✅ EXÉCUTÉ | Test 7a-7b |
| 8 | Poids nul | ✅ EXÉCUTÉ | Test 8 |
| 9 | Produit sans poids | ✅ EXÉCUTÉ (au niveau moteur) | Test 9 — l'agrégation panier réelle (produit → poids total) est côté PrestaShop, non exécutable ici, cf. ligne suivante |
| 9b | Agrégation panier PrestaShop → poids | ⛔ NON EXÉCUTÉ | Nécessite une instance PrestaShop réelle (Cart::getTotalWeight) |
| 10 | Adresse sans code postal | ✅ EXÉCUTÉ | Test 10 |
| 11 | Destination exclue | ✅ EXÉCUTÉ | Test 11 |
| 12 | Supplément saison | ✅ EXÉCUTÉ | Test 12a-12b |
| 13 | Supplément carburant | ✅ EXÉCUTÉ | Test 13a-13h — taux confirmé par le gestionnaire (19,8 %), base de calcul incluant sûreté/qualité et Région Parisienne |
| 14 | Panier multicolis | ✅ EXÉCUTÉ (au niveau moteur) | Test 14 — l'agrégation multi-produits réelle est côté PrestaShop, non exécutable ici |
| 15 | Montant HT et TTC | ✅ EXÉCUTÉ (HT) / ⛔ NON EXÉCUTÉ (TTC) | Test 15 — HT vérifié ; le calcul TTC est délégué au moteur de taxes PrestaShop, non simulable sans instance |
| 16 | Ancienne occurrence AD SCHENKER | ⛔ NON EXÉCUTÉ | Code de détection écrit (`OklaSchenkerLegacyCarrierDetector`), jamais exécuté contre une vraie base — aucune instance disponible |
| 17 | Installation et désinstallation | ⛔ NON EXÉCUTÉ | Nécessite une instance PrestaShop réelle |
| 18 | Simulation SOAP | 🚫 HORS PÉRIMÈTRE PHASE 1 | Aucun client SOAP livré (spécification Phase 1) |
| 19 | Erreur SOAP | 🚫 HORS PÉRIMÈTRE PHASE 1 | idem |
| 20 | Timeout | 🚫 HORS PÉRIMÈTRE PHASE 1 | idem |
| 21 | Réservation test | 🚫 HORS PÉRIMÈTRE PHASE 1 | idem |
| 22 | Annulation test | 🚫 HORS PÉRIMÈTRE PHASE 1 | idem |
| 23 | Sauvegarde du suivi | 🚫 HORS PÉRIMÈTRE PHASE 1 | idem |

**Légende** : ✅ EXÉCUTÉ = réellement lancé et vérifié dans cette session. ⛔ NON
EXÉCUTÉ = code écrit mais non vérifiable faute d'environnement PrestaShop réel.
🚫 HORS PÉRIMÈTRE = explicitement exclu par `SPEC_MODULE_PRESTASHOP_SCHENKER.md`.

Aucun de ces statuts n'est présenté comme « réussi » s'il n'a pas été
effectivement exécuté.
