<?php
/**
 * Contrat d'accès aux données tarifaires Schenker, indépendant de PrestaShop.
 * Permet d'exécuter et de tester OklaSchenkerRateCalculator sans instance PrestaShop.
 */
interface OklaSchenkerTariffRepositoryInterface
{
    /**
     * Palier applicable pour un poids <= 100 kg dans un département et une zone donnés.
     * $zoneType vaut 'standard', 'altitude' ou 'iles' (voir OklaSchenkerRateCalculator::
     * resolveZoneType()) — AUCUN repli automatique sur 'standard' si la ligne demandée
     * n'existe pas pour ce département : certaines communes (ex. îles corses) n'ont
     * volontairement aucune ligne tarifaire, pour forcer un devis manuel plutôt que
     * d'appliquer un tarif qui ne leur correspond pas (confirmé par le gestionnaire le
     * 05/10/2026 : "nous ne livrons pas en corse" pour ce cas précis).
     *
     * @return array{min_kg:float,max_kg:float,price_ht:float}|null
     */
    public function findLessThan100Bracket(string $department, string $zoneType, float $weightKg): ?array;

    /**
     * Palier applicable pour un poids > 100 kg dans un département et une zone donnés.
     * Même absence de repli automatique que findLessThan100Bracket() ci-dessus.
     *
     * @return array{min_kg:float,max_kg:float,price_per_100kg_ht:float}|null
     */
    public function findOver100Bracket(string $department, string $zoneType, float $weightKg): ?array;

    public function isUrbanDepartment(string $department): bool;

    /**
     * Liste de codes postaux exacts (pas de départements) couverts par le supplément
     * zone urbaine, fournie par Schenker le 05/10/2026 — cumulative avec
     * isUrbanDepartment() (OR logique, jamais un double supplément).
     */
    public function isCentreUrbainPostcode(string $postcode): bool;

    /**
     * Liste distincte de la zone urbaine (URBAN_ZONE) : départements couverts par le
     * supplément "Région Parisienne", confirmés par le gestionnaire le 22/09/2026
     * (75, 76, 77, 78, 91, 92, 93, 94, 95).
     */
    public function isParisRegionDepartment(string $department): bool;

    /**
     * Code postal exact classé "zone d'altitude" par Schenker (05/10/2026) — change la
     * ligne de tarif utilisée (voir findLessThan100Bracket()/findOver100Bracket()), ce
     * n'est pas un supplément à part.
     */
    public function isAltitudePostcode(string $postcode): bool;

    /**
     * Code postal exact classé "île" par Schenker (05/10/2026) — même mécanique que
     * isAltitudePostcode().
     */
    public function isIlesPostcode(string $postcode): bool;

    /**
     * @return array{amount:float,extra_1:mixed,extra_2:mixed}|null
     */
    public function getSurchargeDefinition(string $code): ?array;

    public function isSurchargeEnabled(string $code): bool;
}
