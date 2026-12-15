<?php
/**
 * Suite de tests exécutable en PHP CLI pur, sans PrestaShop.
 *
 * Usage : php tests/RateCalculatorTest.php
 *
 * Chaque cas de la liste "TESTS OBLIGATOIRES" de la spécification qui est
 * réellement applicable à la Phase 1 (calcul local, pas de SOAP/réservation)
 * est couvert ici avec des données réelles extraites de
 * data/schenker_tarifs_extraits.json — aucune valeur n'est inventée.
 *
 * Les cas hors périmètre Phase 1 (SOAP, réservation, annulation, suivi,
 * install/uninstall PrestaShop, anciens transporteurs AD SCHENKER) sont
 * listés en fin de sortie comme NON TESTABLES ICI, avec la raison, plutôt
 * que simulés.
 */

declare(strict_types=1);

// Sécurité : ce script ne doit jamais être exécutable depuis le web.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/../classes/OklaSchenkerTariffRepositoryInterface.php';
require_once __DIR__ . '/../classes/OklaSchenkerRateCalculator.php';
require_once __DIR__ . '/../classes/OklaSchenkerArrayTariffRepository.php';
require_once __DIR__ . '/../classes/OklaSchenkerAddressResolver.php';

final class TestRunner
{
    private int $pass = 0;
    private int $fail = 0;
    /** @var array<int, array{name:string,ok:bool,detail:string}> */
    private array $results = [];

    public function assertTrue(string $name, bool $condition, string $detail = ''): void
    {
        if ($condition) {
            $this->pass++;
        } else {
            $this->fail++;
        }
        $this->results[] = ['name' => $name, 'ok' => $condition, 'detail' => $detail];
    }

    public function assertSame($expected, $actual, string $name): void
    {
        $ok = $expected === $actual;
        $detail = $ok ? sprintf('valeur = %s', var_export($actual, true))
            : sprintf('attendu %s, obtenu %s', var_export($expected, true), var_export($actual, true));
        $this->assertTrue($name, $ok, $detail);
    }

    public function summary(): int
    {
        echo str_repeat('=', 78) . "\n";
        foreach ($this->results as $r) {
            printf("[%s] %s%s\n", $r['ok'] ? 'PASS' : 'FAIL', $r['name'], $r['detail'] !== '' ? ' — ' . $r['detail'] : '');
        }
        echo str_repeat('=', 78) . "\n";
        printf("Total: %d | PASS: %d | FAIL: %d\n", $this->pass + $this->fail, $this->pass, $this->fail);

        return $this->fail === 0 ? 0 : 1;
    }
}

$dataFile = __DIR__ . '/../data/schenker_tarifs_extraits.json';
$repo = OklaSchenkerArrayTariffRepository::fromJsonFile($dataFile);
$calc = new OklaSchenkerRateCalculator($repo);
$resolver = new OklaSchenkerAddressResolver();
$t = new TestRunner();

// Fixtures : valeurs relevées directement dans schenker_tarifs_extraits.json
$json = json_decode(file_get_contents($dataFile), true);
$findRate = static function (array $rows, string $dept, float $min, string $zoneType = 'standard') {
    foreach ($rows as $r) {
        if ($r['department'] === $dept && (float) $r['min_kg'] === $min && ($r['zone_type'] ?? 'standard') === $zoneType) {
            return $r;
        }
    }
    throw new RuntimeException("fixture introuvable dept=$dept min=$min zone_type=$zoneType");
};
$findSurchargeAmount = static function (array $surcharges, string $needle): float {
    foreach ($surcharges as $s) {
        if (stripos($s['label'], $needle) !== false) {
            return (float) $s['amount'];
        }
    }
    throw new RuntimeException("supplément introuvable: $needle");
};
$safetyAmount = $findSurchargeAmount($json['surcharges_raw'], 'Contribution sûreté et qualité');
$energyAmount = $findSurchargeAmount($json['surcharges_raw'], 'Contribution Transition Energétique');
$fuelPct = $findSurchargeAmount($json['surcharges_raw'], 'gazole');
$parisRegionAmount = $findSurchargeAmount($json['surcharges_raw'], 'Région Parisienne');

// ---------------------------------------------------------------------
// 1. Département standard (01 - AIN), poids dans le premier palier < 100kg
// ---------------------------------------------------------------------
$fixture = $findRate($json['less_100kg_rates'], '01', 1.0);
$r = $calc->calculate('01', '', 5.0);
$t->assertTrue('1. Département standard (01, 5kg)', $r['ok'] === true);
$t->assertSame((float) $fixture['price_ht'], $r['base_price_ht'], '1. Prix HT département standard = fixture JSON');

// ---------------------------------------------------------------------
// 2. Zone urbaine (06 fait partie de urban_departments)
// ---------------------------------------------------------------------
$t->assertTrue('2a. Département 06 est bien listé comme urbain dans la fixture', in_array('06', $json['urban_departments'], true));
$fixtureUrban = $findRate($json['less_100kg_rates'], '06', 1.0);
// Date hors fenêtre saisonnière (juin-août) pour isoler le seul supplément zone urbaine.
$r = $calc->calculate('06', '', 5.0, new DateTimeImmutable('2026-11-15'));
$urbanSupplement = null;
foreach ($r['supplements'] as $s) {
    if ($s['code'] === OklaSchenkerRateCalculator::SURCHARGE_URBAN_ZONE) {
        $urbanSupplement = $s;
    }
}
$t->assertTrue('2b. Supplément zone urbaine appliqué pour le département 06', $urbanSupplement !== null);
// Hors saison : les 3 suppléments "toujours actifs" (sûreté+qualité, énergie, gazole)
// s'ajoutent aussi par défaut, en plus du supplément zone urbaine testé ici. Le
// département 06 n'est pas en Région Parisienne, donc la base du gazole ne comprend
// ici que le tarif de base + la sûreté/qualité (voir formule confirmée le 23/09/2026).
$fuelAmount = round(((float) $fixtureUrban['price_ht'] + $safetyAmount) * $fuelPct / 100.0, 2);
$t->assertSame(
    round((float) $fixtureUrban['price_ht'] + $urbanSupplement['amount'] + $safetyAmount + $energyAmount + $fuelAmount, 2),
    $r['total_price_ht'],
    '2c. Total HT = base + zone urbaine + sûreté/qualité + énergie + gazole (tous activés par défaut)'
);

// ---------------------------------------------------------------------
// 3. Île / destination exclue (DOM-TOM, ex. 971 Martinique) — aucune règle dans la source
// ---------------------------------------------------------------------
$resolved = $resolver->resolveDepartment(['postcode' => '97200', 'country_iso' => 'FR']);
$t->assertTrue('3a. Code postal DOM-TOM (97200) résolu en département "97"', $resolved['ok'] === true && $resolved['department'] === '97');
$r = $calc->calculate('97', '97200', 10.0);
$t->assertTrue('3b. Aucun tarif pour le département 97 (absent de la grille source)', $r['ok'] === false && $r['reason'] === OklaSchenkerRateCalculator::REASON_NO_RATE_FOUND);
$t->assertTrue('3c. manual_quote_required = true pour destination exclue', $r['manual_quote_required'] === true);

// ---------------------------------------------------------------------
// 4. Zones précises par code postal exact (altitude / îles), fournies par Schenker le
//    05/10/2026 — remplace l'ancien test "absence d'altitude" (la grille initiale n'avait
//    aucune donnée altitude/îles ; ce n'est plus le cas). Confirmé par le gestionnaire :
//    "nous ne livrons pas en corse" pour le cas 4c (aucun repli automatique sur standard).
// ---------------------------------------------------------------------
// 4a. Altitude : un code postal du département 04 classé "altitude" doit utiliser la
//     ligne "Localités d'altitude" (prix plus élevé que la ligne standard du même poids).
$fixtureStd04 = $findRate($json['less_100kg_rates'], '04', 1.0, 'standard');
$fixtureAlt04 = $findRate($json['less_100kg_rates'], '04', 1.0, 'altitude');
$altitudePostcode04 = null;
foreach ($json['altitude_postcodes'] as $row) {
    if ($row['department'] === '04') {
        $altitudePostcode04 = $row['postcode'];
        break;
    }
}
$t->assertTrue('4a0. Au moins un code postal altitude trouvé pour le département 04', $altitudePostcode04 !== null);
$rStd04 = $calc->calculate('04', '', 5.0);
$rAlt04 = $calc->calculate('04', $altitudePostcode04, 5.0);
$t->assertSame('standard', $rStd04['zone_type'], '4a1. Sans code postal précis, zone_type = standard');
$t->assertSame('altitude', $rAlt04['zone_type'], '4a2. Code postal altitude du département 04 -> zone_type = altitude');
$t->assertSame((float) $fixtureStd04['price_ht'], $rStd04['base_price_ht'], '4a3. Prix HT standard (dept 04) = fixture JSON');
$t->assertSame((float) $fixtureAlt04['price_ht'], $rAlt04['base_price_ht'], '4a4. Prix HT altitude (dept 04) = fixture JSON, distinct du standard');

// 4b. Îles : un code postal du département 17 classé "îles" doit utiliser la ligne de
//     prix "Iles" (plus élevée que la ligne standard du même poids).
$fixtureStd17 = $findRate($json['less_100kg_rates'], '17', 1.0, 'standard');
$fixtureIles17 = $findRate($json['less_100kg_rates'], '17', 1.0, 'iles');
$ilesPostcode17 = null;
foreach ($json['iles_postcodes'] as $row) {
    if ($row['department'] === '17') {
        $ilesPostcode17 = $row['postcode'];
        break;
    }
}
$t->assertTrue('4b0. Au moins un code postal îles trouvé pour le département 17', $ilesPostcode17 !== null);
$rStd17 = $calc->calculate('17', '', 5.0);
$rIles17 = $calc->calculate('17', $ilesPostcode17, 5.0);
$t->assertSame('iles', $rIles17['zone_type'], '4b1. Code postal îles du département 17 -> zone_type = iles');
$t->assertSame((float) $fixtureStd17['price_ht'], $rStd17['base_price_ht'], '4b2. Prix HT standard (dept 17) = fixture JSON');
$t->assertSame((float) $fixtureIles17['price_ht'], $rIles17['base_price_ht'], '4b3. Prix HT îles (dept 17) = fixture JSON, distinct du standard');

// 4c. Corse (département 20) : les codes postaux corses sont classés "îles" dans la
//     source, mais il n'existe volontairement AUCUNE ligne de prix "Iles" pour le
//     département 20 (la grille Schenker ne couvre que des îles comme Oléron/Ré/Yeu).
//     Confirmé par le gestionnaire le 05/10/2026 : "nous ne livrons pas en corse" —
//     doit donc déclencher un devis manuel, PAS un repli silencieux sur le tarif standard.
$ilesPostcode20 = null;
foreach ($json['iles_postcodes'] as $row) {
    if ($row['department'] === '20') {
        $ilesPostcode20 = $row['postcode'];
        break;
    }
}
$t->assertTrue('4c0. Au moins un code postal corse classé "îles" trouvé (département 20)', $ilesPostcode20 !== null);
$hasIlesRow20 = false;
foreach ($json['less_100kg_rates'] as $row) {
    if ($row['department'] === '20' && ($row['zone_type'] ?? 'standard') === 'iles') {
        $hasIlesRow20 = true;
        break;
    }
}
$t->assertTrue('4c1. Aucune ligne "Iles" pour le département 20 dans la fixture (vérifie l\'absence de données, pas une valeur inventée)', $hasIlesRow20 === false);
$rCorse = $calc->calculate('20', $ilesPostcode20, 5.0);
$t->assertTrue(
    '4c2. Corse (code postal îles, dept 20) -> devis manuel requis, aucun repli sur le tarif standard',
    $rCorse['ok'] === false && $rCorse['reason'] === OklaSchenkerRateCalculator::REASON_NO_RATE_FOUND && $rCorse['manual_quote_required'] === true
);

// ---------------------------------------------------------------------
// 5. Moins de 100 kg (dernier palier, ex. 80-100 pour dept 01)
// ---------------------------------------------------------------------
$fixture80 = $findRate($json['less_100kg_rates'], '01', 80.0);
$r = $calc->calculate('01', '', 95.0);
$t->assertTrue('5. Poids 95kg (< 100kg) utilise la table less_100kg_rates', $r['rule_applied'] === 'less_100kg_flat_bracket');
$t->assertSame((float) $fixture80['price_ht'], $r['base_price_ht'], '5. Prix HT palier 80-100 (dept 01)');

// ---------------------------------------------------------------------
// 6. Exactement 100 kg — doit utiliser le palier 80-100 de la table < 100kg (borne incluse)
// ---------------------------------------------------------------------
$r = $calc->calculate('01', '', 100.0);
$t->assertTrue('6a. 100kg exactement -> table less_100kg_rates (borne incluse)', $r['rule_applied'] === 'less_100kg_flat_bracket');
$t->assertSame((float) $fixture80['price_ht'], $r['base_price_ht'], '6b. Prix HT à 100kg = palier 80-100');

// ---------------------------------------------------------------------
// 7. Plus de 100 kg — tarification au 100kg
// ---------------------------------------------------------------------
$fixtureOver = $findRate($json['over_100kg_rates'], '01', 101.0);
$r = $calc->calculate('01', '', 150.0);
$expectedBase = round((150.0 / 100.0) * (float) $fixtureOver['price_per_100kg_ht'], 2);
$t->assertTrue('7a. 150kg (> 100kg) utilise la table over_100kg_rates', $r['rule_applied'] === 'over_100kg_per_100kg');
$t->assertSame($expectedBase, $r['base_price_ht'], '7b. Prix HT = poids/100 x prix_aux_100kg_ht (fixture JSON)');

// ---------------------------------------------------------------------
// 8. Poids nul
// ---------------------------------------------------------------------
$r = $calc->calculate('01', '', 0.0);
$t->assertTrue('8. Poids nul rejeté proprement', $r['ok'] === false && $r['reason'] === OklaSchenkerRateCalculator::REASON_INVALID_WEIGHT);

// ---------------------------------------------------------------------
// 9. Produit sans poids (poids total panier = 0, équivalent au cas 8 au niveau du moteur ;
//    l'agrégation panier -> poids total est de la responsabilité de la couche PrestaShop,
//    non testable ici sans instance PrestaShop, cf. RAPPORT_TESTS.md)
// ---------------------------------------------------------------------
$r = $calc->calculate('01', '', 0.0);
$t->assertTrue('9. Poids panier à 0 (produit sans poids) bloque le calcul, aucun tarif inventé', $r['ok'] === false);

// ---------------------------------------------------------------------
// 10. Adresse sans code postal
// ---------------------------------------------------------------------
$resolved = $resolver->resolveDepartment(['postcode' => '', 'country_iso' => 'FR']);
$t->assertTrue('10. Adresse sans code postal -> résolution département refusée', $resolved['ok'] === false && $resolved['reason'] === OklaSchenkerAddressResolver::REASON_MISSING_POSTCODE);

// ---------------------------------------------------------------------
// 11. Destination exclue (département inexistant dans la grille, ex. code fictif "99" hors Monaco)
// ---------------------------------------------------------------------
$r = $calc->calculate('50X', '', 10.0); // code invalide, ne matchera aucune entrée
$t->assertTrue('11. Département non couvert par la grille -> pas de tarif affiché', $r['ok'] === false && $r['reason'] === OklaSchenkerRateCalculator::REASON_NO_RATE_FOUND);

// ---------------------------------------------------------------------
// 12. Supplément saison (1er juin - 31 août)
// ---------------------------------------------------------------------
$inSeason = new DateTimeImmutable('2026-07-15');
$outOfSeason = new DateTimeImmutable('2026-11-15');
$rIn = $calc->calculate('01', '', 5.0, $inSeason);
$rOut = $calc->calculate('01', '', 5.0, $outOfSeason);
$hasSeasonalIn = false;
foreach ($rIn['supplements'] as $s) {
    if ($s['code'] === OklaSchenkerRateCalculator::SURCHARGE_SEASONAL) {
        $hasSeasonalIn = true;
    }
}
$hasSeasonalOut = false;
foreach ($rOut['supplements'] as $s) {
    if ($s['code'] === OklaSchenkerRateCalculator::SURCHARGE_SEASONAL) {
        $hasSeasonalOut = true;
    }
}
$t->assertTrue('12a. Supplément saisonnier appliqué le 15 juillet', $hasSeasonalIn === true);
$t->assertTrue('12b. Supplément saisonnier absent le 15 novembre', $hasSeasonalOut === false);

// ---------------------------------------------------------------------
// 13. Supplément carburant (ajustement gazole) — absent du fichier source initial
//     (une "Contribution Transition Energétique" existait déjà, mais aucune ligne
//     "gazole"/"carburant" distincte). Confirmé réel et communiqué par le gestionnaire
//     le 22/09/2026 (19,8 %) — ajouté depuis à AUTO_SURCHARGE_CODES. Sa base de calcul
//     a été précisée le 23/09/2026 : tarif de base + sûreté/qualité + Région Parisienne
//     (quand applicable) — PAS la Transition Énergétique. On vérifie ici le cas sans
//     Région Parisienne (dept 01) : base = tarif de base + sûreté uniquement.
// ---------------------------------------------------------------------
$fixture01 = $findRate($json['less_100kg_rates'], '01', 1.0);
$r = $calc->calculate('01', '', 5.0, new DateTimeImmutable('2026-11-15')); // hors saison, isole le supplément gazole
$fuelSupplement = null;
foreach ($r['supplements'] as $s) {
    if ($s['code'] === OklaSchenkerRateCalculator::SURCHARGE_FUEL_ADJUSTMENT) {
        $fuelSupplement = $s;
    }
}
$t->assertTrue('13a. Supplément ajustement gazole (19,8%) appliqué', $fuelSupplement !== null);
$t->assertSame(
    round(((float) $fixture01['price_ht'] + $safetyAmount) * $fuelPct / 100.0, 2),
    $fuelSupplement['amount'] ?? null,
    '13b. Montant gazole = 19,8% x (tarif de base + sûreté/qualité), département hors Région Parisienne'
);

// ---------------------------------------------------------------------
// 13c/13d. Supplément Région Parisienne — DISTINCT de la zone urbaine (liste de
//     départements propre : 75, 76, 77, 78, 91, 92, 93, 94, 95, confirmée par le
//     gestionnaire le 22/09/2026, cause du cas réel Wissous/91320). On vérifie qu'il
//     s'applique pour un département de la liste (91) et pas pour un département hors
//     liste (01, déjà utilisé dans les autres tests).
// ---------------------------------------------------------------------
$rParis = $calc->calculate('91', '91320', 23.0, new DateTimeImmutable('2026-11-15'));
$parisSupplement = null;
foreach ($rParis['supplements'] as $s) {
    if ($s['code'] === OklaSchenkerRateCalculator::SURCHARGE_PARIS_REGION) {
        $parisSupplement = $s;
    }
}
$t->assertTrue('13c. Supplément Région Parisienne appliqué pour le département 91', $parisSupplement !== null);
$t->assertSame(round($parisRegionAmount, 2), $parisSupplement['amount'] ?? null, '13d. Montant Région Parisienne = forfait fixe (6,67 €, Table 4 du 05/10/2026)');

$rNoParis = $calc->calculate('01', '', 5.0, new DateTimeImmutable('2026-11-15'));
$hasParisOutsideList = false;
foreach ($rNoParis['supplements'] as $s) {
    if ($s['code'] === OklaSchenkerRateCalculator::SURCHARGE_PARIS_REGION) {
        $hasParisOutsideList = true;
    }
}
$t->assertTrue('13e. Supplément Région Parisienne absent pour un département hors liste (01)', $hasParisOutsideList === false);

// ---------------------------------------------------------------------
// 13f. Cas réel Wissous (91320 -> dept 91, 23 kg) — la base du gazole doit inclure la
//     Région Parisienne en plus de la sûreté/qualité, confirmé le 23/09/2026 après
//     réconciliation avec la facture réelle du gestionnaire.
// ---------------------------------------------------------------------
$fixture91_20 = $findRate($json['less_100kg_rates'], '91', 20.0);
$fuelSupplement91 = null;
foreach ($rParis['supplements'] as $s) {
    if ($s['code'] === OklaSchenkerRateCalculator::SURCHARGE_FUEL_ADJUSTMENT) {
        $fuelSupplement91 = $s;
    }
}
$t->assertTrue('13f. Supplément gazole appliqué pour Wissous (dept 91)', $fuelSupplement91 !== null);
$t->assertSame(
    round(((float) $fixture91_20['price_ht'] + $safetyAmount + $parisRegionAmount) * $fuelPct / 100.0, 2),
    $fuelSupplement91['amount'] ?? null,
    '13g. Montant gazole = 19,8% x (tarif de base + sûreté/qualité + Région Parisienne), cas réel Wissous'
);
$t->assertSame(
    round((float) $fixture91_20['price_ht'] + $safetyAmount + $energyAmount + $parisRegionAmount + $fuelSupplement91['amount'], 2),
    $rParis['total_price_ht'],
    '13h. Total HT = tarif de base + sûreté + énergie + Région Parisienne + gazole (formule corrigée)'
);

// ---------------------------------------------------------------------
// 14. Panier multicolis — l'agrégation de poids multi-colis est de la responsabilité
//     de la couche PrestaShop (somme des poids produits x quantités). Au niveau du
//     moteur, on vérifie seulement qu'un poids agrégé (ex: 3 colis de 10kg = 30kg)
//     est traité de façon strictement identique à un poids simple de 30kg.
// ---------------------------------------------------------------------
$rAggregated = $calc->calculate('01', '', 30.0);
$rSingle = $calc->calculate('01', '', 30.0);
$t->assertSame($rSingle['total_price_ht'], $rAggregated['total_price_ht'], '14. Poids agrégé multicolis traité de façon déterministe (agrégation réelle testée au niveau PrestaShop, non ici)');

// ---------------------------------------------------------------------
// 15. Montant HT — le moteur ne calcule JAMAIS la TVA (déléguée au moteur de taxes
//     PrestaShop, cf. docs/ANALYSE_TECHNIQUE.md §4). On vérifie que la trace ne contient
//     aucune clé de TVA/TTC pour ne pas laisser croire à un calcul de taxe interne.
// ---------------------------------------------------------------------
$r = $calc->calculate('01', '', 5.0);
$t->assertTrue('15. Aucune clé TVA/TTC dans la trace moteur (délégué à PrestaShop)', !array_key_exists('vat', $r) && !array_key_exists('total_price_ttc', $r));
$t->assertTrue('15b. total_price_ht est bien un float positif', is_float($r['total_price_ht']) && $r['total_price_ht'] > 0);

// ---------------------------------------------------------------------
// 16. Zone urbaine déclenchée par code postal exact, cumulative avec la liste de
//     départements (confirmé par le gestionnaire le 05/10/2026 : "il y a les départements
//     qui restent et quand un code postal exact se déclenche alors c'est le prix référent
//     à ce code qui fonctionne"). Dans la fixture réelle, tous les codes postaux "centre
//     urbain" appartiennent déjà à un département listé dans urban_departments — on ne
//     peut donc pas isoler le déclenchement "par le seul code postal" avec les vraies
//     données sans retirer artificiellement le département de la liste. On le fait ici
//     explicitement, sur une copie en mémoire du dépôt (pas sur la fixture globale),
//     pour tester le mécanisme du moteur (OR logique), pas une valeur tarifaire inventée.
// ---------------------------------------------------------------------
$centreUrbainPostcodeSample = $json['centre_urbain_postcodes'][0];
$sampleDept = $centreUrbainPostcodeSample['department'];
$samplePostcode = $centreUrbainPostcodeSample['postcode'];
$t->assertTrue('16a0. Département du code postal centre urbain déjà dans urban_departments (fixture réelle)', in_array($sampleDept, $json['urban_departments'], true));

$jsonWithoutUrbanDept = $json;
$jsonWithoutUrbanDept['urban_departments'] = array_values(array_diff($json['urban_departments'], [$sampleDept]));
$repoWithoutUrbanDept = OklaSchenkerArrayTariffRepository::fromDecodedJson($jsonWithoutUrbanDept);
$calcWithoutUrbanDept = new OklaSchenkerRateCalculator($repoWithoutUrbanDept);

$rDeptOnlyRemoved = $calcWithoutUrbanDept->calculate($sampleDept, '', 5.0, new DateTimeImmutable('2026-11-15'));
$hasUrbanDeptOnlyRemoved = false;
foreach ($rDeptOnlyRemoved['supplements'] as $s) {
    if ($s['code'] === OklaSchenkerRateCalculator::SURCHARGE_URBAN_ZONE) {
        $hasUrbanDeptOnlyRemoved = true;
    }
}
$t->assertTrue('16a. Département retiré de la liste urbaine + aucun code postal précis -> pas de supplément zone urbaine', $hasUrbanDeptOnlyRemoved === false);

$rPostcodeStillTriggers = $calcWithoutUrbanDept->calculate($sampleDept, $samplePostcode, 5.0, new DateTimeImmutable('2026-11-15'));
$hasUrbanViaPostcode = false;
foreach ($rPostcodeStillTriggers['supplements'] as $s) {
    if ($s['code'] === OklaSchenkerRateCalculator::SURCHARGE_URBAN_ZONE) {
        $hasUrbanViaPostcode = true;
    }
}
$t->assertTrue('16b. Département retiré de la liste urbaine MAIS code postal "centre urbain" précis -> supplément zone urbaine déclenché quand même (OR logique)', $hasUrbanViaPostcode === true);

// ---------------------------------------------------------------------
// 17. Département 85 (VENDEE), > 100 kg — grille désambiguïsée le 05/10/2026 : le
//     fichier source +100KG contenait deux lignes intitulées "85 VENDEE Iles" avec des
//     montants différents (55,40 / 50,97 / 47,08 / 44,32 et 70,06 / 64,46 / 59,56 / 56,05).
//     Confirmé par recoupement avec la feuille -100KG (où les deux lignes sont
//     correctement libellées "85 VENDEE" / "85 VENDEE Iles" avec les mêmes montants
//     respectifs) et avec le département voisin 86 VIENNE (valeurs standard identiques à
//     celles de la ligne 85 mal étiquetée) que la ligne aux montants les plus bas est le
//     tarif standard, et celle aux montants les plus hauts le tarif "Iles" — jamais recalculé
//     ni deviné, uniquement déduit de données sources existantes et cohérentes entre elles.
// ---------------------------------------------------------------------
$fixtureStd85Over = $findRate($json['over_100kg_rates'], '85', 101.0, 'standard');
$fixtureIles85Over = $findRate($json['over_100kg_rates'], '85', 101.0, 'iles');
$ilesPostcode85 = null;
foreach ($json['iles_postcodes'] as $row) {
    if ($row['department'] === '85') {
        $ilesPostcode85 = $row['postcode'];
        break;
    }
}
$t->assertTrue('17a0. Au moins un code postal îles trouvé pour le département 85', $ilesPostcode85 !== null);
$rStd85Over = $calc->calculate('85', '', 150.0);
$rIles85Over = $calc->calculate('85', $ilesPostcode85, 150.0);
$t->assertTrue('17a. Département 85 (standard), 150kg -> tarif trouvé (plus d\'exclusion depuis désambiguïsation)', $rStd85Over['ok'] === true);
$t->assertTrue('17b. Département 85 (code postal îles), 150kg -> tarif trouvé', $rIles85Over['ok'] === true);
$t->assertSame(
    round((150.0 / 100.0) * (float) $fixtureStd85Over['price_per_100kg_ht'], 2),
    $rStd85Over['base_price_ht'],
    '17c. Prix HT standard dept 85 >100kg = fixture (valeurs les plus basses, désambiguïsées)'
);
$t->assertSame(
    round((150.0 / 100.0) * (float) $fixtureIles85Over['price_per_100kg_ht'], 2),
    $rIles85Over['base_price_ht'],
    '17d. Prix HT îles dept 85 >100kg = fixture (valeurs les plus hautes, désambiguïsées), distinct du standard'
);
$t->assertTrue('17e. Tarif îles dept 85 strictement supérieur au tarif standard (cohérence avec tous les autres départements îles)', $rIles85Over['base_price_ht'] > $rStd85Over['base_price_ht']);

echo "\nRésultats des tests du moteur tarifaire (Phase 1, exécutés réellement en PHP CLI le " . date('Y-m-d H:i:s') . "):\n";
exit($t->summary());
