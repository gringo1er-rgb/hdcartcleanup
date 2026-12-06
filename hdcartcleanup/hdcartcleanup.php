<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

class HdCartCleanup extends Module
{
    private const DAYS = 'HDCARTCLEANUP_DAYS';
    private const SECRET = 'HDCARTCLEANUP_SECRET';
    private const CRON = 'HDCARTCLEANUP_CRON';
    private const DEFAULT_DAYS = 90;

    public function __construct()
    {
        $this->name = 'hdcartcleanup';
        $this->tab = 'administration';
        $this->version = '1.2.3';
        $this->author = 'Hervé D';
        $this->bootstrap = true;
        $this->ps_versions_compliancy = ['min' => '9.0.0', 'max' => _PS_VERSION_];
        parent::__construct();
        $this->displayName = 'Optimiseur de base de données';
        $this->description = 'Nettoie les paniers abandonnés, les journaux PrestaShop, les historiques de connexion, les pages consultées, les sources de visite et les sessions anonymes. Délais réglables par catégorie, suppression manuelle ou par tâche cron.';
    }

    public function install()
    {
        return parent::install() && $this->installGuestTracking() && Configuration::updateGlobalValue(self::SECRET, bin2hex(random_bytes(32)));
    }

    public function uninstall()
    {
        foreach (array_keys(self::CATEGORIES) as $type) {
            Configuration::deleteByName(self::DAYS . '_' . strtoupper($type));
            Configuration::deleteByName(self::CRON . '_' . strtoupper($type));
        }
        return parent::uninstall()
            && Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'hdcartcleanup_guest`')
            && Configuration::deleteByName(self::SECRET)
            && Configuration::deleteByName(self::DAYS)
            && Configuration::deleteByName(self::CRON);
    }

    private function setting(string $key, Shop $shop, int $default): int
    {
        $value = Configuration::get($key, null, (int) $shop->id_shop_group, (int) $shop->id);
        return $value === false ? $default : (int) $value;
    }

    public function cronToken(Shop $shop): string
    {
        $secret = (string) Configuration::getGlobalValue(self::SECRET);
        if ($secret === '') {
            throw new RuntimeException('Jeton indisponible.');
        }
        return hash_hmac('sha256', 'cron:' . (int) $shop->id, $secret);
    }

    public function cronEnabled(Shop $shop): bool
    {
        return $this->setting(self::CRON, $shop, 0) === 1;
    }

    private function condition(Shop $shop, int $days): string
    {
        return ' FROM `' . _DB_PREFIX_ . 'cart` c
            WHERE c.id_shop = ' . (int) $shop->id . '
            AND c.date_upd <= DATE_SUB(NOW(), INTERVAL ' . $days . ' DAY)
            AND NOT EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'orders` o WHERE o.id_cart = c.id_cart)';
    }

    private function countEligible(Db $db, string $where): int
    {
        $count = $db->getValue('SELECT COUNT(*)' . $where, false);
        if ($count === false) {
            throw new RuntimeException('Comptage des paniers impossible.');
        }
        return (int) $count;
    }

    private const CATEGORIES = [
        'cart' => 'Paniers abandonnés',
        'log' => 'Journaux PrestaShop',
        'connection' => 'Historique des connexions',
        'page' => 'Pages consultées par les visiteurs',
        'source' => 'Sources de connexion des visiteurs',
        'guest' => 'Données de session des visiteurs sans compte',
    ];

    public function installGuestTracking(): bool
    {
        return Db::getInstance()->execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'hdcartcleanup_guest` (
            id_guest INT UNSIGNED NOT NULL PRIMARY KEY,
            first_seen DATETIME NOT NULL
        ) ENGINE=InnoDB');
    }

    private function categories(): array
    {
        $categories = self::CATEGORIES;
        $db = Db::getInstance();
        $available = array_map('reset', $db->executeS('SHOW TABLES', true, false) ?: []);
        foreach (['connection' => ['connections'], 'page' => ['connections', 'connections_page'], 'source' => ['connections', 'connections_source'], 'guest' => ['connections']] as $type => $tables) {
            foreach ($tables as $table) {
                if (!in_array(_DB_PREFIX_ . $table, $available, true)) {
                    unset($categories[$type]);
                }
            }
        }
        if (Shop::isFeatureActive()) {
            unset($categories['guest']);
        }
        return $categories;
    }

    private function guestCondition(bool $protectConnections = true): string
    {
        $p = _DB_PREFIX_;
        return "COALESCE(g.id_customer,0)=0
            AND NOT EXISTS (SELECT 1 FROM `{$p}cart` c WHERE c.id_guest=g.id_guest)"
            . ($protectConnections ? " AND NOT EXISTS (SELECT 1 FROM `{$p}connections` c WHERE c.id_guest=g.id_guest)" : '');
    }

    private function observeGuests(Db $db): void
    {
        $p = _DB_PREFIX_;
        $condition = $this->guestCondition();
        if (!$db->execute("DELETE t FROM `{$p}hdcartcleanup_guest` t LEFT JOIN `{$p}guest` g ON g.id_guest=t.id_guest WHERE g.id_guest IS NULL OR NOT ($condition)")
            || !$db->execute("INSERT IGNORE INTO `{$p}hdcartcleanup_guest` (id_guest,first_seen)
            SELECT g.id_guest,NOW() FROM `{$p}guest` g WHERE $condition")) {
            throw new RuntimeException('Impossible de dater les sessions sans activité connue.');
        }
    }

    private function queryFor(string $type, Shop $shop, int $days): array
    {
        $p = _DB_PREFIX_;
        $shopId = (int) $shop->id;
        $cutoff = "DATE_SUB(NOW(), INTERVAL $days DAY)";
        $guest = $this->guestCondition($days > 0);
        $logs = Shop::isFeatureActive() ? "id_shop=$shopId AND in_all_shops=0" : "(id_shop=$shopId OR COALESCE(id_shop,0)=0 OR in_all_shops=1)";
        return match ($type) {
            'cart' => ['cart', 'id_cart', $this->condition($shop, $days)],
            'log' => ['log', 'id_log', " FROM `{$p}log` WHERE $logs AND date_add <= $cutoff"],
            'source' => ['connections_source', 'id_connections_source', " FROM `{$p}connections_source` s WHERE s.date_add <= $cutoff"
                . $this->statisticsShopScope('s', $p, $shopId)],
            'page' => ['connections_page', 'id_connections', " FROM `{$p}connections_page` v WHERE COALESCE(v.time_end,v.time_start) <= $cutoff"
                . $this->statisticsShopScope('v', $p, $shopId)],
            'connection' => ['connections', 'id_connections', " FROM `{$p}connections` WHERE date_add <= $cutoff"
                . (Shop::isFeatureActive() ? " AND id_shop=$shopId
                    AND NOT EXISTS (SELECT 1 FROM `{$p}connections_page` v WHERE v.id_connections=`{$p}connections`.id_connections)
                    AND NOT EXISTS (SELECT 1 FROM `{$p}connections_source` s WHERE s.id_connections=`{$p}connections`.id_connections)" : '')],
            'guest' => ['guest', 'id_guest', " FROM `{$p}guest` g WHERE $guest" . ($days === 0 ? '' :
                " AND EXISTS (SELECT 1 FROM `{$p}hdcartcleanup_guest` t WHERE t.id_guest=g.id_guest AND t.first_seen <= $cutoff)")],
        };
    }

    private function statisticsShopScope(string $alias, string $prefix, int $shopId): string
    {
        if (!Shop::isFeatureActive()) {
            return '';
        }
        return " AND EXISTS (SELECT 1 FROM `{$prefix}connections` c
            WHERE c.id_connections=$alias.id_connections AND c.id_shop=$shopId)";
    }

    private function deleteStat(Db $db, string $type, string $key, string $where, int $id): int
    {
        $target = match ($type) { 'source' => ' s', 'page' => ' v', 'guest' => ' g', default => '' };
        if (!$db->execute('DELETE' . $target . $where . " AND $key=$id")) {
            throw new RuntimeException('Suppression impossible.');
        }
        return (int) $db->Affected_Rows();
    }

    private function runCategory(Db $db, string $type, Shop $shop, int $days, float $deadline): array
    {
        [, $key, $where] = $this->queryFor($type, $shop, $days);
        $result = ['supprimes' => 0, 'erreurs' => 0, 'restants' => 0];
        $cursor = 0;
        while (microtime(true) < $deadline) {
            $rows = $db->executeS("SELECT DISTINCT $key" . $where . " AND $key > $cursor ORDER BY $key LIMIT 150", true, false);
            if (!is_array($rows)) {
                throw new RuntimeException('Lecture des paniers impossible.');
            }
            if (!$rows) {
                break;
            }
            foreach ($rows as $row) {
                if (microtime(true) >= $deadline) {
                    break 2;
                }
                $cursor = (int) $row[$key];
                try {
                    if ($type !== 'cart') {
                        $result['supprimes'] += $this->deleteStat($db, $type, $key, $where, $cursor);
                        continue;
                    }
                    $cart = new Cart($cursor);
                    if (!Validate::isLoadedObject($cart) || !$this->countEligible($db, $where . ' AND c.id_cart = ' . $cursor)) {
                        continue;
                    }
                    if ($cart->delete()) {
                        ++$result['supprimes'];
                    } else {
                        ++$result['erreurs'];
                    }
                } catch (Throwable $exception) {
                    ++$result['erreurs'];
                }
            }
        }

        $result['restants'] = $this->countEligible($db, $where);
        return $result;
    }

    private function key(string $base, string $type): string
    {
        return $type === 'cart' && $base === self::DAYS ? $base : $base . '_' . strtoupper($type);
    }

    public function cleanup(Shop $shop, ?array $selection = null): array
    {
        $db = Db::getInstance();
        $lock = 'hdcartcleanup_' . substr(hash('sha256', _DB_NAME_), 0, 40);
        if ((int) $db->getValue("SELECT GET_LOCK('$lock', 0)", false) !== 1) {
            throw new RuntimeException('Un nettoyage est déjà en cours.');
        }
        try {
            $categories = $this->categories();
            if ($selection === null) {
                $selection = [];
                foreach ($categories as $type => $label) {
                    if ($this->setting($this->key(self::CRON, $type), $shop, $type === 'cart' ? 1 : 0)) {
                        $selection[$type] = $this->setting($this->key(self::DAYS, $type), $shop, self::DEFAULT_DAYS);
                    }
                }
            }
            $result = ['supprimes' => 0, 'restants' => 0, 'erreurs' => 0, 'categories' => []];
            $order = ['cart', 'log', 'page', 'source', 'connection', 'guest'];
            $budget = 15 / max(1, count($selection));
            foreach ($order as $type) {
                if (!isset($selection[$type], $categories[$type])) {
                    continue;
                }
                if ($type === 'guest' && $selection[$type] > 0) {
                    $this->observeGuests($db);
                }
                $stats = $this->runCategory($db, $type, $shop, $selection[$type], microtime(true) + $budget);
                $result['categories'][$type] = $stats;
                foreach ($stats as $key => $count) {
                    $result[$key] += $count;
                }
            }
            return $result;
        } finally {
            $db->getValue("SELECT RELEASE_LOCK('$lock')", false);
        }
    }

    public function getContent()
    {
        if (Shop::getContext() !== Shop::CONTEXT_SHOP) {
            return $this->displayError('Sélectionnez une boutique pour configurer le nettoyage.');
        }
        $shop = $this->context->shop;
        $db = Db::getInstance();
        $categories = $this->categories();
        $token = hash_hmac('sha256', 'admin:' . (int) $this->context->employee->id . ':' . (int) $shop->id, _COOKIE_KEY_);
        $feedback = '';
        $action = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? ($_POST['hdcartcleanup_action'] ?? '') : '';
        $values = [];
        foreach ($categories as $type => $label) {
            $values[$type] = $this->setting($this->key(self::DAYS, $type), $shop, self::DEFAULT_DAYS);
        }
        if ($action !== '') {
            $submitted = $_POST['hdcartcleanup_token'] ?? null;
            if (!is_string($submitted) || !hash_equals($token, $submitted)) {
                return $this->displayError('Session expirée. Rechargez la configuration.');
            }
            $invalid = false;
            foreach ($values as $type => $saved) {
                $value = filter_var($_POST['days'][$type] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 36500]]);
                if ($value === false) {
                    $invalid = true;
                } else {
                    $values[$type] = $value;
                }
            }
            if ($action === 'preview') {
                header('Content-Type: application/json; charset=utf-8');
                header('Cache-Control: no-store');
                $counts = [];
                if (!$invalid) {
                    foreach ($values as $type => $days) {
                        $counts[$type] = $this->countEligible($db, $this->queryFor($type, $shop, $days)[2]);
                    }
                }
                exit(json_encode($counts ?: (object) []));
            }
            if ($invalid) {
                $feedback = $this->displayError('Vérifiez les délais saisis.');
            } elseif ($action === 'save') {
                $ok = Configuration::updateValue(self::CRON, (int) isset($_POST['cron_on']), false, (int) $shop->id_shop_group, (int) $shop->id);
                foreach ($values as $type => $days) {
                    $ok = Configuration::updateValue($this->key(self::DAYS, $type), $days, false, (int) $shop->id_shop_group, (int) $shop->id) && $ok;
                    $ok = Configuration::updateValue($this->key(self::CRON, $type), (int) isset($_POST['cron'][$type]), false, (int) $shop->id_shop_group, (int) $shop->id) && $ok;
                }
                if ($ok && isset($categories['guest']) && $values['guest'] > 0) {
                    $this->observeGuests($db);
                }
                $feedback = $ok ? $this->displayConfirmation('Réglages enregistrés.') : $this->displayError('Certains réglages n’ont pas pu être enregistrés.');
            } elseif ($action === 'delete' && ($_POST['confirm'] ?? '') === '1') {
                $selected = array_intersect_key($values, (array) ($_POST['selected'] ?? []));
                try {
                    if (!$selected) {
                        throw new RuntimeException('Aucune sélection.');
                    }
                    $result = $this->cleanup($shop, $selected);
                    $summary = [];
                    foreach ($result['categories'] as $type => $stats) {
                        $summary[] = sprintf('%s — %d supprimé(s), %d restant(s), %d erreur(s).', $categories[$type], $stats['supprimes'], $stats['restants'], $stats['erreurs']);
                    }
                    $message = Tools::safeOutput(implode(' ', $summary));
                    $feedback = $result['erreurs'] ? $this->displayError($message) : $this->displayConfirmation($message);
                } catch (Throwable $exception) {
                    $feedback = $this->displayError('Sélectionnez les catégories à supprimer ou réessayez si un nettoyage est déjà en cours.');
                }
            }
        }

        $cronUrl = $this->context->link->getModuleLink($this->name, 'cron', ['token' => $this->cronToken($shop)], true, null, (int) $shop->id);
        $rows = '';
        foreach ($categories as $type => $label) {
            $count = $this->countEligible($db, $this->queryFor($type, $shop, $values[$type])[2]);
            $checked = $this->setting($this->key(self::CRON, $type), $shop, $type === 'cart' ? 1 : 0) ? ' checked' : '';
            $rows .= '<tr><th scope="row"><label for="days-' . $type . '">' . Tools::safeOutput($label) . '</label></th>'
                . '<td><input id="days-' . $type . '" class="form-control fixed-width-sm" type="number" required min="0" max="36500" name="days[' . $type . ']" value="' . $values[$type] . '"></td>'
                . '<td><output aria-live="polite" data-count="' . $type . '">' . $count . '</output></td>'
                . '<td><input aria-label="Inclure au nettoyage manuel" name="selected[' . $type . ']" type="checkbox" value="1"></td>'
                . '<td><input aria-label="Inclure au cron" name="cron[' . $type . ']" type="checkbox" value="1"' . $checked . '></td></tr>';
        }
        $unavailable = array_diff_key(self::CATEGORIES, $categories);
        $notes = $unavailable ? '<p>Non disponibles dans ce contexte : ' . Tools::safeOutput(implode(', ', $unavailable)) . '.</p>' : '';
        return $feedback . '<div class="panel"><h3>Optimiseur de base de données</h3>' . $notes . '
            <form method="post" id="hdcartcleanup-form">
                <input type="hidden" name="hdcartcleanup_token" value="' . Tools::safeOutput($token) . '">
                <div class="table-responsive"><table class="table"><thead><tr><th>Catégorie</th><th>Délai en jours</th><th>À supprimer</th><th scope="col">Suppression manuelle<br><label><input type="checkbox" data-select-all="selected" aria-label="Tout sélectionner pour la suppression manuelle"> Tout sélectionner</label></th>
                    <th scope="col">Cron<br><label><input type="checkbox" data-select-all="cron" aria-label="Tout sélectionner pour le cron"> Tout sélectionner</label></th></tr></thead><tbody>' . $rows . '</tbody></table></div>
                <p>À 0 jour, la suppression peut inclure des paniers encore utilisés. Les paniers liés à une commande et les sessions liées à un compte ou à un panier sont conservés.</p>
                <p>Les connexions, les pages consultées et leurs sources se nettoient séparément. En multiboutique, une connexion ayant encore une page ou une source est conservée pour garder son rattachement à la boutique. Pour un délai supérieur à 0, les sessions anonymes sans panier ni connexion sont datées à partir de leur premier repérage.</p>
                <div class="checkbox"><label><input type="checkbox" name="cron_on" value="1"' . ($this->cronEnabled($shop) ? ' checked' : '') . '> Autoriser le nettoyage par cron</label></div>
                <button class="btn btn-primary" type="submit" name="hdcartcleanup_action" value="save">Enregistrer les réglages</button>
                <hr>
                <p>Le nettoyage manuel utilise les délais saisis. Plusieurs passages peuvent être nécessaires.</p>
                <div class="checkbox"><label><input type="checkbox" name="confirm" value="1"> Je confirme la suppression définitive des catégories cochées.</label></div>
                <button class="btn btn-danger" type="submit" name="hdcartcleanup_action" value="delete">Supprimer les données sélectionnées</button>
            </form><hr>
            <label for="hdcartcleanup_url">URL de la tâche cron</label>
            <input id="hdcartcleanup_url" class="form-control" type="text" readonly value="' . Tools::safeOutput($cronUrl) . '">
            </div><script src="' . Tools::safeOutput($this->_path . 'views/js/preview.js') . '"></script>';
    }
}
