<?php
/**
 * Module oklaschenker — intégration tarifaire Schenker pour OK-LA (Phase 1 : calcul local uniquement).
 *
 * Aucun appel SOAP, aucune réservation, aucune étiquette réelle en Phase 1
 * (cf. SPEC_MODULE_PRESTASHOP_SCHENKER.md fourni par le donneur d'ordre).
 *
 * IMPORTANT — choix d'architecture : la configuration se fait via getContent()
 * (formulaire affiché directement dans la liste des modules, bouton "Configurer"),
 * PAS via un contrôleur admin dédié (Tab séparé). Ce choix fait suite à une
 * série de tests réels sur le site OK-LA : trois tentatives successives de
 * contrôleur dédié (AdminOklaSchenkerController, un module de diagnostic minimal
 * sans dépendances, puis une copie sous un nom de fichier jamais vu du serveur)
 * ont toutes échoué avec "Le contrôleur ... est manquant ou non valable.",
 * alors qu'un module tiers utilisant getContent() (Smartsupp) fonctionne
 * normalement sur ce même site. Voir docs/RAPPORT_POINTS_BLOQUANTS.md.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/classes/OklaSchenkerTariffRepositoryInterface.php';
require_once __DIR__ . '/classes/OklaSchenkerRateCalculator.php';
require_once __DIR__ . '/classes/OklaSchenkerArrayTariffRepository.php';
require_once __DIR__ . '/classes/OklaSchenkerAddressResolver.php';
require_once __DIR__ . '/classes/OklaSchenkerConfig.php';
require_once __DIR__ . '/classes/OklaSchenkerLogger.php';
require_once __DIR__ . '/classes/OklaSchenkerLegacyCarrierDetector.php';
require_once __DIR__ . '/classes/Repository/OklaSchenkerDbTariffRepository.php';

class Oklaschenker extends CarrierModule
{
    /** @var string Nom exact du transporteur créé par ce module (jamais réutilisé pour un transporteur existant). */
    public const CARRIER_NAME = 'Schenker - OK-LA';

    public function __construct()
    {
        $this->name = 'oklaschenker';
        $this->tab = 'shipping_logistics';
        $this->version = '1.1.1';
        $this->author = 'OK-LA';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = ['min' => '1.7.0.0', 'max' => '1.7.99.99'];

        parent::__construct();

        $this->displayName = $this->l('Schenker - OK-LA (calcul tarifaire)');
        $this->description = $this->l('Calcule automatiquement le tarif de livraison Schenker à partir de la grille tarifaire contractuelle OK-LA. Phase 1 : calcul local uniquement, sans réservation ni étiquette.');
        $this->confirmUninstall = $this->l('La désinstallation désactive uniquement le transporteur Schenker - OK-LA. Aucune commande, aucun ancien transporteur et aucune donnée tarifaire/journal ne sera supprimé. La suppression définitive des tables se fait séparément, depuis la page de configuration du module, après confirmation explicite.');
    }

    public function install(): bool
    {
        if (!parent::install()) {
            return false;
        }

        if (!$this->createModuleTables()) {
            $this->_errors[] = $this->l('Échec de la création des tables du module.');

            return false;
        }

        if (!$this->registerHook('displayCarrierExtraContent')
            || !$this->registerHook('displayAdminOrder')
        ) {
            return false;
        }

        $idCarrier = (int) OklaSchenkerConfig::get(OklaSchenkerConfig::CARRIER_ID);
        $existingCarrier = $idCarrier > 0 ? new Carrier($idCarrier) : null;
        if ($idCarrier <= 0 || !Validate::isLoadedObject($existingCarrier)) {
            $idCarrier = $this->createOwnCarrier();
            if ($idCarrier === null) {
                $this->_errors[] = $this->l('Échec de la création du transporteur Schenker - OK-LA.');

                return false;
            }
            OklaSchenkerConfig::set(OklaSchenkerConfig::CARRIER_ID, $idCarrier);
        } elseif ($existingCarrier->deleted) {
            // Le cœur PrestaShop (Module::uninstall()) marque automatiquement
            // deleted=1 sur tout transporteur dont external_module_name correspond
            // au module désinstallé — y compris quand notre propre uninstall() ne
            // supprime rien intentionnellement. Confirmé en production le
            // 14/08/2026 : transporteur toujours invisible malgré active=1 et
            // need_range=1 corrects, à cause de deleted=1 resté après une
            // désinstallation/réinstallation complète. On restaure le même
            // transporteur plutôt que d'en créer un nouveau.
            $existingCarrier->deleted = false;
            $existingCarrier->need_range = true;
            $existingCarrier->save();
        }

        $this->seedSurchargeCatalog();
        $this->snapshotLegacyCarrierReport();

        OklaSchenkerLogger::log(OklaSchenkerLogger::LEVEL_INFO, 'install', 'Module installé', ['id_carrier' => $idCarrier]);

        return true;
    }

    public function uninstall(): bool
    {
        $idCarrier = (int) OklaSchenkerConfig::get(OklaSchenkerConfig::CARRIER_ID);
        if ($idCarrier > 0) {
            $carrier = new Carrier($idCarrier);
            if (Validate::isLoadedObject($carrier)) {
                // Désactivation uniquement : jamais de suppression physique du transporteur.
                $carrier->active = false;
                $carrier->save();
            }
        }

        OklaSchenkerLogger::log(OklaSchenkerLogger::LEVEL_INFO, 'uninstall', 'Module désinstallé — transporteur désactivé, données et tables conservées', ['id_carrier' => $idCarrier]);

        // NB: on n'appelle volontairement PAS sql/uninstall.php ici — voir ce fichier
        // et docs/ANALYSE_TECHNIQUE.md pour la justification (conservation de l'historique).
        return parent::uninstall();
    }

    /**
     * Supprime définitivement les tables et données du module.
     * Appelée UNIQUEMENT depuis getContent() après une confirmation explicite
     * et distincte de la désinstallation standard du module.
     */
    public function purgeAllData(): bool
    {
        $queries = require __DIR__ . '/sql/uninstall.php';
        $success = true;
        foreach ($queries as $query) {
            $success = Db::getInstance()->execute($query) && $success;
        }
        OklaSchenkerConfig::deleteAll();

        return $success;
    }

    private function createModuleTables(): bool
    {
        $queries = require __DIR__ . '/sql/install.php';
        $success = true;
        foreach ($queries as $query) {
            $success = Db::getInstance()->execute($query) && $success;
        }

        $this->ensureZoneTypeColumn();

        return $success;
    }

    /**
     * `CREATE TABLE IF NOT EXISTS` n'ajoute pas de colonne à une table déjà existante —
     * les sites installés avant le 05/10/2026 (ajout des zones altitude/îles) ont
     * `oklaschenker_rate_less100`/`_over100` sans la colonne `zone_type`. On l'ajoute ici
     * si besoin, pour que la réouverture de Configurer rattrape ce cas sans
     * réinstallation complète (même principe que les autres réamorçages de ce fichier).
     */
    private function ensureZoneTypeColumn(): void
    {
        foreach (['oklaschenker_rate_less100', 'oklaschenker_rate_over100'] as $table) {
            $exists = Db::getInstance()->getValue(
                'SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                 AND TABLE_NAME = \'' . _DB_PREFIX_ . $table . '\'
                 AND COLUMN_NAME = \'zone_type\''
            );
            if (!$exists) {
                Db::getInstance()->execute(
                    'ALTER TABLE `' . _DB_PREFIX_ . $table . '`
                     ADD COLUMN `zone_type` VARCHAR(16) NOT NULL DEFAULT \'standard\' AFTER `department`'
                );
            }
        }
    }

    /**
     * Crée le transporteur "Schenker - OK-LA". Ne touche à AUCUN transporteur existant,
     * y compris les anciens "AD SCHENKER" (cf. OklaSchenkerLegacyCarrierDetector).
     */
    private function createOwnCarrier(): ?int
    {
        $carrier = new Carrier();
        $carrier->name = self::CARRIER_NAME;
        $carrier->is_module = true;
        $carrier->active = false; // activation manuelle explicite requise en back-office
        $carrier->deleted = false;
        $carrier->shipping_handling = false;
        $carrier->range_behavior = 0;
        $carrier->shipping_external = true;
        $carrier->external_module_name = $this->name;
        // OBLIGATOIRE à true : Carrier::getCarriers() (appelée par getCarriersForOrder(),
        // qui construit la liste des transporteurs éligibles au tunnel de commande) filtre
        // les transporteurs "module" avec la condition SQL
        // « AND (c.is_module = 0 OR c.need_range = 1) ». Avec is_module=1 et need_range=0,
        // cette condition est toujours fausse : le transporteur est exclu de la liste AVANT
        // même que PrestaShop n'appelle getOrderShippingCostExternal(). Confirmé en
        // production le 14/08/2026 (aucune ligne de calcul journalisée malgré transporteur
        // actif, boutique/groupes/zones/produit tous corrects) et vérifié directement contre
        // classes/Carrier.php du dépôt officiel PrestaShop 1.7.8.11.
        $carrier->need_range = true;
        $carrier->shipping_method = Carrier::SHIPPING_METHOD_PRICE;
        $carrier->url = '';
        $carrier->id_tax_rules_group = 0; // à configurer explicitement en back-office
        // Champ obligatoire côté PrestaShop (Carrier::$definition) : ne peut pas être vide,
        // sous peine d'échec de la validation à l'enregistrement ("La propriété Carrier->delay
        // est vide."). Valeur neutre, remplacée par le gestionnaire via l'écran de configuration
        // du module (champ "Délai annoncé au client") avant activation du transporteur.
        foreach (Language::getLanguages(false) as $lang) {
            $carrier->delay[$lang['id_lang']] = $this->l('Délai à configurer');
        }

        if (!$carrier->add()) {
            return null;
        }

        // Zones et groupes : association large par défaut (comme tout nouveau transporteur
        // module), à restreindre ensuite par le gestionnaire depuis le back-office standard
        // Transporteurs de PrestaShop — le module ne restreint aucun périmètre inventé.
        $groups = Group::getGroups((int) Context::getContext()->language->id);
        $groupIds = array_map(function ($g) {
            return (int) $g['id_group'];
        }, $groups);
        if (!empty($groupIds)) {
            $carrier->setGroups($groupIds);
        }

        $zones = Zone::getZones(true);
        foreach ($zones as $zone) {
            $carrier->addZone((int) $zone['id_zone']);
        }

        // Une seule tranche de prix "fictive" 0-1000000 requise par PrestaShop même en
        // shipping_external = true (le prix réel est renvoyé par getOrderShippingCost*).
        $rangePrice = new RangePrice();
        $rangePrice->id_carrier = (int) $carrier->id;
        $rangePrice->delimiter1 = 0;
        $rangePrice->delimiter2 = 10000;
        $rangePrice->add();

        $rangeWeight = new RangeWeight();
        $rangeWeight->id_carrier = (int) $carrier->id;
        $rangeWeight->delimiter1 = 0;
        $rangeWeight->delimiter2 = 10000;
        $rangeWeight->add();

        return (int) $carrier->id;
    }

    private function seedSurchargeCatalog(): void
    {
        $dataFile = __DIR__ . '/data/schenker_tarifs_extraits.json';
        if (!is_file($dataFile)) {
            return;
        }
        $json = json_decode(file_get_contents($dataFile), true);
        if (!is_array($json)) {
            return;
        }

        $labelMap = [
            OklaSchenkerRateCalculator::SURCHARGE_URBAN_ZONE => 'Livraison pour les expéditions à destination des zones urbaines',
            OklaSchenkerRateCalculator::SURCHARGE_SEASONAL => 'Ajustement saisonnier',
            OklaSchenkerRateCalculator::SURCHARGE_SAFETY_QUALITY => 'Contribution sûreté et qualité',
            OklaSchenkerRateCalculator::SURCHARGE_ENERGY_CONTRIBUTION => 'Contribution Transition Energétique',
            OklaSchenkerRateCalculator::SURCHARGE_FUEL_ADJUSTMENT => 'gazole',
            OklaSchenkerRateCalculator::SURCHARGE_PARIS_REGION => 'Région Parisienne',
        ];

        foreach ($json['surcharges_raw'] ?? [] as $row) {
            $label = (string) $row['label'];
            $code = null;
            foreach ($labelMap as $mapCode => $needle) {
                if (stripos($label, $needle) !== false) {
                    $code = $mapCode;
                    break;
                }
            }
            // Suppléments non auto-applicables : code technique dérivé du libellé, pour
            // conservation en base uniquement (jamais appliqués sans configuration manuelle).
            if ($code === null) {
                $code = 'MANUAL_' . strtoupper(substr(preg_replace('/[^a-zA-Z0-9]+/', '_', $label), 0, 40));
            }

            // REPLACE (pas INSERT IGNORE) : un réimport doit répercuter une mise à jour
            // des montants (ex. Table 4 du 05/10/2026 : sûreté 1,30->1,36 €, Région
            // Parisienne et zone urbaine 6,36->6,67 €, etc.) sur les sites déjà installés.
            // Sans danger pour la préférence d'activation du gestionnaire, qui est stockée
            // séparément dans OklaSchenkerConfig (processSaveConfig()/surcharge_<code>),
            // jamais dans cette table.
            Db::getInstance()->insert('oklaschenker_surcharge', [
                'code' => pSQL($code),
                'label' => pSQL($label),
                'application' => pSQL((string) ($row['application'] ?? '')),
                'amount' => (float) ($row['amount'] ?? 0),
                'extra_1' => $row['extra_1'] !== null ? pSQL((string) $row['extra_1']) : null,
                'extra_2' => $row['extra_2'] !== null ? (float) $row['extra_2'] : null,
                'is_auto_applicable' => in_array($code, OklaSchenkerRateCalculator::AUTO_SURCHARGE_CODES, true) ? 1 : 0,
            ], false, true, Db::REPLACE);
        }
    }

    private function snapshotLegacyCarrierReport(): void
    {
        $detector = new OklaSchenkerLegacyCarrierDetector();
        $legacyCarriers = $detector->findLegacySchenkerCarriers();

        foreach ($legacyCarriers as $legacy) {
            Db::getInstance()->insert('oklaschenker_legacy_carrier_report', [
                'id_carrier' => $legacy['id_carrier'],
                'name' => pSQL($legacy['name']),
                'active' => $legacy['active'] ? 1 : 0,
                'deleted' => $legacy['deleted'] ? 1 : 0,
                'date_detected' => date('Y-m-d H:i:s'),
            ]);
        }

        OklaSchenkerLogger::log(
            OklaSchenkerLogger::LEVEL_INFO,
            'install',
            sprintf('%d ancien(s) transporteur(s) évoquant Schenker détecté(s) (lecture seule)', count($legacyCarriers)),
            ['legacy_carriers' => $legacyCarriers]
        );
    }

    /**
     * Hook standard PrestaShop pour un transporteur module (shipping_external = true).
     * $params est le Cart en cours de tunnel de commande.
     *
     * @param array|Cart $params
     */
    public function getOrderShippingCostExternal($params)
    {
        return $this->getOrderShippingCost($params, 0);
    }

    /**
     * @param array|Cart $params
     * @param float $shipping_cost
     *
     * @return float|bool false si Schenker ne doit pas être proposé (cf. conditions de blocage).
     */
    public function getOrderShippingCost($params, $shipping_cost)
    {
        try {
            $idCart = null;
            if ($params instanceof Cart) {
                $idCart = (int) $params->id;
            } elseif (Validate::isLoadedObject(Context::getContext()->cart)) {
                $idCart = (int) Context::getContext()->cart->id;
            }

            $idCarrier = (int) OklaSchenkerConfig::get(OklaSchenkerConfig::CARRIER_ID);
            $carrier = new Carrier($idCarrier);
            if (!Validate::isLoadedObject($carrier)) {
                $this->logCalculationRaw($idCart, null, null, false, 'CARRIER_NOT_LOADED', ['id_carrier' => $idCarrier]);

                return false;
            }
            if (!$carrier->active) {
                $this->logCalculationRaw($idCart, null, null, false, 'CARRIER_INACTIVE', ['id_carrier' => $idCarrier]);

                return false;
            }

            $cart = $params instanceof Cart ? $params : Context::getContext()->cart;
            if (!Validate::isLoadedObject($cart)) {
                $this->logCalculationRaw($idCart, null, null, false, 'CART_NOT_LOADED', []);

                return false;
            }
            if (!$cart->id_address_delivery) {
                $this->logCalculationRaw($idCart, null, null, false, 'NO_DELIVERY_ADDRESS', []);

                return false;
            }

            $address = new Address((int) $cart->id_address_delivery);
            if (!Validate::isLoadedObject($address)) {
                $this->logCalculationRaw($idCart, null, null, false, 'ADDRESS_NOT_LOADED', ['id_address_delivery' => (int) $cart->id_address_delivery]);

                return false;
            }

            $countryIso = '';
            if ($address->id_country) {
                $country = new Country((int) $address->id_country);
                if (Validate::isLoadedObject($country)) {
                    $countryIso = $country->iso_code;
                }
            }

            $resolver = new OklaSchenkerAddressResolver();
            $resolved = $resolver->resolveDepartment([
                'postcode' => $address->postcode,
                'country_iso' => $countryIso,
            ]);

            if (!$resolved['ok']) {
                $this->logCalculation($cart, null, null, false, $resolved['reason']);

                return false;
            }

            $weightKg = (float) $cart->getTotalWeight();
            if ($weightKg <= 0) {
                $this->logCalculation($cart, $resolved['department'], $weightKg, false, OklaSchenkerRateCalculator::REASON_INVALID_WEIGHT);

                return false;
            }

            $calculator = new OklaSchenkerRateCalculator(new OklaSchenkerDbTariffRepository());
            $trace = $calculator->calculate($resolved['department'], (string) $address->postcode, $weightKg, new DateTimeImmutable());

            $this->logCalculation($cart, $resolved['department'], $weightKg, $trace['ok'], $trace['reason'] ?? null, $trace);

            if (!$trace['ok']) {
                return false;
            }

            return (float) $trace['total_price_ht'];
        } catch (\Throwable $e) {
            // Ne jamais laisser une exception ici casser l'affichage du tunnel de commande —
            // mais on la journalise systématiquement pour ne plus jamais avoir un échec
            // totalement silencieux (c'est précisément ce qui manquait pour diagnostiquer
            // le cas réel du 14/08/2026 : transporteur invisible, aucune ligne de journal).
            PrestaShopLogger::addLog('OklaSchenker: exception dans getOrderShippingCost — ' . $e->getMessage(), 3);

            return false;
        }
    }

    /**
     * Variante de logCalculation() utilisable même quand le Cart n'a pas pu être chargé
     * (id_cart peut alors être null) — nécessaire pour journaliser les échecs les plus
     * précoces (transporteur non chargé, panier absent) qui, avant ce correctif,
     * échouaient totalement en silence.
     */
    private function logCalculationRaw(?int $idCart, ?string $department, ?float $weightKg, bool $ok, ?string $reason, array $trace = []): void
    {
        try {
            Db::getInstance()->insert('oklaschenker_calc_log', [
                'id_cart' => $idCart,
                'id_order' => null,
                'department' => $department !== null ? pSQL($department) : null,
                'weight_kg' => $weightKg,
                'ok' => $ok ? 1 : 0,
                'reason' => $reason !== null ? pSQL($reason) : null,
                'base_price_ht' => null,
                'total_price_ht' => null,
                'trace_json' => pSQL(json_encode($trace, JSON_UNESCAPED_UNICODE)),
                'date_add' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            PrestaShopLogger::addLog('OklaSchenker: échec écriture calc_log (raw) — ' . $e->getMessage(), 3);
        }
    }

    private function logCalculation(Cart $cart, ?string $department, ?float $weightKg, bool $ok, ?string $reason, array $trace = []): void
    {
        try {
            Db::getInstance()->insert('oklaschenker_calc_log', [
                'id_cart' => (int) $cart->id,
                'id_order' => null,
                'department' => $department !== null ? pSQL($department) : null,
                'weight_kg' => $weightKg,
                'ok' => $ok ? 1 : 0,
                'reason' => $reason !== null ? pSQL($reason) : null,
                'base_price_ht' => $trace['base_price_ht'] ?? null,
                'total_price_ht' => $trace['total_price_ht'] ?? null,
                'trace_json' => pSQL(json_encode($trace, JSON_UNESCAPED_UNICODE)),
                'date_add' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            PrestaShopLogger::addLog('OklaSchenker: échec écriture calc_log — ' . $e->getMessage(), 3);
        }
    }

    /**
     * Affiche le délai annoncé dans la liste des transporteurs du tunnel de commande,
     * uniquement pour le transporteur créé par ce module.
     */
    public function hookDisplayCarrierExtraContent($params)
    {
        $idCarrier = isset($params['carrier']['id']) ? (int) $params['carrier']['id'] : 0;
        $ownCarrierId = (int) OklaSchenkerConfig::get(OklaSchenkerConfig::CARRIER_ID);
        if ($idCarrier !== $ownCarrierId || $ownCarrierId === 0) {
            return '';
        }

        $delay = (string) OklaSchenkerConfig::get(OklaSchenkerConfig::ANNOUNCED_DELAY);
        if ($delay === '') {
            return '';
        }

        $this->context->smarty->assign(['okla_delay' => $delay]);

        return $this->fetch('module:oklaschenker/views/templates/hook/carrier_extra_content.tpl');
    }

    /**
     * Densité minimale nationale en dessous de laquelle le contrat Schenker distingue
     * un traitement particulier (tableau de contraintes de service DB SCHENKER fourni
     * par le gestionnaire le 14/08/2026 : « Densité minimale (national) : 50 kg/m3 »,
     * identique sur les 5 services system/system premium/system home/pallet/pallet
     * premium). Ce document ne précise PAS le mode de facturation en dessous de ce
     * seuil (poids volumétrique recalculé ? refus ? autre ?) — en l'absence de cette
     * information, le module ne modifie JAMAIS le tarif calculé sur cette base. Il
     * affiche uniquement un avertissement de vérification manuelle en back-office.
     */
    private const MIN_DENSITY_KG_PER_M3 = 50.0;

    /**
     * Bloc d'information Schenker dans la page commande du back-office (lecture seule,
     * Phase 1 : pas d'action de réservation/étiquette, seulement le détail du calcul
     * tarifaire au moment de la commande).
     */
    public function hookDisplayAdminOrder($params)
    {
        $idOrder = (int) ($params['id_order'] ?? 0);
        $order = new Order($idOrder);
        if (!Validate::isLoadedObject($order)) {
            return '';
        }

        $ownCarrierId = (int) OklaSchenkerConfig::get(OklaSchenkerConfig::CARRIER_ID);
        if ($ownCarrierId === 0 || (int) $order->id_carrier !== $ownCarrierId) {
            return '';
        }

        $sql = new DbQuery();
        $sql->select('*')
            ->from('oklaschenker_calc_log')
            ->where('id_cart = ' . (int) $order->id_cart)
            ->orderBy('id_oklaschenker_calc_log DESC');
        $lastCalc = Db::getInstance()->getRow($sql);

        $this->context->smarty->assign([
            'okla_order' => $order,
            'okla_last_calc' => $lastCalc ?: null,
            'okla_density_warning' => $this->computeOrderDensityWarning($order),
        ]);

        return $this->fetch('module:oklaschenker/views/templates/hook/admin_order_block.tpl');
    }

    /**
     * Calcule la densité (poids réel / volume) de la commande à partir des dimensions
     * renseignées en fiche produit (largeur/hauteur/profondeur, supposées en cm — unité
     * par défaut de PrestaShop) et compare au seuil contractuel Schenker. Ne renvoie
     * jamais d'estimation si une dimension est manquante ou nulle sur au moins un
     * produit de la commande : mieux vaut ne pas afficher d'alerte qu'en afficher une
     * fondée sur une donnée absente.
     */
    private function computeOrderDensityWarning(Order $order): ?array
    {
        $products = $order->getProducts();
        if (empty($products)) {
            return null;
        }

        $totalWeightKg = 0.0;
        $totalVolumeM3 = 0.0;

        foreach ($products as $line) {
            $quantity = (float) $line['product_quantity'];
            $product = new Product((int) $line['product_id'], false, (int) $this->context->language->id);
            if (!Validate::isLoadedObject($product)) {
                return null;
            }

            $width = (float) $product->width;
            $height = (float) $product->height;
            $depth = (float) $product->depth;
            $weight = (float) $product->weight;

            if ($width <= 0.0 || $height <= 0.0 || $depth <= 0.0 || $quantity <= 0.0) {
                return null;
            }

            $totalWeightKg += $weight * $quantity;
            $totalVolumeM3 += ($width / 100) * ($height / 100) * ($depth / 100) * $quantity;
        }

        if ($totalVolumeM3 <= 0.0) {
            return null;
        }

        $density = $totalWeightKg / $totalVolumeM3;

        return [
            'total_weight_kg' => $totalWeightKg,
            'total_volume_m3' => $totalVolumeM3,
            'density_kg_m3' => $density,
            'below_threshold' => $density < self::MIN_DENSITY_KG_PER_M3,
            'threshold' => self::MIN_DENSITY_KG_PER_M3,
        ];
    }

    // ------------------------------------------------------------------
    // Configuration — affichée via le bouton "Configurer" standard de la
    // liste des modules (PAS de contrôleur admin dédié, voir en-tête du fichier).
    // ------------------------------------------------------------------

    public function getContent()
    {
        $output = '';

        // Réamorce silencieusement les nouveaux suppléments (ex. FUEL_ADJUSTMENT et
        // PARIS_REGION ajoutés le 22/09/2026) sur les sites déjà installés, sans exiger
        // une réinstallation complète — CREATE TABLE IF NOT EXISTS et INSERT IGNORE ne
        // touchent jamais les tables/lignes déjà en place.
        $this->createModuleTables();
        $this->seedSurchargeCatalog();
        $this->seedParisRegionDepartments();

        if (Tools::isSubmit('submitOklaSchenkerModule')) {
            if (!$this->canWrite()) {
                $output .= $this->displayError($this->l('Vous n\'avez pas la permission d\'effectuer cette action.'));
            } elseif (Tools::isSubmit('oklaSchenkerSaveConfig')) {
                $output .= $this->processSaveConfig();
            } elseif (Tools::isSubmit('oklaSchenkerConfirmImport')) {
                $output .= $this->processConfirmImport();
            } elseif (Tools::isSubmit('oklaSchenkerActivateCarrier')) {
                $output .= $this->processActivateCarrier((bool) Tools::getValue('oklaSchenkerActivateCarrier'));
            } elseif (Tools::isSubmit('oklaSchenkerRefreshLegacyReport')) {
                $output .= $this->processRefreshLegacyReport();
            } elseif (Tools::isSubmit('oklaSchenkerDisableLegacyCarrier') && Tools::isSubmit('oklaSchenkerConfirmDisableLegacy')) {
                $output .= $this->processDisableLegacyCarrier((int) Tools::getValue('oklaSchenkerDisableLegacyCarrier'));
            } elseif (Tools::isSubmit('oklaSchenkerExtendCarrierToRestrictedProducts')) {
                $output .= $this->processExtendCarrierToRestrictedProducts();
            } elseif (Tools::isSubmit('oklaSchenkerAddUrbanDepartment')) {
                $output .= $this->processAddUrbanDepartment();
            } elseif (Tools::isSubmit('oklaSchenkerRemoveUrbanDepartment')) {
                $output .= $this->processRemoveUrbanDepartment((string) Tools::getValue('oklaSchenkerRemoveUrbanDepartment'));
            } elseif (Tools::isSubmit('oklaSchenkerAddParisRegionDepartment')) {
                $output .= $this->processAddParisRegionDepartment();
            } elseif (Tools::isSubmit('oklaSchenkerRemoveParisRegionDepartment')) {
                $output .= $this->processRemoveParisRegionDepartment((string) Tools::getValue('oklaSchenkerRemoveParisRegionDepartment'));
            } elseif (Tools::isSubmit('oklaSchenkerPurgeTestRateLogs')) {
                $output .= $this->processPurgeTestRateLogs((bool) Tools::getValue('oklaSchenkerConfirmPurgeTestRateLogs'));
            } elseif (Tools::isSubmit('oklaSchenkerPurgeData') && Tools::getValue('oklaSchenkerPurgeConfirmText') === 'SUPPRIMER') {
                $output .= $this->processPurgeData();
            }
        }

        $importPreview = Tools::isSubmit('oklaSchenkerPreviewImport') ? $this->buildImportPreview() : null;
        $testResult = Tools::isSubmit('oklaSchenkerTestRate') ? $this->runTestRate() : null;

        $this->context->smarty->assign([
            // Formulaire posté sur la page courante elle-même (URL exacte affichée,
            // token CSRF inclus) — reconstruire manuellement le lien AdminModules
            // omettait le token et aurait fait échouer chaque soumission.
            'okla_config_form_action' => '',
            'okla_config' => $this->collectConfigViewData(),
            'okla_import_preview' => $importPreview,
            'okla_test_result' => $testResult,
            'okla_legacy_carriers' => $this->fetchLegacyCarrierReport(),
            'okla_urban_departments' => $this->fetchUrbanDepartments(),
            'okla_paris_region_departments' => $this->fetchParisRegionDepartments(),
            'okla_recent_logs' => $this->fetchRecentLogs(),
            'okla_test_rate_logs' => $this->fetchTestRateLogStats(),
            'okla_surcharge_codes' => OklaSchenkerRateCalculator::AUTO_SURCHARGE_CODES,
        ]);

        return $output . $this->fetch('module:oklaschenker/views/templates/admin/configure.tpl');
    }

    private function canWrite(): bool
    {
        if ($this->context->employee === null) {
            return false;
        }

        // Profile::hasPermission() n'existe pas dans l'API PrestaShop (erreur constatée
        // en production : "Attempted to call an undefined method named hasPermission").
        // Tab::checkTabRights() est la méthode réellement utilisée par le cœur PrestaShop
        // (AdminController::viewAccess()) pour vérifier les droits de l'employé connecté.
        return (bool) Tab::checkTabRights((int) Tab::getIdFromClassName('AdminModules'));
    }

    private function collectConfigViewData(): array
    {
        $taxRulesGroups = TaxRulesGroup::getTaxRulesGroups(true);

        return [
            'mode' => OklaSchenkerConfig::get(OklaSchenkerConfig::MODE),
            'wsdl_test_url' => OklaSchenkerConfig::get(OklaSchenkerConfig::WSDL_TEST_URL),
            'wsdl_prod_url' => OklaSchenkerConfig::get(OklaSchenkerConfig::WSDL_PROD_URL),
            'access_key_set' => OklaSchenkerConfig::get(OklaSchenkerConfig::ACCESS_KEY) !== '',
            'group_id' => OklaSchenkerConfig::get(OklaSchenkerConfig::GROUP_ID),
            'account_number' => OklaSchenkerConfig::get(OklaSchenkerConfig::ACCOUNT_NUMBER),
            'tax_rules_group_id' => (int) OklaSchenkerConfig::get(OklaSchenkerConfig::TAX_RULES_GROUP_ID),
            'tax_rules_groups' => $taxRulesGroups,
            'announced_delay' => OklaSchenkerConfig::get(OklaSchenkerConfig::ANNOUNCED_DELAY),
            'logging_enabled' => (bool) OklaSchenkerConfig::get(OklaSchenkerConfig::LOGGING_ENABLED),
            'carrier_id' => (int) OklaSchenkerConfig::get(OklaSchenkerConfig::CARRIER_ID),
            'carrier_active' => $this->isOwnCarrierActive(),
            'surcharges_enabled' => array_combine(
                OklaSchenkerRateCalculator::AUTO_SURCHARGE_CODES,
                array_map(
                    function ($code) {
                        return OklaSchenkerConfig::isSurchargeEnabled($code);
                    },
                    OklaSchenkerRateCalculator::AUTO_SURCHARGE_CODES
                )
            ),
            'tariff_row_counts' => $this->fetchTariffRowCounts(),
        ];
    }

    private function isOwnCarrierActive(): bool
    {
        $idCarrier = (int) OklaSchenkerConfig::get(OklaSchenkerConfig::CARRIER_ID);
        if ($idCarrier <= 0) {
            return false;
        }
        $carrier = new Carrier($idCarrier);

        return Validate::isLoadedObject($carrier) && (bool) $carrier->active;
    }

    private function fetchTariffRowCounts(): array
    {
        return [
            'less100' => (int) Db::getInstance()->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'oklaschenker_rate_less100`'),
            'over100' => (int) Db::getInstance()->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'oklaschenker_rate_over100`'),
            'urban' => (int) Db::getInstance()->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'oklaschenker_urban_department`'),
            'centre_urbain_postcodes' => (int) Db::getInstance()->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'oklaschenker_centre_urbain_postcode`'),
            'altitude_postcodes' => (int) Db::getInstance()->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'oklaschenker_altitude_postcode`'),
            'iles_postcodes' => (int) Db::getInstance()->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'oklaschenker_iles_postcode`'),
        ];
    }

    /**
     * @return string[] Codes départements actuellement en zone urbaine (supplément
     *                   URBAN_ZONE), triés.
     */
    private function fetchUrbanDepartments(): array
    {
        $sql = new DbQuery();
        $sql->select('department')
            ->from('oklaschenker_urban_department')
            ->orderBy('department ASC');

        $rows = Db::getInstance()->executeS($sql);

        return is_array($rows) ? array_column($rows, 'department') : [];
    }

    /**
     * Ajoute un ou plusieurs départements à la zone urbaine (supplément URBAN_ZONE),
     * décision métier du gestionnaire — pas une donnée de la grille source. Accepte
     * une saisie séparée par virgules/espaces (ex. "77, 95"). Aucune validation
     * d'existence réelle du département n'est faite au-delà du format (2 chiffres,
     * ou 2A/2B pour la Corse) — le gestionnaire reste seul responsable du contenu.
     */
    private function processAddUrbanDepartment(): string
    {
        $raw = (string) Tools::getValue('urban_department_code', '');
        $candidates = array_filter(array_map('trim', preg_split('/[,\s]+/', $raw)));

        $added = [];
        $invalid = [];
        foreach ($candidates as $code) {
            $codeUpper = strtoupper($code);
            if (!preg_match('/^(\d{2}|2A|2B)$/', $codeUpper)) {
                $invalid[] = $code;
                continue;
            }
            Db::getInstance()->insert('oklaschenker_urban_department', ['department' => pSQL($codeUpper)], false, true, Db::INSERT_IGNORE);
            $added[] = $codeUpper;
        }

        OklaSchenkerLogger::log(OklaSchenkerLogger::LEVEL_INFO, 'urban_zone', 'Départements ajoutés à la zone urbaine', ['added' => $added, 'invalid' => $invalid]);

        if (empty($added) && !empty($invalid)) {
            return $this->displayError(sprintf($this->l('Format invalide, aucun département ajouté : %s'), implode(', ', $invalid)));
        }

        $message = sprintf($this->l('Département(s) ajouté(s) à la zone urbaine : %s.'), implode(', ', $added));
        if (!empty($invalid)) {
            $message .= ' ' . sprintf($this->l('Ignoré(s) (format invalide) : %s.'), implode(', ', $invalid));
        }

        return $this->displayConfirmation($message);
    }

    private function processRemoveUrbanDepartment(string $department): string
    {
        $department = pSQL(strtoupper(trim($department)));
        Db::getInstance()->delete('oklaschenker_urban_department', 'department = \'' . $department . '\'');

        OklaSchenkerLogger::log(OklaSchenkerLogger::LEVEL_INFO, 'urban_zone', 'Département retiré de la zone urbaine', ['department' => $department]);

        return $this->displayConfirmation(sprintf($this->l('Département %s retiré de la zone urbaine.'), $department));
    }

    /**
     * Liste distincte de la zone urbaine — supplément PARIS_REGION, confirmé par le
     * gestionnaire le 22/09/2026 (6,36 € par expédition, départements 75, 76, 77, 78,
     * 91, 92, 93, 94, 95). Mêmes règles que fetchUrbanDepartments().
     */
    private function fetchParisRegionDepartments(): array
    {
        $sql = new DbQuery();
        $sql->select('department')
            ->from('oklaschenker_paris_region_department')
            ->orderBy('department ASC');

        $rows = Db::getInstance()->executeS($sql);

        return is_array($rows) ? array_column($rows, 'department') : [];
    }

    private function processAddParisRegionDepartment(): string
    {
        $raw = (string) Tools::getValue('paris_region_department_code', '');
        $candidates = array_filter(array_map('trim', preg_split('/[,\s]+/', $raw)));

        $added = [];
        $invalid = [];
        foreach ($candidates as $code) {
            $codeUpper = strtoupper($code);
            if (!preg_match('/^(\d{2}|2A|2B)$/', $codeUpper)) {
                $invalid[] = $code;
                continue;
            }
            Db::getInstance()->insert('oklaschenker_paris_region_department', ['department' => pSQL($codeUpper)], false, true, Db::INSERT_IGNORE);
            $added[] = $codeUpper;
        }

        OklaSchenkerLogger::log(OklaSchenkerLogger::LEVEL_INFO, 'paris_region', 'Départements ajoutés à la Région Parisienne', ['added' => $added, 'invalid' => $invalid]);

        if (empty($added) && !empty($invalid)) {
            return $this->displayError(sprintf($this->l('Format invalide, aucun département ajouté : %s'), implode(', ', $invalid)));
        }

        $message = sprintf($this->l('Département(s) ajouté(s) à la Région Parisienne : %s.'), implode(', ', $added));
        if (!empty($invalid)) {
            $message .= ' ' . sprintf($this->l('Ignoré(s) (format invalide) : %s.'), implode(', ', $invalid));
        }

        return $this->displayConfirmation($message);
    }

    private function processRemoveParisRegionDepartment(string $department): string
    {
        $department = pSQL(strtoupper(trim($department)));
        Db::getInstance()->delete('oklaschenker_paris_region_department', 'department = \'' . $department . '\'');

        OklaSchenkerLogger::log(OklaSchenkerLogger::LEVEL_INFO, 'paris_region', 'Département retiré de la Région Parisienne', ['department' => $department]);

        return $this->displayConfirmation(sprintf($this->l('Département %s retiré de la Région Parisienne.'), $department));
    }

    /**
     * Réamorce (INSERT IGNORE, jamais destructeur) la liste des départements Région
     * Parisienne depuis le fichier source, pour les sites déjà installés avant
     * l'ajout de ce supplément (22/09/2026) — voir l'appel dans getContent().
     */
    private function seedParisRegionDepartments(): void
    {
        $dataFile = __DIR__ . '/data/schenker_tarifs_extraits.json';
        if (!is_file($dataFile)) {
            return;
        }
        $json = json_decode(file_get_contents($dataFile), true);
        if (!is_array($json)) {
            return;
        }

        foreach ($json['paris_region_departments'] ?? [] as $dept) {
            Db::getInstance()->insert('oklaschenker_paris_region_department', ['department' => pSQL((string) $dept)], false, true, Db::INSERT_IGNORE);
        }
    }

    private function processSaveConfig(): string
    {
        OklaSchenkerConfig::set(OklaSchenkerConfig::MODE, Tools::getValue('mode') === 'production' ? 'production' : 'test');
        OklaSchenkerConfig::set(OklaSchenkerConfig::WSDL_TEST_URL, Tools::getValue('wsdl_test_url', ''));
        OklaSchenkerConfig::set(OklaSchenkerConfig::WSDL_PROD_URL, Tools::getValue('wsdl_prod_url', ''));

        $accessKey = Tools::getValue('access_key', '');
        if ($accessKey !== '') {
            OklaSchenkerConfig::set(OklaSchenkerConfig::ACCESS_KEY, $accessKey);
        }
        OklaSchenkerConfig::set(OklaSchenkerConfig::GROUP_ID, Tools::getValue('group_id', ''));
        OklaSchenkerConfig::set(OklaSchenkerConfig::ACCOUNT_NUMBER, Tools::getValue('account_number', ''));
        OklaSchenkerConfig::set(OklaSchenkerConfig::TAX_RULES_GROUP_ID, (int) Tools::getValue('tax_rules_group_id', 0));
        OklaSchenkerConfig::set(OklaSchenkerConfig::ANNOUNCED_DELAY, Tools::getValue('announced_delay', ''));
        OklaSchenkerConfig::set(OklaSchenkerConfig::LOGGING_ENABLED, Tools::getValue('logging_enabled') ? '1' : '0');

        $idCarrier = (int) OklaSchenkerConfig::get(OklaSchenkerConfig::CARRIER_ID);
        if ($idCarrier > 0) {
            $carrier = new Carrier($idCarrier);
            if (Validate::isLoadedObject($carrier)) {
                $carrier->id_tax_rules_group = (int) Tools::getValue('tax_rules_group_id', 0);
                foreach (Language::getLanguages(false) as $lang) {
                    $carrier->delay[$lang['id_lang']] = Tools::getValue('announced_delay', '');
                }
                $carrier->save();
            }
        }

        foreach (OklaSchenkerRateCalculator::AUTO_SURCHARGE_CODES as $code) {
            OklaSchenkerConfig::setSurchargeEnabled($code, (bool) Tools::getValue('surcharge_' . $code));
        }

        OklaSchenkerLogger::log(OklaSchenkerLogger::LEVEL_INFO, 'config', 'Configuration mise à jour', [
            'mode' => Tools::getValue('mode'),
            'tax_rules_group_id' => Tools::getValue('tax_rules_group_id'),
            'access_key' => $accessKey, // masqué automatiquement par OklaSchenkerLogger::sanitize()
        ]);

        return $this->displayConfirmation($this->l('Configuration enregistrée.'));
    }

    private function processActivateCarrier(bool $activate): string
    {
        $idCarrier = (int) OklaSchenkerConfig::get(OklaSchenkerConfig::CARRIER_ID);
        if ($idCarrier <= 0) {
            return $this->displayError($this->l('Aucun transporteur Schenker - OK-LA n\'a été créé.'));
        }
        $carrier = new Carrier($idCarrier);
        if (!Validate::isLoadedObject($carrier)) {
            return $this->displayError($this->l('Transporteur introuvable.'));
        }

        if ($activate && (int) OklaSchenkerConfig::get(OklaSchenkerConfig::TAX_RULES_GROUP_ID) === 0) {
            return $this->displayError($this->l('Configurez un groupe de règles de taxe avant d\'activer le transporteur.'));
        }

        $carrier->active = $activate;
        // Auto-correction : force need_range=1 et deleted=0 à chaque activation, pour
        // rattraper automatiquement (a) les transporteurs créés avant le correctif du
        // 14/08/2026 (need_range) et (b) les transporteurs marqués deleted=1 par le
        // cœur PrestaShop lors d'une désinstallation antérieure du module (voir
        // install()) — sans nécessiter d'intervention SQL manuelle, le Gestionnaire
        // SQL de PrestaShop n'autorisant de toute façon que des requêtes SELECT.
        $carrier->need_range = true;
        $carrier->deleted = false;
        $carrier->save();

        OklaSchenkerLogger::log(OklaSchenkerLogger::LEVEL_INFO, 'carrier', $activate ? 'Transporteur activé' : 'Transporteur désactivé', ['id_carrier' => $idCarrier]);

        return $this->displayConfirmation($activate ? $this->l('Transporteur activé.') : $this->l('Transporteur désactivé.'));
    }

    private function buildImportPreview(): array
    {
        $dataFile = _PS_MODULE_DIR_ . 'oklaschenker/data/schenker_tarifs_extraits.json';
        try {
            $repo = OklaSchenkerArrayTariffRepository::fromJsonFile($dataFile);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }

        $counts = $repo->countBrackets();

        return [
            'ok' => true,
            'source_filename' => 'schenker_tarifs_extraits.json',
            'departments_count' => $repo->countDepartments(),
            'less100_count' => $counts['less_100kg'],
            'over100_count' => $counts['over_100kg'],
        ];
    }

    private function processConfirmImport(): string
    {
        $dataFile = _PS_MODULE_DIR_ . 'oklaschenker/data/schenker_tarifs_extraits.json';
        $raw = file_get_contents($dataFile);
        $json = $raw !== false ? json_decode($raw, true) : null;

        if (!is_array($json)) {
            return $this->displayError($this->l('Fichier tarifaire illisible, import annulé.'));
        }

        Db::getInstance()->execute('TRUNCATE TABLE `' . _DB_PREFIX_ . 'oklaschenker_rate_less100`');
        Db::getInstance()->execute('TRUNCATE TABLE `' . _DB_PREFIX_ . 'oklaschenker_rate_over100`');
        // Pas de TRUNCATE ici volontairement : contrairement aux paliers de poids/prix
        // (entièrement remplacés par le fichier source à chaque import), la liste des
        // départements en zone urbaine peut être complétée manuellement par le
        // gestionnaire (voir processAddUrbanDepartment()) — un réimport de la grille ne
        // doit jamais effacer cette décision métier. Les départements du fichier source
        // sont simplement fusionnés (INSERT IGNORE) avec ceux déjà en base.

        $less100Rows = [];
        foreach ($json['less_100kg_rates'] ?? [] as $row) {
            $less100Rows[] = [
                'department' => pSQL((string) $row['department']),
                'zone_type' => pSQL((string) ($row['zone_type'] ?? 'standard')),
                'label' => pSQL((string) ($row['label'] ?? '')),
                'min_kg' => (float) $row['min_kg'],
                'max_kg' => (float) $row['max_kg'],
                'price_ht' => (float) $row['price_ht'],
            ];
        }
        Db::getInstance()->insert('oklaschenker_rate_less100', $less100Rows);

        $over100Rows = [];
        foreach ($json['over_100kg_rates'] ?? [] as $row) {
            $over100Rows[] = [
                'department' => pSQL((string) $row['department']),
                'zone_type' => pSQL((string) ($row['zone_type'] ?? 'standard')),
                'label' => pSQL((string) ($row['label'] ?? '')),
                'min_kg' => (float) $row['min_kg'],
                'max_kg' => (float) $row['max_kg'],
                'price_per_100kg_ht' => (float) $row['price_per_100kg_ht'],
            ];
        }
        Db::getInstance()->insert('oklaschenker_rate_over100', $over100Rows);

        // TRUNCATE+remplacement volontaire ici (contrairement aux départements zone
        // urbaine/Région Parisienne ci-dessous) : ces 3 listes de codes postaux exacts
        // sont intégralement fournies par Schenker (05/10/2026), sans ajout manuel
        // possible côté gestionnaire — un réimport doit donc refléter exactement le
        // fichier source.
        Db::getInstance()->execute('TRUNCATE TABLE `' . _DB_PREFIX_ . 'oklaschenker_centre_urbain_postcode`');
        Db::getInstance()->execute('TRUNCATE TABLE `' . _DB_PREFIX_ . 'oklaschenker_altitude_postcode`');
        Db::getInstance()->execute('TRUNCATE TABLE `' . _DB_PREFIX_ . 'oklaschenker_iles_postcode`');

        $centreUrbainRows = [];
        foreach ($json['centre_urbain_postcodes'] ?? [] as $row) {
            $centreUrbainRows[] = ['postcode' => pSQL((string) $row['postcode'])];
        }
        if (!empty($centreUrbainRows)) {
            Db::getInstance()->insert('oklaschenker_centre_urbain_postcode', $centreUrbainRows, false, true, Db::INSERT_IGNORE);
        }

        $altitudeRows = [];
        foreach ($json['altitude_postcodes'] ?? [] as $row) {
            $altitudeRows[] = ['postcode' => pSQL((string) $row['postcode'])];
        }
        if (!empty($altitudeRows)) {
            Db::getInstance()->insert('oklaschenker_altitude_postcode', $altitudeRows, false, true, Db::INSERT_IGNORE);
        }

        $ilesRows = [];
        foreach ($json['iles_postcodes'] ?? [] as $row) {
            $ilesRows[] = ['postcode' => pSQL((string) $row['postcode'])];
        }
        if (!empty($ilesRows)) {
            Db::getInstance()->insert('oklaschenker_iles_postcode', $ilesRows, false, true, Db::INSERT_IGNORE);
        }

        $urbanRows = [];
        foreach ($json['urban_departments'] ?? [] as $dept) {
            $urbanRows[] = ['department' => pSQL((string) $dept)];
        }
        if (!empty($urbanRows)) {
            Db::getInstance()->insert('oklaschenker_urban_department', $urbanRows, false, true, Db::INSERT_IGNORE);
        }

        // Même logique de fusion (jamais de TRUNCATE) que la zone urbaine ci-dessus —
        // voir seedParisRegionDepartments() pour le réamorçage hors import.
        $parisRegionRows = [];
        foreach ($json['paris_region_departments'] ?? [] as $dept) {
            $parisRegionRows[] = ['department' => pSQL((string) $dept)];
        }
        if (!empty($parisRegionRows)) {
            Db::getInstance()->insert('oklaschenker_paris_region_department', $parisRegionRows, false, true, Db::INSERT_IGNORE);
        }

        Db::getInstance()->insert('oklaschenker_import_log', [
            'source_filename' => pSQL($json['source_file'] ?? 'schenker_tarifs_extraits.json'),
            'departments_count' => count(array_unique(array_column($json['less_100kg_rates'] ?? [], 'department'))),
            'less100_count' => count($less100Rows),
            'over100_count' => count($over100Rows),
            'urban_departments_count' => count($urbanRows),
            'status' => 'success',
            'id_employee' => (int) $this->context->employee->id,
            'date_add' => date('Y-m-d H:i:s'),
        ]);

        OklaSchenkerLogger::log(OklaSchenkerLogger::LEVEL_INFO, 'import', 'Grille tarifaire importée', [
            'less100' => count($less100Rows),
            'over100' => count($over100Rows),
            'urban' => count($urbanRows),
            'centre_urbain_postcodes' => count($centreUrbainRows),
            'altitude_postcodes' => count($altitudeRows),
            'iles_postcodes' => count($ilesRows),
        ]);

        return $this->displayConfirmation($this->l('Grille tarifaire importée avec succès.'));
    }

    private function runTestRate(): array
    {
        $postcode = trim((string) Tools::getValue('test_postcode', ''));
        $weight = (float) Tools::getValue('test_weight', 0);

        $resolver = new OklaSchenkerAddressResolver();
        $resolved = $resolver->resolveDepartment(['postcode' => $postcode, 'country_iso' => 'FR']);

        if (!$resolved['ok']) {
            return ['ok' => false, 'reason' => $resolved['reason'], 'postcode' => $postcode, 'weight' => $weight];
        }

        $calculator = new OklaSchenkerRateCalculator(new OklaSchenkerDbTariffRepository());
        $trace = $calculator->calculate($resolved['department'], $postcode, $weight, new DateTimeImmutable());
        $trace['postcode'] = $postcode;

        // Volontairement AUCUNE écriture dans le journal : le simulateur est une
        // lecture seule, et chaque clic ajoutait une ligne « test tarifaire »
        // (≈ 1 440 lignes lors des simulations du 14/12/2026) qui noyait les
        // vraies actions dans « Journaux techniques récents ». Il n'écrit pas
        // non plus dans oklaschenker_calc_log, réservé aux paniers réels.

        return $trace;
    }

    private function fetchLegacyCarrierReport(): array
    {
        $sql = new DbQuery();
        $sql->select('*')
            ->from('oklaschenker_legacy_carrier_report')
            ->orderBy('date_detected DESC');

        $rows = Db::getInstance()->executeS($sql);

        return is_array($rows) ? $rows : [];
    }

    private function processRefreshLegacyReport(): string
    {
        $detector = new OklaSchenkerLegacyCarrierDetector();
        $legacyCarriers = $detector->findLegacySchenkerCarriers();

        Db::getInstance()->execute('TRUNCATE TABLE `' . _DB_PREFIX_ . 'oklaschenker_legacy_carrier_report`');
        foreach ($legacyCarriers as $legacy) {
            Db::getInstance()->insert('oklaschenker_legacy_carrier_report', [
                'id_carrier' => $legacy['id_carrier'],
                'name' => pSQL($legacy['name']),
                'active' => $legacy['active'] ? 1 : 0,
                'deleted' => $legacy['deleted'] ? 1 : 0,
                'date_detected' => date('Y-m-d H:i:s'),
            ]);
        }

        OklaSchenkerLogger::log(OklaSchenkerLogger::LEVEL_INFO, 'legacy_detection', 'Rapport des anciens transporteurs Schenker rafraîchi', ['count' => count($legacyCarriers)]);

        return $this->displayConfirmation(sprintf($this->l('%d ancien(s) transporteur(s) évoquant Schenker détecté(s).'), count($legacyCarriers)));
    }

    /**
     * Désactive (ne supprime JAMAIS) un ancien transporteur AD SCHENKER, uniquement
     * après confirmation explicite cochée dans le formulaire.
     */
    private function processDisableLegacyCarrier(int $idCarrier): string
    {
        $ownCarrierId = (int) OklaSchenkerConfig::get(OklaSchenkerConfig::CARRIER_ID);
        if ($idCarrier <= 0 || $idCarrier === $ownCarrierId) {
            return $this->displayError($this->l('Transporteur invalide.'));
        }

        $carrier = new Carrier($idCarrier);
        if (!Validate::isLoadedObject($carrier)) {
            return $this->displayError($this->l('Transporteur introuvable.'));
        }

        $carrier->active = false;
        $carrier->save();

        OklaSchenkerLogger::log(OklaSchenkerLogger::LEVEL_WARNING, 'legacy_carrier', 'Ancien transporteur Schenker désactivé manuellement (jamais supprimé)', [
            'id_carrier' => $idCarrier,
            'name' => $carrier->name,
        ]);

        return $this->displayConfirmation($this->l('Ancien transporteur désactivé (non supprimé).'));
    }

    /**
     * Ajoute Schenker - OK-LA à la liste des transporteurs autorisés de chaque produit
     * qui a une restriction de transporteurs existante (table ps_product_carrier),
     * quel que soit le transporteur auquel il était restreint auparavant.
     *
     * N'ajoute JAMAIS de restriction sur un produit qui n'en a aucune (ces produits
     * proposent déjà tous les transporteurs actifs par défaut, comportement natif
     * PrestaShop). N'enlève ni ne modifie aucune ligne existante — additif et
     * réversible, jamais un remplacement.
     *
     * Le Gestionnaire SQL de PrestaShop n'autorisant que des requêtes SELECT,
     * cette action ne peut être faite qu'ici, via l'accès base standard du module.
     */
    private function processExtendCarrierToRestrictedProducts(): string
    {
        $idCarrier = (int) OklaSchenkerConfig::get(OklaSchenkerConfig::CARRIER_ID);
        $carrier = new Carrier($idCarrier);
        if (!Validate::isLoadedObject($carrier)) {
            return $this->displayError($this->l('Transporteur introuvable.'));
        }
        $idReference = (int) $carrier->id_reference;

        $sql = 'INSERT INTO `' . _DB_PREFIX_ . 'product_carrier` (id_product, id_shop, id_carrier_reference)
            SELECT DISTINCT id_product, id_shop, ' . $idReference . '
            FROM `' . _DB_PREFIX_ . 'product_carrier`
            WHERE id_carrier_reference != ' . $idReference . '
            AND (id_product, id_shop) NOT IN (
                SELECT id_product, id_shop FROM `' . _DB_PREFIX_ . 'product_carrier` WHERE id_carrier_reference = ' . $idReference . '
            )';

        $success = Db::getInstance()->execute($sql);
        $affected = $success ? (int) Db::getInstance()->Affected_rows() : 0;

        OklaSchenkerLogger::log(
            $success ? OklaSchenkerLogger::LEVEL_INFO : OklaSchenkerLogger::LEVEL_ERROR,
            'product_carrier',
            'Extension du transporteur Schenker - OK-LA aux produits restreints',
            ['id_reference' => $idReference, 'rows_added' => $affected, 'success' => $success]
        );

        if (!$success) {
            return $this->displayError($this->l('Échec de l\'extension aux produits restreints.'));
        }

        return $this->displayConfirmation(sprintf(
            $this->l('Transporteur ajouté à la liste autorisée de %d produit(s) restreint(s). Les produits sans restriction proposaient déjà Schenker - OK-LA automatiquement.'),
            $affected
        ));
    }

    private function fetchRecentLogs(): array
    {
        $sql = new DbQuery();
        $sql->select('*')
            ->from('oklaschenker_log')
            ->orderBy('date_add DESC');
        $sql->limit(50);

        $rows = Db::getInstance()->executeS($sql);

        return is_array($rows) ? $rows : [];
    }

    /**
     * Nombre et période des anciennes lignes « test tarifaire » encore présentes
     * dans le journal (affiché avant toute purge, pour vérifier ce qui sera retiré).
     */
    private function fetchTestRateLogStats(): array
    {
        $sql = new DbQuery();
        $sql->select('COUNT(*) AS nb, MIN(date_add) AS first_date, MAX(date_add) AS last_date')
            ->from('oklaschenker_log')
            ->where(OklaSchenkerLogger::testRateWhereClause());
        $row = Db::getInstance()->getRow($sql);

        return [
            'count' => (int) ($row['nb'] ?? 0),
            'first_date' => $row['first_date'] ?? null,
            'last_date' => $row['last_date'] ?? null,
        ];
    }

    /**
     * Supprime UNIQUEMENT les lignes écrites par le simulateur « Tester un tarif »
     * (contexte ET message exacts, voir OklaSchenkerLogger::testRateWhereClause()).
     *
     * Ne touche jamais : les autres lignes du journal (configuration, imports,
     * transporteurs…), la table des calculs des paniers et commandes réels
     * (oklaschenker_calc_log), l'historique des imports, ni aucune commande.
     * Une ligne d'audit est ajoutée au journal pour garder la trace de la purge.
     */
    private function processPurgeTestRateLogs(bool $confirmed): string
    {
        if (!$confirmed) {
            return $this->displayError($this->l('Cochez la case de confirmation pour purger les lignes de test.'));
        }

        $before = $this->fetchTestRateLogStats();
        if ($before['count'] === 0) {
            return $this->displayConfirmation($this->l('Aucune ligne de test tarifaire à purger.'));
        }

        $success = Db::getInstance()->delete('oklaschenker_log', OklaSchenkerLogger::testRateWhereClause());
        $deleted = $success ? (int) Db::getInstance()->Affected_rows() : 0;

        OklaSchenkerLogger::log(
            $success ? OklaSchenkerLogger::LEVEL_INFO : OklaSchenkerLogger::LEVEL_ERROR,
            OklaSchenkerLogger::CONTEXT_TEST_RATE_PURGE,
            'Purge des lignes « test tarifaire » du journal',
            [
                'rows_deleted' => $deleted,
                'first_date' => $before['first_date'],
                'last_date' => $before['last_date'],
                'success' => $success,
            ]
        );

        if (!$success) {
            return $this->displayError($this->l('Échec de la purge des lignes de test. Aucune ligne n\'a été supprimée.'));
        }

        return $this->displayConfirmation(sprintf(
            $this->l('%d ligne(s) de test tarifaire supprimée(s) du journal. Les autres journaux et l\'historique des commandes sont intacts.'),
            $deleted
        ));
    }

    private function processPurgeData(): string
    {
        if (!$this->canWrite()) {
            return $this->displayError($this->l('Permission de suppression requise.'));
        }

        $this->purgeAllData();

        return $this->displayConfirmation($this->l('Données du module supprimées définitivement.'));
    }
}
