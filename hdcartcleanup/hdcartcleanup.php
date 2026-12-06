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
        $this->version = '1.0.0';
        $this->author = 'Hervé D';
        $this->bootstrap = true;
        $this->ps_versions_compliancy = ['min' => '9.0.0', 'max' => _PS_VERSION_];
        parent::__construct();
        $this->displayName = 'Nettoyage des paniers abandonnés';
        $this->description = 'Supprime les anciens paniers sans commande, manuellement ou par tâche cron.';
    }

    public function install()
    {
        return parent::install() && Configuration::updateGlobalValue(self::SECRET, bin2hex(random_bytes(32)));
    }

    public function uninstall()
    {
        return parent::uninstall()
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

    private function condition(Shop $shop): string
    {
        $days = max(1, $this->setting(self::DAYS, $shop, self::DEFAULT_DAYS));
        return ' FROM `' . _DB_PREFIX_ . 'cart` c
            WHERE c.id_shop = ' . (int) $shop->id . '
            AND c.date_upd < DATE_SUB(NOW(), INTERVAL ' . $days . ' DAY)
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

    public function cleanup(Shop $shop): array
    {
        $db = Db::getInstance();
        $lock = 'hdcartcleanup_' . substr(hash('sha256', _DB_NAME_ . ':' . (int) $shop->id), 0, 40);
        if ((int) $db->getValue("SELECT GET_LOCK('$lock', 0)", false) !== 1) {
            throw new RuntimeException('Un nettoyage est déjà en cours ou le verrou est indisponible.');
        }

        try {
            $where = $this->condition($shop);
            $result = ['supprimes' => 0, 'erreurs' => 0, 'restants' => 0];
            $cursor = 0;
            $deadline = microtime(true) + 15;
            while (microtime(true) < $deadline) {
                $rows = $db->executeS('SELECT c.id_cart' . $where . ' AND c.id_cart > ' . $cursor . ' ORDER BY c.id_cart LIMIT 150', true, false);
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
                    $cursor = (int) $row['id_cart'];
                    try {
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
        $token = hash_hmac('sha256', 'admin:' . (int) $this->context->employee->id . ':' . (int) $shop->id, _COOKIE_KEY_);
        $feedback = '';
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['hdcartcleanup_action'])) {
            $submitted = $_POST['hdcartcleanup_token'] ?? null;
            if (!is_string($submitted) || !hash_equals($token, $submitted)) {
                return $this->displayError('Session expirée. Rechargez la configuration.');
            }
            $action = $_POST['hdcartcleanup_action'];
            if ($action === 'save') {
                $days = filter_var($_POST['hdcartcleanup_days'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 36500]]);
                $cron = $_POST['hdcartcleanup_cron'] ?? '0';
                if ($days === false || !in_array($cron, ['0', '1'], true)) {
                    $feedback = $this->displayError('Saisissez un nombre entier de jours entre 1 et 36 500.');
                } elseif (Configuration::updateValue(self::DAYS, $days, false, (int) $shop->id_shop_group, (int) $shop->id)
                    && Configuration::updateValue(self::CRON, (int) $cron, false, (int) $shop->id_shop_group, (int) $shop->id)) {
                    $feedback = $this->displayConfirmation('Réglages enregistrés.');
                } else {
                    $feedback = $this->displayError('Impossible d’enregistrer les réglages.');
                }
            } elseif ($action === 'delete' && ($_POST['hdcartcleanup_confirm'] ?? '') === '1') {
                try {
                    $result = $this->cleanup($shop);
                    $summary = sprintf('%d panier(s) supprimé(s), %d restant(s), %d erreur(s).', $result['supprimes'], $result['restants'], $result['erreurs']);
                    $feedback = $result['erreurs'] ? $this->displayError($summary) : $this->displayConfirmation($summary);
                } catch (Throwable $exception) {
                    $feedback = $this->displayError('Nettoyage interrompu. Consultez le compteur avant de relancer.');
                }
            }
        }

        $days = $this->setting(self::DAYS, $shop, self::DEFAULT_DAYS);
        $count = $this->countEligible(Db::getInstance(), $this->condition($shop));
        $cronUrl = $this->context->link->getModuleLink($this->name, 'cron', ['token' => $this->cronToken($shop)], true, null, (int) $shop->id);
        $hidden = '<input type="hidden" name="hdcartcleanup_token" value="' . Tools::safeOutput($token) . '">';
        return $feedback . '<div class="panel"><h3>Nettoyage des paniers abandonnés</h3>
            <form method="post">' . $hidden . '
                <div class="form-group">
                    <label for="hdcartcleanup_days">Nombre de jours depuis la dernière modification</label>
                    <input class="form-control fixed-width-lg" type="number" id="hdcartcleanup_days" name="hdcartcleanup_days" required min="1" max="36500" value="' . $days . '">
                </div>
                <div class="checkbox"><label><input type="checkbox" name="hdcartcleanup_cron" value="1"' . ($this->cronEnabled($shop) ? ' checked' : '') . '> Autoriser le nettoyage par cron</label></div>
                <button class="btn btn-primary" type="submit" name="hdcartcleanup_action" value="save">Enregistrer</button>
            </form>
            <hr>
            <form method="post">' . $hidden . '
                <p><strong>' . $count . ' panier(s) éligible(s)</strong> pour le seuil enregistré de ' . $days . ' jours. Les paniers liés à une commande sont conservés.</p>
                <p>Le nettoyage travaille par lots. S’il reste des paniers, relancez le nettoyage ou laissez la prochaine exécution cron poursuivre.</p>
                <div class="checkbox"><label><input type="checkbox" name="hdcartcleanup_confirm" value="1" required> Je confirme la suppression définitive des paniers éligibles.</label></div>
                <button class="btn btn-danger" type="submit" name="hdcartcleanup_action" value="delete">Supprimer les paniers abandonnés</button>
            </form>
            <hr>
            <label for="hdcartcleanup_url">URL de la tâche cron</label>
            <input id="hdcartcleanup_url" class="form-control" type="text" readonly value="' . Tools::safeOutput($cronUrl) . '">
            <p class="help-block">L’URL contient un jeton secret. Copiez-la dans le planificateur et enregistrez l’activation du cron ci-dessus.</p>
        </div>';
    }
}
