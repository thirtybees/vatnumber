<?php
/**
 * Copyright (C) 2017-2026 thirty bees
 * Copyright (C) 2007-2016 PrestaShop SA
 *
 * thirty bees is an extension to the PrestaShop software by PrestaShop SA.
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * that is bundled with this package in the file LICENSE.md.
 * It is also available through the world-wide-web at this URL:
 * https://opensource.org/licenses/afl-3.0.php
 * If you did not receive a copy of the license and are unable to
 * obtain it through the world-wide-web, please send an email
 * to license@thirtybees.com so we can send you a copy immediately.
 *
 * @author    thirty bees <modules@thirtybees.com>
 * @author    PrestaShop SA <contact@prestashop.com>
 * @copyright 2017-2026 thirty bees
 * @copyright 2007-2016 PrestaShop SA
 * @license   Academic Free License (AFL 3.0)
 * PrestaShop is an internationally registered trademark of PrestaShop SA.
 */

if (!defined('_TB_VERSION_')) {
    exit;
}

require_once __DIR__.'/classes/VatNumberFormat.php';
require_once __DIR__.'/classes/VatNumberCheck.php';
require_once __DIR__.'/classes/VatNumberViesUnavailableException.php';
require_once __DIR__.'/classes/VatNumberViesClient.php';
require_once __DIR__.'/classes/VatNumberOrderHold.php';

/**
 * VatNumber module
 */
class VatNumber extends TaxManagerModule
{
    /**
     * Legacy sentinel that versions before 2.7.4 stored in Address->vat_number
     * for the removed checkbox based exemption. Kept only to recognize and
     * reject it: it never grants an exemption anymore.
     */
    const VAT_EXEMPTION_FLAG = 'vatExemption';

    /** VAT numbers checked per cron run, to respect VIES rate limits. */
    const CRON_BATCH_SIZE = 20;

    /**
     * Upper bound for the cron's optional &limit= override. Larger batches
     * drain a big queue faster, but stay polite towards VIES.
     */
    const CRON_MAX_BATCH_SIZE = 100;

    /** The queue is filled this many batches ahead of what one run checks. */
    const CRON_QUEUE_AHEAD_FACTOR = 5;

    /**
     * Wall clock budget of one cron run, seconds. Kept below the common
     * 60 second gateway timeout of web servers in front of PHP, so a run
     * called from a browser or a web cron always gets its answer back.
     */
    const CRON_TIME_BUDGET_SECONDS = 40;

    /**
     * What happens when VIES cannot answer while a customer saves a VAT
     * number (setting VATNUMBER_UNAVAILABLE_MODE):
     *   block - the number is refused until VIES answers; every exempt
     *           order is backed by a confirmed number (the classic flow)
     *   tax   - accepted provisionally, VAT is charged until confirmed
     *   hold  - accepted provisionally and exempt; paid orders wait in the
     *           "awaiting VAT check" status until the number is confirmed
     */
    const MODE_BLOCK = 'block';
    const MODE_TAX = 'tax';
    const MODE_HOLD = 'hold';

    /** Names of the order status for held orders, per language ISO code. */
    const HOLD_STATE_NAMES = [
        'en' => 'Awaiting VAT number check',
        'nl' => 'Wacht op btw-controle',
        'de' => 'Wartet auf USt-IdNr.-Pruefung',
        'fr' => 'En attente du controle TVA',
        'es' => 'Pendiente de control de IVA',
        'it' => 'In attesa del controllo IVA',
    ];

    /** Names of the order status for rejected numbers, per language ISO code. */
    const FAILED_STATE_NAMES = [
        'en' => 'VAT number check failed',
        'nl' => 'Btw-controle mislukt',
        'de' => 'USt-IdNr.-Pruefung fehlgeschlagen',
        'fr' => 'Controle TVA echoue',
        'es' => 'Control de IVA fallido',
        'it' => 'Controllo IVA non riuscito',
    ];

    /**
     * Seconds the circuit breaker stays open after a VIES failure. While
     * open, no new VIES requests are made and numbers are accepted
     * provisionally right away, so a struggling VIES is not hammered.
     */
    const VIES_BREAKER_SECONDS = 300;

    /** Hours without a cron run before the config page shows a warning. */
    const CRON_STALE_HOURS = 24;

    /**
     * Distinct numbers one customer may have checked live per window. More
     * than that is a script, not a business correcting a typo; the save is
     * refused instead of being accepted provisionally.
     */
    const CUSTOMER_RATE_LIMIT = 5;
    const CUSTOMER_RATE_WINDOW_SECONDS = 3600;

    /**
     * Live checks per window for visitors that cannot be tied to a customer
     * yet (registration, guest checkout). Beyond this the number is still
     * accepted, but provisionally, and the cron verifies it: a flood from
     * anonymous sessions then costs the shop no VIES requests at all.
     */
    const ANONYMOUS_RATE_LIMIT = 30;

    /** Numbers named in one rejection log entry. */
    const MAX_REJECTED_IN_LOG = 20;

    /** Tolerance when deciding whether an order carried any VAT at all. */
    const VAT_CHARGED_EPSILON = 0.005;

    /** Entropy floor for the generated cron token. */
    const MIN_TOKEN_DISTINCT_CHARS = 8;

    /**
     * Menu name of the how-to page per language ISO code. Tab names are
     * stored per language in the database, so they cannot come from the
     * translation files; languages not listed get the English name.
     */
    const HOW_TO_TAB_NAMES = [
        'en' => 'VAT numbers how-to',
        'nl' => 'Btw-nummers uitleg',
        'de' => 'USt-IdNr. Anleitung',
        'fr' => 'Numeros de TVA : guide',
        'es' => 'Numeros de IVA: guia',
        'it' => 'Partite IVA: guida',
    ];

    /** Page title of the rejected numbers list per language ISO code. */
    const REJECTED_TAB_NAMES = [
        'en' => 'Rejected VAT numbers',
        'nl' => 'Afgekeurde btw-nummers',
        'de' => 'Abgelehnte USt-IdNr.',
        'fr' => 'Numeros de TVA rejetes',
        'es' => 'Numeros de IVA rechazados',
        'it' => 'Partite IVA respinte',
    ];

    /** @var bool Re-entrancy guard: a status change by the module fires the history hook again. */
    protected static $changingState = false;

    /** @var array Controllers this module ships. */
    public $controllers = ['cron'];

    /**
     * @throws PrestaShopException
     */
    public function __construct()
    {
        $this->name = 'vatnumber';
        $this->tab = 'billing_invoicing';
        $this->version = '2.7.19';
        $this->author = 'thirty bees';
        $this->need_instance = true;

        $this->tax_manager_class = 'VATNumberTaxManager';

        $this->bootstrap = true;
        parent::__construct();

        if ((int) Configuration::get('VATNUMBER_COUNTRY') === 0) {
            $this->warning = $this->l('No default country set.');
        }

        $this->displayName = $this->l('VAT Exemption Module');
        $this->description = $this->l('This module adds handling of VAT exemptions for various tax laws.');
        // The actionObjectAddressValidateController hook this module depends
        // on was introduced in thirty bees 1.6.0. On older cores the module
        // would install but never validate anything.
        $this->tb_versions_compliancy = '>= 1.6.0';
        $this->tb_min_version = '1.6.0';
        $this->ps_versions_compliancy = ['min' => '1.6', 'max' => _PS_VERSION_];
    }

    /**
     * Install. Core has no rollback for a failed module install, so on any
     * failure after the module row exists the partial install is undone
     * here, instead of leaving a half installed module behind.
     *
     * @return bool
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    public function install()
    {
        if (!parent::install()) {
            return false;
        }
        // A re-install over a populated table must not destroy the audit
        // trail when a later step fails.
        $tableExisted = static::checkTableExists();
        try {
            $ok = $this->executeSqlScript('install')
                && $this->registerHook('actionObjectAddressValidateController')
                && $this->registerHook('actionObjectAddressAddBefore')
                && $this->registerHook('actionObjectAddressUpdateBefore')
                && $this->registerHook('displayAdminOrderRight')
                && $this->registerHook('actionValidateOrder')
                && $this->registerHook('actionOrderHistoryAddAfter')
                && $this->installTab()
                && $this->installOrderStates()
                && Configuration::updateValue('VATNUMBER_MANAGEMENT', 1)
                && Configuration::updateValue('VATNUMBER_CHECKING', 1)
                && Configuration::updateValue('VATNUMBER_UNAVAILABLE_MODE', static::MODE_BLOCK)
                && Configuration::updateValue('VATNUMBER_RELEASE_STATE', 0)
                && Configuration::updateValue('VATNUMBER_UNPAID_FAILED_STATE', 0)
                && Configuration::updateValue('VATNUMBER_FAILED_MAIL', 1)
                && Configuration::updateValue('VATNUMBER_COUNTRY', (int) Configuration::get('PS_COUNTRY_DEFAULT'))
                && Configuration::updateValue('VATNUMBER_OWN_NUMBER', '')
                && Configuration::updateValue('VATNUMBER_VERIFY_SINCE', '')
                && Configuration::updateValue('VATNUMBER_CHECK_DOMESTIC', 0)
                && Configuration::updateValue('VATNUMBER_CLEAR_REJECTED', 0)
                && static::setGlobal('VATNUMBER_CRON_TOKEN', static::generateCronToken());
        } catch (Exception $e) {
            static::log('Install failed: %s', 3, $e->getMessage());
            $this->_errors[] = $e->getMessage();
            $ok = false;
        }
        if (!$ok) {
            if (!$this->_errors) {
                $this->_errors[] = $this->l('One of the installation steps failed, see the shop log');
            }
            try {
                $this->uninstall($tableExisted);
            } catch (Exception $e) {
                static::log('Undoing the failed install failed too: %s', 3, $e->getMessage());
                $this->_errors[] = $e->getMessage();
            }
        }

        return $ok;
    }

    /**
     * Whether the check table exists.
     *
     * @return bool
     * @throws PrestaShopException
     */
    public static function checkTableExists(): bool
    {
        $pattern = str_replace('_', '\_', _DB_PREFIX_.'vatnumber_check');
        $rows = Db::getInstance()->executeS('SHOW TABLES LIKE \''.pSQL($pattern).'\'');

        return is_array($rows) && count($rows) > 0;
    }

    /**
     * Back office pages of the module: the how-to page as a menu entry
     * under Localization next to Taxes, and the rejected numbers list as a
     * hidden page reached through the module's tab bar. Idempotent.
     *
     * @return bool
     * @throws PrestaShopException
     */
    public function installTab(): bool
    {
        return $this->installAdminTab('AdminVatNumberHowTo', (int) Tab::getIdFromClassName('AdminParentLocalization'), static::getHowToTabNames())
            && $this->installAdminTab('AdminVatNumberRejected', -1, static::getTabNames(static::REJECTED_TAB_NAMES));
    }

    /**
     * Create one admin tab unless it exists. Core grants a new tab only to
     * SuperAdmin and the installing employee's profile; every profile that
     * may view orders gets the same rights here, so the people who handle
     * orders can also open the VAT pages and use the check on the order
     * page.
     *
     * @param string $className Admin controller class name.
     * @param int $idParent Parent tab id, -1 for a page without menu entry.
     * @param array<int,string> $names Name per language id.
     *
     * @return bool
     * @throws PrestaShopException
     */
    protected function installAdminTab(string $className, int $idParent, array $names): bool
    {
        if ((int) Tab::getIdFromClassName($className)) {
            return true;
        }
        $tab = new Tab();
        $tab->class_name = $className;
        $tab->module = $this->name;
        $tab->id_parent = $idParent;
        $tab->active = true;
        $tab->name = $names;
        // Tab::add() returns the result of initAccess(), which is false
        // without an employee context even though the tab row was created.
        $tab->add();
        if (!$tab->id) {
            return false;
        }

        return static::copyTabAccess((int) $tab->id, 'AdminOrders');
    }

    /**
     * Give every profile the rights it has on another admin page (for
     * example Orders) on one of the module's pages. Rights a profile already
     * has on the module page are never lowered.
     *
     * @param int $idTab Module tab to grant rights on.
     * @param string $fromClassName Admin controller whose rights are copied.
     *
     * @return bool
     * @throws PrestaShopException
     */
    public static function copyTabAccess(int $idTab, string $fromClassName): bool
    {
        $idFrom = (int) Tab::getIdFromClassName($fromClassName);
        if (!$idFrom || !$idTab) {
            return false;
        }
        $db = Db::getInstance();
        $source = $db->executeS('SELECT `id_profile`, `view`, `add`, `edit`, `delete` FROM `'._DB_PREFIX_.'access` WHERE `id_tab` = '.$idFrom);
        $current = $db->executeS('SELECT `id_profile`, `view`, `add`, `edit`, `delete` FROM `'._DB_PREFIX_.'access` WHERE `id_tab` = '.$idTab);
        if ($source === false || $current === false) {
            throw new PrestaShopException('Failed to read access rights: '.$db->getMsgError());
        }
        $existing = [];
        foreach ($current as $row) {
            $existing[(int) $row['id_profile']] = $row;
        }
        $rows = [];
        foreach ($source as $row) {
            $idProfile = (int) $row['id_profile'];
            $old = isset($existing[$idProfile]) ? $existing[$idProfile] : ['view' => 0, 'add' => 0, 'edit' => 0, 'delete' => 0];
            $rows[] = [
                'id_profile' => $idProfile,
                'id_tab'     => $idTab,
                'view'       => max((int) $row['view'], (int) $old['view']),
                'add'        => max((int) $row['add'], (int) $old['add']),
                'edit'       => max((int) $row['edit'], (int) $old['edit']),
                'delete'     => max((int) $row['delete'], (int) $old['delete']),
            ];
        }
        if (!$rows) {
            return true;
        }
        if (!$db->insert('access', $rows, false, true, Db::REPLACE)) {
            throw new PrestaShopException('Failed to grant access rights on tab '.$idTab.': '.$db->getMsgError());
        }

        return true;
    }

    /**
     * Menu names of the how-to page for every installed language.
     *
     * @return array<int, string> Name per language id.
     * @throws PrestaShopException
     */
    public static function getHowToTabNames(): array
    {
        return static::getTabNames(static::HOW_TO_TAB_NAMES);
    }

    /**
     * Tab names for every installed language from a list per ISO code;
     * languages not listed get the English name.
     *
     * @param array<string,string> $namesByIso
     *
     * @return array<int, string> Name per language id.
     * @throws PrestaShopException
     */
    protected static function getTabNames(array $namesByIso): array
    {
        $names = [];
        foreach (Language::getLanguages(false) as $language) {
            $iso = strtolower((string) $language['iso_code']);
            $names[(int) $language['id_lang']] = $namesByIso[$iso] ?? $namesByIso['en'];
        }

        return $names;
    }

    /**
     * Remove the module's admin tabs, if present.
     *
     * @return bool
     * @throws PrestaShopException
     */
    public function uninstallTab(): bool
    {
        $ok = true;
        foreach (['AdminVatNumberHowTo', 'AdminVatNumberRejected'] as $className) {
            $idTab = (int) Tab::getIdFromClassName($className);
            if ($idTab) {
                $tab = new Tab($idTab);
                $ok = (bool) $tab->delete() && $ok;
            }
        }

        return $ok;
    }

    /**
     * Create the two order statuses of the "exempt and hold" mode unless
     * they exist. Both count as paid, valid and invoiced, like the paid
     * status an order comes from: moving between paid statuses never books
     * a payment twice and never touches stock or sales statistics.
     *
     * @return bool
     * @throws PrestaShopException
     */
    public function installOrderStates(): bool
    {
        return static::installOrderState('VATNUMBER_OS_HOLD', static::HOLD_STATE_NAMES, '#FF8C00')
            && static::installOrderState('VATNUMBER_OS_FAILED', static::FAILED_STATE_NAMES, '#DC143C');
    }

    /**
     * Create one module order status unless a live one is already stored.
     *
     * @param string $configKey Global configuration key holding the status id.
     * @param array<string,string> $namesByIso Name per language ISO code.
     * @param string $color
     *
     * @return bool
     * @throws PrestaShopException
     */
    protected static function installOrderState(string $configKey, array $namesByIso, string $color): bool
    {
        $idState = (int) static::getGlobal($configKey);
        if ($idState) {
            $existing = new OrderState($idState);
            if (Validate::isLoadedObject($existing) && !$existing->deleted) {
                return true;
            }
        }
        $state = new OrderState();
        $state->name = static::getTabNames($namesByIso);
        $state->template = array_fill_keys(array_keys($state->name), '');
        $state->color = $color;
        $state->module_name = 'vatnumber';
        $state->send_email = false;
        $state->invoice = true;
        $state->logable = true;
        $state->paid = true;
        $state->shipped = false;
        $state->delivery = false;
        $state->hidden = false;
        $state->unremovable = true;
        $state->pdf_invoice = false;
        $state->pdf_delivery = false;
        $state->deleted = false;
        if (!$state->add()) {
            throw new PrestaShopException('Could not create the order status stored in '.$configKey);
        }

        return static::setGlobal($configKey, (int) $state->id);
    }

    /**
     * Mark the module's order statuses deleted. Orders that carry them keep
     * showing their name; the statuses are no longer offered.
     *
     * @return bool
     * @throws PrestaShopException
     */
    public function retireOrderStates(): bool
    {
        foreach (['VATNUMBER_OS_HOLD', 'VATNUMBER_OS_FAILED'] as $configKey) {
            $idState = (int) static::getGlobal($configKey);
            if (!$idState) {
                continue;
            }
            $state = new OrderState($idState);
            if (Validate::isLoadedObject($state) && !$state->deleted) {
                $state->deleted = true;
                if (!$state->update()) {
                    throw new PrestaShopException('Could not retire order status '.$idState);
                }
            }
        }

        return true;
    }

    /**
     * The configured behaviour when VIES cannot answer; see MODE_*.
     *
     * @return string
     * @throws PrestaShopException
     */
    public static function getMode(): string
    {
        $mode = (string) Configuration::get('VATNUMBER_UNAVAILABLE_MODE');

        return in_array($mode, [static::MODE_BLOCK, static::MODE_TAX, static::MODE_HOLD], true) ? $mode : static::MODE_BLOCK;
    }

    /**
     * Start watching an order placed without VAT while its number was not
     * yet confirmed (hold mode only). The order is put on hold once it is
     * paid; see hookActionOrderHistoryAddAfter().
     *
     * @param array $params Hook parameters, contains 'order'.
     *
     * @return void
     * @throws PrestaShopException
     */
    public function hookActionValidateOrder($params)
    {
        $order = isset($params['order']) ? $params['order'] : null;
        if (!$order instanceof Order || static::getMode() !== static::MODE_HOLD) {
            return;
        }
        try {
            $info = static::getOrderVatInfo($order);
            if ($info['exempt'] && $info['vat_number'] !== '' && $info['status'] !== VatNumberCheck::STATUS_VALID) {
                VatNumberOrderHold::create((int) $order->id, $info['vat_number']);
            }
        } catch (Exception $e) {
            // Never break the checkout: the order exists, only the hold is missing.
            static::log('Order %d could not be watched for its VAT number check: %s', 3, (int) $order->id, $e->getMessage());
        }
    }

    /**
     * React to a new order status of a watched order. Core fires
     * actionValidateOrder before the first status is written, so the hold
     * can only be applied here, once the order reaches a paid status.
     *
     * - A paid status on a waiting or held order: the paid status is
     *   remembered and the order moves to "awaiting VAT check" (or is
     *   released or failed at once when the number is settled already).
     * - An employee moving a held order on by hand: their decision wins,
     *   the hold is closed.
     *
     * @param array $params Hook parameters, contains 'order_history'.
     *
     * @return void
     * @throws PrestaShopException
     */
    public function hookActionOrderHistoryAddAfter($params)
    {
        $history = isset($params['order_history']) ? $params['order_history'] : null;
        if (static::$changingState || !$history instanceof OrderHistory) {
            return;
        }
        $idOrder = (int) $history->id_order;
        try {
            $hold = VatNumberOrderHold::find($idOrder);
            if (!$hold || !in_array($hold['state'], [VatNumberOrderHold::STATE_WAITING, VatNumberOrderHold::STATE_HELD], true)) {
                return;
            }
            $idNewState = (int) $history->id_order_state;
            if (in_array($idNewState, [(int) static::getGlobal('VATNUMBER_OS_HOLD'), (int) static::getGlobal('VATNUMBER_OS_FAILED')], true)) {
                return;
            }
            if ($hold['state'] === VatNumberOrderHold::STATE_HELD && (int) $history->id_employee) {
                VatNumberOrderHold::setState($idOrder, VatNumberOrderHold::STATE_CLOSED);

                return;
            }
            $newState = new OrderState($idNewState);
            if (!Validate::isLoadedObject($newState) || !$newState->paid || $newState->shipped) {
                return;
            }
            $this->holdPaidOrder(new Order($idOrder), $hold['vat_number'], $idNewState);
        } catch (Exception $e) {
            static::log('The VAT hold of order %d could not be applied: %s', 3, $idOrder, $e->getMessage());
        }
    }

    /**
     * A watched order just reached a paid status: hold it, or settle it at
     * once when VIES has answered in the meantime.
     *
     * @param Order $order
     * @param string $normalizedNumber
     * @param int $idPaidState The paid status the order just received.
     *
     * @return void
     * @throws PrestaShopException
     */
    protected function holdPaidOrder(Order $order, string $normalizedNumber, int $idPaidState): void
    {
        $idOrder = (int) $order->id;
        $status = VatNumberCheck::getStatus($normalizedNumber);
        if ($status === VatNumberCheck::STATUS_VALID) {
            VatNumberOrderHold::setState($idOrder, VatNumberOrderHold::STATE_RELEASED, $idPaidState);

            return;
        }
        if ($status === VatNumberCheck::STATUS_INVALID) {
            VatNumberOrderHold::setState($idOrder, VatNumberOrderHold::STATE_FAILED, $idPaidState);
            static::changeOrderState($order, (int) static::getGlobal('VATNUMBER_OS_FAILED'));
            static::log('VIES rejected VAT number %s; order %d was placed without VAT and needs a review.', 3, $normalizedNumber, $idOrder);
            static::notifyShopOfRejection($order, $normalizedNumber);

            return;
        }
        VatNumberOrderHold::setState($idOrder, VatNumberOrderHold::STATE_HELD, $idPaidState);
        static::changeOrderState($order, (int) static::getGlobal('VATNUMBER_OS_HOLD'));
        static::log('Order %d waits until VIES has confirmed VAT number %s.', 1, $idOrder, $normalizedNumber);
    }

    /**
     * Settle the watched orders of a number after its status changed.
     * Called by VatNumberCheck::recordResult().
     *
     * - Confirmed: a held order goes to the release status (setting) or
     *   back to the paid status it came from; a not yet paid order simply
     *   continues.
     * - Rejected: a held order goes to "VAT number check failed"; a not yet
     *   paid order keeps its status or goes to the configured one; the shop
     *   is mailed when that setting is on.
     * - An order that was moved on in the meantime is left alone.
     *
     * @param string $normalizedNumber
     * @param string $status New status, one of the VatNumberCheck::STATUS_* constants.
     *
     * @return void
     * @throws PrestaShopException
     */
    public static function resolveHolds(string $normalizedNumber, string $status): void
    {
        if ($status !== VatNumberCheck::STATUS_VALID && $status !== VatNumberCheck::STATUS_INVALID) {
            return;
        }
        foreach (VatNumberOrderHold::findOpenOrders($normalizedNumber) as $idOrder) {
            $hold = VatNumberOrderHold::find($idOrder);
            $order = new Order($idOrder);
            if (!$hold || !Validate::isLoadedObject($order)) {
                VatNumberOrderHold::setState($idOrder, VatNumberOrderHold::STATE_CLOSED);
                continue;
            }
            $isHeld = $hold['state'] === VatNumberOrderHold::STATE_HELD;
            if ($isHeld && (int) $order->getCurrentState() !== (int) static::getGlobal('VATNUMBER_OS_HOLD')) {
                VatNumberOrderHold::setState($idOrder, VatNumberOrderHold::STATE_CLOSED);
                continue;
            }
            $idShop = (int) $order->id_shop;
            if ($status === VatNumberCheck::STATUS_VALID) {
                if ($isHeld) {
                    $target = (int) Configuration::get('VATNUMBER_RELEASE_STATE', null, null, $idShop);
                    if (!$target || !static::isPaidTargetState($target)) {
                        $target = $hold['id_order_state_paid'];
                    }
                    static::changeOrderState($order, $target);
                }
                VatNumberOrderHold::setState($idOrder, VatNumberOrderHold::STATE_RELEASED);
                static::log('VIES confirmed VAT number %s; order %d continues.', 1, $normalizedNumber, $idOrder);
                continue;
            }
            if ($isHeld) {
                static::changeOrderState($order, (int) static::getGlobal('VATNUMBER_OS_FAILED'));
            } else {
                $target = (int) Configuration::get('VATNUMBER_UNPAID_FAILED_STATE', null, null, $idShop);
                if ($target && static::isUnpaidTargetState($target)) {
                    static::changeOrderState($order, $target);
                }
            }
            VatNumberOrderHold::setState($idOrder, VatNumberOrderHold::STATE_FAILED);
            static::log('VIES rejected VAT number %s; order %d was placed without VAT and needs a review.', 3, $normalizedNumber, $idOrder);
            static::notifyShopOfRejection($order, $normalizedNumber);
        }
    }

    /**
     * Whether a status may receive a released order: paid, not shipped.
     *
     * @param int $idState
     *
     * @return bool
     * @throws PrestaShopException
     */
    public static function isPaidTargetState(int $idState): bool
    {
        $state = new OrderState($idState);

        return Validate::isLoadedObject($state) && !$state->deleted && $state->paid && !$state->shipped;
    }

    /**
     * Whether a status may receive a rejected order that is not paid yet:
     * not paid (a paid status would book a payment that never came) and
     * not shipped.
     *
     * @param int $idState
     *
     * @return bool
     * @throws PrestaShopException
     */
    public static function isUnpaidTargetState(int $idState): bool
    {
        $state = new OrderState($idState);

        return Validate::isLoadedObject($state) && !$state->deleted && !$state->paid && !$state->shipped;
    }

    /**
     * Give an order a new status without mail to the customer. The history
     * hook fired by this change is ignored by the module itself.
     *
     * @param Order $order
     * @param int $idState
     *
     * @return void
     * @throws PrestaShopException
     */
    protected static function changeOrderState(Order $order, int $idState): void
    {
        $state = new OrderState($idState);
        if (!Validate::isLoadedObject($state)) {
            throw new PrestaShopException('Order status '.$idState.' does not exist');
        }
        static::$changingState = true;
        try {
            $history = new OrderHistory();
            $history->id_order = (int) $order->id;
            $history->id_employee = 0;
            $history->changeIdOrderState($idState, $order, true);
            if (!$history->add()) {
                throw new PrestaShopException('Could not give order '.(int) $order->id.' status '.$idState);
            }
        } finally {
            static::$changingState = false;
        }
    }

    /**
     * Mail the shop that an order was placed without VAT under a number VIES
     * rejected, when that setting is on. A failed mail is logged; the
     * rejection itself is already in the log and on the order.
     *
     * @param Order $order
     * @param string $normalizedNumber
     *
     * @return void
     * @throws PrestaShopException
     */
    protected static function notifyShopOfRejection(Order $order, string $normalizedNumber): void
    {
        $idShop = (int) $order->id_shop;
        if (!Configuration::get('VATNUMBER_FAILED_MAIL', null, null, $idShop)) {
            return;
        }
        $to = (string) Configuration::get('PS_SHOP_EMAIL', null, null, $idShop);
        $idLang = (int) Configuration::get('PS_LANG_DEFAULT', null, null, $idShop);
        $iso = (string) Language::getIsoById($idLang);
        if (!is_dir(__DIR__.'/mails/'.$iso)) {
            $idLang = (int) Language::getIdByIso('en');
        }
        if ($to === '' || !$idLang) {
            static::log('No shop e-mail address or language to report the rejected VAT number %s of order %d to.', 2, $normalizedNumber, (int) $order->id);

            return;
        }
        $sent = Mail::Send(
            $idLang,
            'vatnumber_rejected',
            sprintf(static::translate('VAT number rejected for order %s'), (string) $order->reference),
            [
                '{order_reference}' => (string) $order->reference,
                '{order_id}'        => (int) $order->id,
                '{vat_number}'      => $normalizedNumber,
            ],
            $to,
            null,
            null,
            null,
            null,
            null,
            __DIR__.'/mails/',
            false,
            $idShop
        );
        if (!$sent) {
            static::log('The mail about the rejected VAT number %s of order %d could not be sent.', 3, $normalizedNumber, (int) $order->id);
        }
    }

    /**
     * Translate a string from a static context. Tools::displayError() only
     * consults the core error catalogue, so module strings passed through it
     * can never be translated; this helper uses the module catalogue in
     * translations/, like $this->l() does.
     *
     * @param string $string
     *
     * @return string
     */
    protected static function translate(string $string): string
    {
        return Translate::getModuleTranslation('vatnumber', $string, 'vatnumber');
    }

    /**
     * Write a message to the shop log, translated into the language of the
     * current request: the employee's language in the back office, the
     * shop's default language for the scheduled task. The "vatnumber:"
     * prefix is never translated, so searching the log for it always works.
     * Technical details passed as arguments (exception texts) stay as they
     * are.
     *
     * @param string $message English source text with sprintf placeholders.
     * @param int $severity 1 informative, 2 warning, 3 error, 4 major issue.
     * @param mixed ...$args Values for the placeholders.
     *
     * @return void
     * @throws PrestaShopException
     */
    public static function log(string $message, int $severity, ...$args): void
    {
        PrestaShopLogger::addLog('vatnumber: '.vsprintf(static::translate($message), $args), $severity);
    }

    /**
     * Generate the secret for the cron endpoint and verify it actually is
     * random: core's passwdGen() silently degrades to a constant string when
     * the system random source fails, which would leave the endpoint open.
     *
     * @return string
     * @throws PrestaShopException
     */
    public static function generateCronToken(): string
    {
        $token = Tools::passwdGen(32);
        if (strlen($token) !== 32 || count(array_unique(str_split($token))) < static::MIN_TOKEN_DISTINCT_CHARS) {
            throw new PrestaShopException('Failed to generate a secure cron token');
        }

        return $token;
    }

    /**
     * Configuration values that describe the module as a whole (the VIES
     * breaker, the cron state, the cron secret) are stored in the global
     * scope on purpose: the check table is shared by all shops, and an
     * outage is an outage for every shop.
     *
     * @param string $key
     *
     * @return string|null|false
     * @throws PrestaShopException
     */
    public static function getGlobal(string $key)
    {
        return Configuration::getGlobalValue($key);
    }

    /**
     * Store a configuration value in the global scope, see getGlobal().
     *
     * @param string $key
     * @param mixed $value
     *
     * @return bool
     * @throws PrestaShopException
     */
    public static function setGlobal(string $key, $value): bool
    {
        return Configuration::updateGlobalValue($key, $value);
    }

    /**
     * Execute one of the SQL scripts in sql/. Placeholders PREFIX_,
     * ENGINE_TYPE, CHARSET_TYPE and COLLATE_TYPE get replaced with the
     * shop's actual values. Scripts are single statements or statements
     * separated by a semicolon at the end of a line.
     *
     * @param string $script Script name without path and extension.
     *
     * @return bool
     * @throws PrestaShopException
     */
    public function executeSqlScript(string $script): bool
    {
        $allowed = [
            'install',
            'uninstall',
            'upgrade-2.7.5-id-address',
            'upgrade-2.7.5-id-customer',
            'upgrade-2.7.5-valid-proof',
            'upgrade-2.7.5-status-index',
            'upgrade-2.7.6-customer-index',
            'upgrade-2.7.6-drop-status-index',
        ];
        if (!in_array($script, $allowed, true)) {
            throw new PrestaShopException('Unknown SQL script: '.$script);
        }
        $file = __DIR__.'/sql/'.$script.'.sql';
        if (!file_exists($file)) {
            throw new PrestaShopException('SQL script not found: '.$file);
        }
        $content = file_get_contents($file);
        if ($content === false) {
            throw new PrestaShopException('Failed to read SQL script: '.$file);
        }
        $content = str_replace(
            ['PREFIX_', 'ENGINE_TYPE', 'CHARSET_TYPE', 'COLLATE_TYPE'],
            [_DB_PREFIX_, _MYSQL_ENGINE_, 'utf8mb4', 'utf8mb4_unicode_ci'],
            $content
        );
        foreach (array_filter(array_map('trim', preg_split("/;\s*[\r\n]+/", $content))) as $statement) {
            if (!Db::getInstance()->execute($statement)) {
                throw new PrestaShopException('SQL script '.$script.' failed: '.Db::getInstance()->getMsgError());
            }
        }

        return true;
    }

    /**
     * Whether the check table has a column. Used by upgrades to apply
     * schema scripts only once.
     *
     * @param string $column
     *
     * @return bool
     * @throws PrestaShopException
     */
    public static function checkTableHasColumn(string $column): bool
    {
        $rows = Db::getInstance()->executeS('SHOW COLUMNS FROM `'._DB_PREFIX_.'vatnumber_check` WHERE Field = \''.pSQL($column).'\'');

        return is_array($rows) && count($rows) > 0;
    }

    /**
     * Whether the check table has an index with this name. Used by upgrades
     * to apply schema scripts only once.
     *
     * @param string $index
     *
     * @return bool
     * @throws PrestaShopException
     */
    public static function checkTableHasIndex(string $index): bool
    {
        $rows = Db::getInstance()->executeS('SHOW INDEX FROM `'._DB_PREFIX_.'vatnumber_check` WHERE Key_name = \''.pSQL($index).'\'');

        return is_array($rows) && count($rows) > 0;
    }

    /**
     * Uninstall. The module's own objects go first, so a failure there
     * leaves the module row in place and the uninstall can be retried;
     * core's uninstall runs last.
     *
     * The check table is dropped, including the VIES consultation IDs. That
     * is documented on the how-to page and in the README: make a backup
     * before uninstalling if the proof is still needed.
     *
     * @param bool $keepTable Keep the check table, used by the install
     *                        rollback when the table existed before.
     *
     * @return bool
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    public function uninstall($keepTable = false)
    {
        // Core's uninstall calls disable(), which rewrites
        // VATNUMBER_MANAGEMENT; that key is therefore removed last.
        return ($keepTable || $this->executeSqlScript('uninstall'))
               && $this->uninstallTab()
               && $this->retireOrderStates()
               && Configuration::deleteByName('VATNUMBER_OWN_NUMBER')
               && Configuration::deleteByName('VATNUMBER_CHECKING')
               && Configuration::deleteByName('VATNUMBER_MANUAL')
               && Configuration::deleteByName('VATNUMBER_COUNTRY')
               && Configuration::deleteByName('VATNUMBER_REQUIRE_VALIDATION')
               && Configuration::deleteByName('VATNUMBER_UNAVAILABLE_MODE')
               && Configuration::deleteByName('VATNUMBER_RELEASE_STATE')
               && Configuration::deleteByName('VATNUMBER_UNPAID_FAILED_STATE')
               && Configuration::deleteByName('VATNUMBER_FAILED_MAIL')
               && Configuration::deleteByName('VATNUMBER_OS_HOLD')
               && Configuration::deleteByName('VATNUMBER_OS_FAILED')
               && Configuration::deleteByName('VATNUMBER_CRON_LAST_SUMMARY')
               && Configuration::deleteByName('VATNUMBER_VERIFY_SINCE')
               && Configuration::deleteByName('VATNUMBER_CHECK_DOMESTIC')
               && Configuration::deleteByName('VATNUMBER_CLEAR_REJECTED')
               && Configuration::deleteByName('VATNUMBER_CRON_TOKEN')
               && Configuration::deleteByName('VATNUMBER_VIES_DOWN_UNTIL')
               && Configuration::deleteByName('VATNUMBER_CRON_LAST_RUN')
               && parent::uninstall()
               && Configuration::deleteByName('VATNUMBER_MANAGEMENT');
    }

    /**
     * Enable the module and switch VAT number management on.
     *
     * @param bool $forceAll
     *
     * @return bool
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    public function enable($forceAll = false)
    {
        return parent::enable($forceAll)
            && Configuration::updateValue('VATNUMBER_MANAGEMENT', 1);
    }

    /**
     * Disable the module and switch VAT number management off.
     *
     * @param bool $forceAll
     *
     * @return void
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    public function disable($forceAll = false)
    {
        parent::disable($forceAll);
        Configuration::updateValue('VATNUMBER_MANAGEMENT', 0);
    }

    /**
     * Front office address validation. Core collects the returned error
     * strings and blocks the address save with them.
     *
     * @param array $params
     *
     * @return string[]
     * @throws PrestaShopException
     */
    public function hookActionObjectAddressValidateController($params)
    {
        if (isset($params['object']) && $params['object'] instanceof Address) {
            $error = static::validateNumber($params['object']);
            if (is_string($error)) {
                return [ $error ];
            }
        }
        return [];
    }

    /**
     * Back office address saves do not pass through validateController(),
     * so these Before hooks run the same validation there. See
     * validateAddressFromBackOffice() for how a failure is reported.
     *
     * @param array $params
     *
     * @return void
     * @throws PrestaShopException
     */
    public function hookActionObjectAddressAddBefore($params)
    {
        $this->validateAddressFromBackOffice($params);
    }

    /**
     * @param array $params
     *
     * @return void
     * @throws PrestaShopException
     */
    public function hookActionObjectAddressUpdateBefore($params)
    {
        $this->validateAddressFromBackOffice($params);
    }

    /**
     * Validate an address on back office saves only. Front office saves are
     * already covered by the ValidateController hook; running twice would
     * double the VIES traffic.
     *
     * Before hooks cannot block the save, so a failed check is surfaced as
     * a controller error (shown to the employee after the save) and logged.
     * The tax manager independently refuses the exemption for numbers that
     * do not pass the same checks, so a bad number slipping into the
     * database never grants 0% VAT.
     *
     * Imports are skipped: a CSV with thousands of addresses must not fire
     * thousands of live VIES requests inside one request. The cron queues
     * and verifies imported numbers afterwards.
     *
     * @param array $params
     *
     * @return void
     * @throws PrestaShopException
     */
    protected function validateAddressFromBackOffice(array $params): void
    {
        $controller = $this->context->controller;
        if (!($controller instanceof Controller) || $controller->controller_type !== 'admin') {
            return;
        }
        if ($controller instanceof AdminImportController) {
            return;
        }
        if (!isset($params['object']) || !($params['object'] instanceof Address)) {
            return;
        }
        $address = $params['object'];
        if ($address->deleted) {
            // Address::delete() soft-deletes via update(); a stale VAT
            // number must never make an address undeletable.
            return;
        }
        $error = static::validateNumber($address);
        if (is_string($error)) {
            static::log('Address %d was saved in the back office with a VAT number that fails validation: %s', 3, (int) $address->id, $error);
            if ($controller instanceof AdminController) {
                $controller->errors[] = sprintf($this->l('VAT number check: %s'), $error);
            }
        }
    }

    /**
     * Panel in the right column of the back office order page: the VAT
     * number this order was placed with, its current verification status,
     * the stored proof, and a button that checks the number at VIES in a
     * popup without leaving the order.
     *
     * @param array $params Hook parameters, contains 'id_order'.
     *
     * @return string
     * @throws PrestaShopException
     */
    public function hookDisplayAdminOrderRight($params)
    {
        $idOrder = (int) (isset($params['id_order']) ? $params['id_order'] : 0);
        try {
            $order = new Order($idOrder);
            if (!Validate::isLoadedObject($order)) {
                return '';
            }
            $address = new Address((int) $order->id_address_invoice);
            if (!Validate::isLoadedObject($address)) {
                return '';
            }
            $vatNumber = trim((string) $address->vat_number);
            if ($vatNumber === '') {
                return '';
            }

            return $this->renderOrderVatPanel($order, $vatNumber);
        } catch (Exception $e) {
            static::log('The VAT panel of order %d could not be shown: %s', 3, $idOrder, $e->getMessage());

            return '<div class="panel"><h3><i class="icon icon-euro"></i> '.$this->l('VAT exemption').'</h3>'
                .'<div class="alert alert-danger">'.sprintf($this->l('Could not display the VAT status: %s'), Tools::safeOutput($e->getMessage())).'</div></div>';
        }
    }

    /**
     * Build the order page VAT panel from its template.
     *
     * @param Order $order
     * @param string $vatNumber Trimmed VAT number of the invoice address.
     *
     * @return string
     * @throws PrestaShopException
     * @throws SmartyException
     */
    protected function renderOrderVatPanel(Order $order, string $vatNumber): string
    {
        $legacy = VatNumberCheck::isLegacySentinel($vatNumber);
        $normalized = $legacy ? '' : VatNumberCheck::normalize($vatNumber);
        $check = $legacy ? null : VatNumberCheck::findByNumber($normalized);

        $this->context->controller->addJS($this->_path.'views/js/admin_order.js');
        $this->context->smarty->assign([
            'vatnumber_vat_charged'  => ((float) $order->total_paid_tax_incl - (float) $order->total_paid_tax_excl) > static::VAT_CHARGED_EPSILON,
            'vatnumber_legacy'       => $legacy,
            'vatnumber_number'       => $normalized,
            'vatnumber_status'       => $check ? (string) $check->status : '',
            'vatnumber_badge'        => static::badgeFor($check ? (string) $check->status : null),
            'vatnumber_status_date'  => $check ? (string) $check->date_upd : '',
            'vatnumber_trader_name'  => $check ? (string) $check->trader_name : '',
            'vatnumber_valid_date'   => $check && $check->valid_date ? (string) $check->valid_date : '',
            'vatnumber_valid_proof'  => $check ? (string) $check->valid_request_id : '',
            'vatnumber_hold'         => (string) ((VatNumberOrderHold::find((int) $order->id) ?: ['state' => ''])['state']),
            'vatnumber_check_url'    => $this->context->link->getAdminLink('AdminVatNumberRejected', true),
            'vatnumber_id_order'     => (int) $order->id,
        ]);

        return $this->context->smarty->fetch($this->local_path.'views/templates/hook/order_panel.tpl');
    }

    /**
     * Label colour and text for a verification status, shared by the order
     * panel and the popup check.
     *
     * @param string|null $status One of the VatNumberCheck::STATUS_* constants,
     *                            null when the number was never checked.
     *
     * @return array{class: string, label: string}
     */
    public static function badgeFor(?string $status): array
    {
        if ($status === VatNumberCheck::STATUS_VALID) {
            return ['class' => 'label-success', 'label' => static::translate('Valid, confirmed by VIES')];
        }
        if ($status === VatNumberCheck::STATUS_INVALID) {
            return ['class' => 'label-danger', 'label' => static::translate('Invalid, rejected by VIES')];
        }
        if ($status === VatNumberCheck::STATUS_UNVERIFIED) {
            return ['class' => 'label-warning', 'label' => static::translate('Awaiting verification')];
        }

        return ['class' => 'label-default', 'label' => static::translate('Never checked')];
    }

    /**
     * Compatibility entry point. Core's AddressController and AuthController
     * only call assignTemplateVars() when this method exists (a guard that
     * predates 2.7.4). The checkbox exemption it used to serve is gone, so
     * there is nothing left to adjust; the method must stay for the guard.
     *
     * @param Address|null $address
     *
     * @return void
     */
    public static function adjustAddressForLayout($address)
    {
    }

    /**
     * Map of address country ISO code to VIES VAT number prefix.
     *
     * @return array<string, string>
     */
    public static function getPrefixIntracomVAT(): array
    {
        $intracomArray = [
            'AT' => 'AT', //Austria
            'BE' => 'BE', //Belgium
            'DK' => 'DK', //Denmark
            'FI' => 'FI', //Finland
            'FR' => 'FR', //France
            'FX' => 'FR', //France metropolitaine
            'DE' => 'DE', //Germany
            'GR' => 'EL', //Greece
            'IE' => 'IE', //Ireland
            'IT' => 'IT', //Italy
            'LU' => 'LU', //Luxembourg
            'NL' => 'NL', //Netherlands
            'PT' => 'PT', //Portugal
            'ES' => 'ES', //Spain
            'SE' => 'SE', //Sweden
            'CY' => 'CY', //Cyprus
            'EE' => 'EE', //Estonia
            'HU' => 'HU', //Hungary
            'LV' => 'LV', //Latvia
            'LT' => 'LT', //Lithuania
            'MT' => 'MT', //Malta
            'PL' => 'PL', //Poland
            'SK' => 'SK', //Slovakia
            'CZ' => 'CZ', //Czech Republic
            'SI' => 'SI', //Slovenia
            'RO' => 'RO', //Romania
            'BG' => 'BG', //Bulgaria
            'HR' => 'HR', //Croatia
            'XI' => 'XI' // Northern Ireland
        ];

        return $intracomArray;
    }

    /**
     * Whether the VAT number field applies to a country. GB is included
     * because Northern Ireland businesses have GB addresses but XI VAT
     * numbers under the EU-UK protocol; thirty bees has no separate XI
     * country.
     *
     * @param int $idCountry
     *
     * @return bool
     * @throws PrestaShopException
     */
    public static function isApplicable(int $idCountry): bool
    {
        $idCountry = (int)$idCountry;
        if ($idCountry) {
            $isoCode = Country::getIsoById($idCountry);
            if ($isoCode) {
                return $isoCode === 'GB'
                    || array_key_exists($isoCode, static::getPrefixIntracomVAT());
            }
        }
        return false;
    }

    /**
     * Whether an address country may carry a number with this VIES prefix.
     * Several ISO codes can map to one prefix (FR and FX), and XI numbers
     * belong to Northern Ireland businesses whose address country is GB.
     *
     * @param string|false $isoAddress Country ISO code of the address, false
     *                                 when the country is unknown.
     * @param string $prefix VIES prefix of the number.
     *
     * @return bool
     */
    public static function countryMatchesPrefix($isoAddress, string $prefix): bool
    {
        $isoAddress = strtoupper((string) $isoAddress);
        $prefix = strtoupper((string) $prefix);
        if ($prefix === 'XI' && $isoAddress === 'GB') {
            return true;
        }

        return in_array($isoAddress, array_keys(static::getPrefixIntracomVAT(), $prefix, true), true);
    }

    /**
     * Offline shape checks of a normalized number: known prefix and the
     * official format of that country. No network access.
     *
     * @param string $normalized Normalized number including prefix.
     *
     * @return string|null Translated error message, or null when the shape
     *                     is fine.
     */
    public static function checkNumberShape(string $normalized): ?string
    {
        $prefix = substr($normalized, 0, 2);
        if (strlen($normalized) < 3 || !in_array($prefix, static::getPrefixIntracomVAT(), true)) {
            return static::translate('Invalid VAT number prefix.');
        }
        if (!VatNumberFormat::isValid($prefix, substr($normalized, 2))) {
            return static::translate('VAT number format is invalid for this country.');
        }

        return null;
    }

    /**
     * The offline part of what makes a number acceptable on an address:
     * not the legacy sentinel, a valid shape, and a prefix that fits the
     * address country. The tax manager repeats this as a safety net for
     * numbers that reached the database without passing validateNumber()
     * (imports, webservice, back office saves).
     *
     * @param Address $address
     *
     * @return bool
     * @throws PrestaShopException
     */
    public static function isPlausibleForAddress(Address $address): bool
    {
        $vatNumber = trim((string) $address->vat_number);
        if ($vatNumber === '' || VatNumberCheck::isLegacySentinel($vatNumber)) {
            return false;
        }
        $normalized = VatNumberCheck::normalize($vatNumber);
        if (static::checkNumberShape($normalized) !== null) {
            return false;
        }
        if (!static::countryMatchesPrefix(Country::getIsoById((int) $address->id_country), substr($normalized, 0, 2))) {
            return false;
        }

        // Same business name rule as on save; matters for addresses that
        // bypassed validateNumber() (imports, webservice).
        return static::companyNameFor($address, (int) $address->id_customer) !== '';
    }

    /**
     * Test whether a given number is a valid one. Validation tests largely
     * depend on the current module configuration. This method works for all
     * configuration modes.
     *
     * @param Address $address The address with the VAT number to verify.
     *
     * @return true|string Boolean true for a valid number. Error string on
     *                     validation failure or an invalid number.
     *
     * @throws PrestaShopException
     */
    public static function validateNumber(AddressCore $address)
    {
        $address->vat_number = trim((string) $address->vat_number);
        $vatNumber = $address->vat_number;
        if ($vatNumber === '') {
            return true;
        }

        // The legacy checkbox sentinel is customer typeable. It must never
        // pass as a VAT number.
        if (VatNumberCheck::isLegacySentinel($vatNumber)) {
            return static::translate('Invalid VAT number.');
        }

        if (!Configuration::get('VATNUMBER_MANAGEMENT')) {
            return true;
        }

        // Which customer is doing this? Core sets Address->id_customer only
        // after validateController(), and one step registration fills in a
        // placeholder id, so the address field alone cannot be trusted.
        $idCustomer = static::resolveCustomerId($address);

        // A VAT number belongs to a business. The theme may hide the
        // company field for some countries; fall back to the customer's
        // company before refusing.
        if (static::companyNameFor($address, $idCustomer) === '') {
            return static::translate('VAT number, but no company name given.');
        }

        $normalized = VatNumberCheck::normalize($vatNumber);
        $shapeError = static::checkNumberShape($normalized);
        if ($shapeError !== null) {
            return $shapeError;
        }

        $isoAddress = strtoupper((string) Country::getIsoById((int) $address->id_country));
        if (!static::countryMatchesPrefix($isoAddress, substr($normalized, 0, 2))) {
            return static::translate('VAT number inconsistent with country.');
        }

        // Domestic customers pay VAT anyway; their number only needs to be
        // well formed, unless the merchant wants domestic numbers confirmed
        // too (so a non-existing number never reaches invoices and the
        // accounting export).
        if ((int) $address->id_country === (int) Configuration::get('VATNUMBER_COUNTRY')
            && !Configuration::get('VATNUMBER_CHECK_DOMESTIC')
        ) {
            return true;
        }

        if (Configuration::get('VATNUMBER_CHECKING')) {
            $errors = static::webServiceCheck($normalized, (int) $address->id, $idCustomer);
            if (count($errors)) {
                return $errors[0];
            }
        }

        return true;
    }

    /**
     * The customer an address save belongs to, or 0 when unknown. The
     * address field is only trusted when it matches the logged in customer;
     * core assigns it after validation and uses a placeholder during one
     * step registration.
     *
     * @param AddressCore $address
     *
     * @return int
     */
    protected static function resolveCustomerId(AddressCore $address): int
    {
        $context = Context::getContext();
        $controller = ($context && isset($context->controller)) ? $context->controller : null;
        if ($controller instanceof Controller && $controller->controller_type === 'admin') {
            // Employees edit a real customer's address: the address field
            // is authoritative here.
            return (int) $address->id_customer;
        }
        if ($context && isset($context->customer) && $context->customer instanceof Customer && (int) $context->customer->id) {
            // Logged in front office customer, whatever the address says.
            return (int) $context->customer->id;
        }

        // Registration or guest checkout: no trustworthy customer yet.
        return 0;
    }

    /**
     * Company name for a VAT number check: the address company, or the
     * customer account's company when the address field is empty.
     *
     * @param AddressCore $address
     * @param int $idCustomer
     *
     * @return string
     * @throws PrestaShopException
     */
    protected static function companyNameFor(AddressCore $address, int $idCustomer): string
    {
        $company = trim((string) $address->company);
        if ($company === '' && $idCustomer) {
            $customer = new Customer($idCustomer);
            if (Validate::isLoadedObject($customer)) {
                $company = trim((string) $customer->company);
            }
        }

        return $company;
    }

    /**
     * Validate a VAT number using the EC's VIES web service, with a local
     * cache and a graceful fallback on service outages.
     *
     * Flow:
     *   1. A VIES confirmed 'valid' result younger than
     *      VatNumberCheck::CACHE_DAYS is served from the local database, no
     *      network access. A recent 'invalid' answer is also served from
     *      cache for a short while, so repeated saves do not hammer VIES.
     *   2. A customer that keeps submitting different numbers is refused
     *      (CUSTOMER_RATE_LIMIT per hour): that is a script, and every live
     *      request it causes would count against the shop at VIES.
     *   3. When the circuit breaker is open (VIES failed within the last
     *      VIES_BREAKER_SECONDS), no request is attempted at all.
     *   4. Otherwise VIES is asked with the interactive time budget.
     *   5. When VIES cannot answer, whenViesUnavailable() decides: refused in
     *      block mode, otherwise accepted provisionally as 'unverified' for
     *      the cron to re-check. An existing 'valid' record is never
     *      downgraded by an outage: the last confirmed state and its
     *      consultation ID are kept.
     *
     * @param string $vatNumber The VAT number, including country code.
     * @param int $idAddress Address the number belongs to, if known.
     * @param int $idCustomer Customer submitting it, if known.
     *
     * @return string[] Error messages. An empty array means the number is
     *                  valid, cached valid, or provisionally accepted.
     *
     * @throws PrestaShopException
     */
    public static function webServiceCheck(string $vatNumber, int $idAddress = 0, int $idCustomer = 0): array
    {
        $normalized = VatNumberCheck::normalize($vatNumber);
        if ($normalized === '') {
            return [];
        }
        $countryCode = substr($normalized, 0, 2);
        $plainNumber = substr($normalized, 2);

        try {
            $check = VatNumberCheck::findByNumber($normalized);
            if ($check && $check->isFreshValid()) {
                return [];
            }
            if ($check && $check->isFreshInvalid()) {
                return [static::translate('VAT number not registered at your tax authorities.')];
            }

            if (!$check) {
                $recent = VatNumberCheck::countRecentByCustomer($idCustomer, static::CUSTOMER_RATE_WINDOW_SECONDS);
                if ($idCustomer && $recent >= static::CUSTOMER_RATE_LIMIT) {
                    static::log('Customer %d entered too many different VAT numbers in a short time and was asked to try again later', 3, (int) $idCustomer);

                    return [static::translate('Too many different VAT numbers were entered in a short time. Please try again later.')];
                }
                if (!$idCustomer && $recent >= static::ANONYMOUS_RATE_LIMIT) {
                    // Anonymous flood (registration or guest checkout): VIES
                    // is not asked on its behalf.
                    static::log('Too many VAT number checks by visitors who are not logged in; %s was not checked live', 2, $normalized);

                    return static::whenViesUnavailable(null, $normalized, $countryCode, $idAddress, 0);
                }
            }

            if ((int) static::getGlobal('VATNUMBER_VIES_DOWN_UNTIL') > time()) {
                // Circuit breaker open: VIES failed very recently, do not
                // send another request.
                return static::whenViesUnavailable($check, $normalized, $countryCode, $idAddress, $idCustomer);
            }

            try {
                $result = VatNumberViesClient::checkVat($countryCode, $plainNumber, static::getRequester(), true);
            } catch (VatNumberViesUnavailableException $e) {
                // One busy or broken member state says nothing about the
                // others, so only a general outage pauses all VIES traffic.
                if (!$e->isMemberStateProblem()) {
                    static::openBreaker();
                }
                static::log('VIES could not be reached for VAT number %s. Reason: %s', 3, $normalized, $e->getMessage());

                return static::whenViesUnavailable($check, $normalized, $countryCode, $idAddress, $idCustomer);
            } catch (PrestaShopException $e) {
                // Server misconfiguration (no curl, no soap): alert the
                // merchant at the highest severity, checking is effectively
                // disabled until fixed.
                static::openBreaker();
                static::log('VAT numbers cannot be checked on this server (number %s). Fix this server problem: %s', 4, $normalized, $e->getMessage());

                return static::whenViesUnavailable($check, $normalized, $countryCode, $idAddress, $idCustomer);
            }

            if ($result['valid']) {
                VatNumberCheck::recordResult($normalized, $countryCode, VatNumberCheck::STATUS_VALID, VatNumberCheck::SOURCE_VIES, $result['requestIdentifier'], $result['name'], $result['address'], $idAddress, $idCustomer);

                return [];
            }

            VatNumberCheck::recordResult($normalized, $countryCode, VatNumberCheck::STATUS_INVALID, VatNumberCheck::SOURCE_VIES, $result['requestIdentifier'], '', '', $idAddress, $idCustomer);

            return [static::translate('VAT number not registered at your tax authorities.')];
        } catch (Exception $e) {
            // Log the full cause; show the customer only a generic message.
            // Raw exception text can contain database details.
            static::log('The check of VAT number %s failed: %s', 3, $normalized, $e->getMessage());

            return [static::translate('Failed to validate the VAT number. Please try again later.')];
        }
    }

    /**
     * VIES could not be asked about a number a customer is saving. In block
     * mode the number is refused, unless VIES confirmed it before (that
     * confirmation and its proof stay valid); otherwise it is accepted
     * provisionally and the cron verifies it later.
     *
     * @param VatNumberCheck|null $check Existing record, null when none.
     * @param string $normalized
     * @param string $countryCode
     * @param int $idAddress
     * @param int $idCustomer
     *
     * @return string[] Error messages; empty when the number is accepted.
     * @throws PrestaShopException
     */
    protected static function whenViesUnavailable(?VatNumberCheck $check, string $normalized, string $countryCode, int $idAddress, int $idCustomer): array
    {
        if (static::getMode() === static::MODE_BLOCK) {
            if ($check && $check->status === VatNumberCheck::STATUS_VALID) {
                return [];
            }

            return [static::translate('Your VAT number cannot be checked right now. Please try again in a few minutes, or continue without a VAT number.')];
        }
        static::acceptProvisionally($check, $normalized, $countryCode, $idAddress, $idCustomer);

        return [];
    }

    /**
     * Open the circuit breaker: no VIES requests for VIES_BREAKER_SECONDS.
     *
     * @return void
     * @throws PrestaShopException
     */
    protected static function openBreaker(): void
    {
        static::setGlobal('VATNUMBER_VIES_DOWN_UNTIL', time() + static::VIES_BREAKER_SECONDS);
    }

    /**
     * Record a provisional acceptance during a VIES outage. An existing
     * 'valid' record is left untouched, so an outage never destroys a
     * confirmed verification or its consultation ID.
     *
     * @param VatNumberCheck|null $check Existing record, if any.
     * @param string $normalized
     * @param string $countryCode
     * @param int $idAddress
     * @param int $idCustomer
     *
     * @return void
     * @throws PrestaShopException
     */
    protected static function acceptProvisionally(?VatNumberCheck $check, string $normalized, string $countryCode, int $idAddress, int $idCustomer): void
    {
        if ($check && $check->status === VatNumberCheck::STATUS_VALID) {
            return;
        }
        VatNumberCheck::recordResult($normalized, $countryCode, VatNumberCheck::STATUS_UNVERIFIED, VatNumberCheck::SOURCE_FORMAT, '', '', '', $idAddress, $idCustomer);
    }

    /**
     * The verification start date from the settings, or null when not set
     * or not a valid date.
     *
     * @return string|null Date in Y-m-d format.
     * @throws PrestaShopException
     */
    public static function getVerifySince(): ?string
    {
        $date = trim((string) Configuration::get('VATNUMBER_VERIFY_SINCE'));
        if ($date === '' || !Validate::isDate($date)) {
            return null;
        }

        return $date;
    }

    /**
     * The shop's own VAT number as configured, split for the VIES requester
     * fields, or null when not configured. Sending it makes VIES return a
     * consultation ID with every check.
     *
     * @return array{countryCode: string, number: string}|null For example
     *         ['countryCode' => 'NL', 'number' => '123456789B01'].
     * @throws PrestaShopException
     */
    public static function getRequester(): ?array
    {
        $own = VatNumberCheck::normalize((string) Configuration::get('VATNUMBER_OWN_NUMBER'));
        if (strlen($own) < 4) {
            return null;
        }

        return ['countryCode' => substr($own, 0, 2), 'number' => substr($own, 2)];
    }

    /**
     * One scheduled run: housekeeping, then verification of queued numbers
     * against VIES within a time budget. Called by the cron controller.
     *
     * @param int|null $limit Maximum numbers to check in one run, defaults
     *                        to CRON_BATCH_SIZE, capped at CRON_MAX_BATCH_SIZE.
     *
     * @return array{checked: int, confirmed: int, rejected: int, malformed: int, failed: int, pending: int, vies_down: bool, purged: int, dropped_old: int, queued: int, message: string}
     *               Summary: numbers checked, confirmed, rejected (by VIES),
     *               malformed (settled locally), failed, purged, dropped_old,
     *               queued, pending, vies_down, and a plain words message.
     *
     * @throws PrestaShopException
     */
    public static function runBackgroundChecks(?int $limit = null): array
    {
        $limit = min(static::CRON_MAX_BATCH_SIZE, max(1, (int) ($limit === null ? static::CRON_BATCH_SIZE : $limit)));
        $deadline = microtime(true) + static::CRON_TIME_BUDGET_SECONDS;

        $summary = array_merge([
            'checked'   => 0,
            'confirmed' => 0,
            'rejected'  => 0,
            'malformed' => 0,
            'failed'    => 0,
            'pending'   => 0,
            'vies_down' => false,
            'paused'    => [],
            'cleared'   => 0,
        ], static::runHousekeeping($limit));

        $rows = VatNumberCheck::getPending($limit);
        $remaining = $limit - count($rows);
        if ($remaining > 0) {
            $rows = array_merge($rows, VatNumberCheck::getStale($remaining));
        }

        $rejected = [];
        $malformed = [];
        foreach ($rows as $row) {
            if (microtime(true) > $deadline) {
                static::log('Background verification: time budget used up, the remaining numbers are checked in the next run', 1);
                break;
            }
            if (in_array($row['country_code'], $summary['paused'], true)) {
                // That member state is busy or down this run; the row stays
                // queued and is checked in the next run.
                continue;
            }
            if (!static::checkQueuedRow($row, $summary, $rejected, $malformed)) {
                break;
            }
        }

        static::logRejections($rejected, $malformed);

        $summary['pending'] = VatNumberCheck::countPending();
        static::setGlobal('VATNUMBER_CRON_LAST_RUN', time());
        // Kept for the settings page, so the outcome is visible without
        // reading the cron's JSON answer.
        static::setGlobal('VATNUMBER_CRON_LAST_SUMMARY', (string) json_encode([
            'checked'   => $summary['checked'],
            'confirmed' => $summary['confirmed'],
            'rejected'  => $summary['rejected'],
            'malformed' => $summary['malformed'],
            'pending'   => $summary['pending'],
            'vies_down' => $summary['vies_down'],
        ]));
        $summary['message'] = static::describeRun($summary);

        return $summary;
    }

    /**
     * Housekeeping before a run: purge orphaned rows, drop queued numbers
     * of customers inactive since the start date, and queue numbers found
     * on addresses that were never checked. Each step is isolated: a
     * failure is logged and never aborts the verification work.
     *
     * The address table is scanned once per set, and the sets are shared by
     * all steps.
     *
     * @param int $limit Batch size of this run.
     *
     * @return array{purged: int, dropped_old: int, queued: int}
     * @throws PrestaShopException
     */
    protected static function runHousekeeping(int $limit): array
    {
        $result = ['purged' => 0, 'dropped_old' => 0, 'queued' => 0];
        $verifySince = static::getVerifySince();

        try {
            // Every number on any address row, deleted ones included: those
            // are the historical addresses orders point at.
            $allNumbers = VatNumberCheck::getAddressNumbers(null, true);
            $result['purged'] = VatNumberCheck::purgeOrphaned($allNumbers);
        } catch (Exception $e) {
            static::log('Background verification: cleaning up old results was skipped: %s', 3, $e->getMessage());
        }

        try {
            if ($verifySince !== null) {
                // Historical (soft deleted) addresses count as active too:
                // orders and their invoices still point at them.
                $result['dropped_old'] = VatNumberCheck::removeInactiveUnverified(VatNumberCheck::getAddressNumbers($verifySince, true));
            }
            // Only numbers on live addresses are queued for verification.
            $liveNumbers = VatNumberCheck::getAddressNumbers($verifySince);
            $result['queued'] = VatNumberCheck::queueMissing($liveNumbers, $limit * static::CRON_QUEUE_AHEAD_FACTOR);
        } catch (Exception $e) {
            static::log('Background verification: updating the queue was skipped: %s', 3, $e->getMessage());
        }

        return $result;
    }

    /**
     * Verify one queued row. Numbers that cannot possibly validate (bad
     * prefix or format, e.g. seeded legacy garbage) are settled locally,
     * VIES would only say no. A row queued without an address gets linked
     * to the address carrying the number, so the rejected numbers list can
     * name the customer.
     *
     * @param array{id_vatnumber_check:string,vat_number:string,country_code:string,status:string,id_address:int|string,id_customer:int|string} $row
     *        Table row (all columns; only the ones used are listed).
     * @param array{checked:int,confirmed:int,rejected:int,malformed:int,failed:int,pending:int,vies_down:bool,paused:string[],cleared:int,purged:int,dropped_old:int,queued:int} $summary
     *        Updated in place.
     * @param string[] $rejected Numbers VIES rejected, collected for the log.
     * @param string[] $malformed Numbers settled locally, collected for the log.
     *
     * @return bool False when the run should stop (VIES unreachable).
     * @throws PrestaShopException
     */
    protected static function checkQueuedRow(array $row, array &$summary, array &$rejected, array &$malformed): bool
    {
        $number = $row['vat_number'];
        $idAddress = (int) $row['id_address'];
        $idCustomer = (int) $row['id_customer'];
        if (!$idAddress) {
            try {
                $linked = VatNumberCheck::findPrimaryAddress($number);
                if ($linked) {
                    $idAddress = $linked['id_address'];
                    $idCustomer = $linked['id_customer'];
                }
            } catch (Exception $e) {
                // The link only serves the overview; the check itself goes on.
                static::log('Background verification: the address of %s could not be looked up: %s', 2, $number, $e->getMessage());
            }
        }

        try {
            if ($row['status'] !== VatNumberCheck::STATUS_VALID && static::checkNumberShape($number) !== null) {
                VatNumberCheck::recordResult($number, substr($number, 0, 2), VatNumberCheck::STATUS_INVALID, VatNumberCheck::SOURCE_FORMAT, '', '', '', $idAddress, $idCustomer);
                $summary['malformed']++;
                $malformed[] = $number;

                return true;
            }
        } catch (Exception $e) {
            static::log('Background verification: marking the malformed number %s as invalid failed: %s', 3, $number, $e->getMessage());
            $summary['failed']++;
            static::rotateRow($row);

            return true;
        }

        try {
            $result = VatNumberViesClient::checkVat($row['country_code'], substr($number, 2), static::getRequester());
        } catch (PrestaShopException $e) {
            // No transport at all (no curl, no soap): every row would fail
            // the same way. Say it once, loudly, and stop.
            static::openBreaker();
            static::log('Background verification: VAT numbers cannot be checked on this server, the run was stopped. Fix this server problem: %s', 4, $e->getMessage());
            $summary['vies_down'] = true;

            return false;
        } catch (VatNumberViesUnavailableException $e) {
            if ($e->isMemberStateProblem()) {
                // Only this member state is busy or down: skip its numbers
                // for the rest of the run and go on with the other countries.
                static::rotateRow($row);
                $summary['paused'][] = $row['country_code'];
                static::log('Background verification: the VAT database of %s is busy or unavailable (%s); its numbers are checked in the next run', 2, $row['country_code'], $e->getViesCode());

                return true;
            }
            // VIES as a whole is down. Stop the run, the rest would fail the
            // same way. The row is rotated to the back so it cannot block
            // the queue head forever.
            static::openBreaker();
            static::rotateRow($row);
            static::log('Background verification: VIES could not be reached, the run was stopped. Reason: %s', 2, $e->getMessage());
            $summary['vies_down'] = true;

            return false;
        } catch (Exception $e) {
            static::log('Background verification: the check of %s failed: %s', 3, $number, $e->getMessage());
            $summary['failed']++;
            static::rotateRow($row);

            return true;
        }

        $summary['checked']++;
        try {
            if ($result['valid']) {
                VatNumberCheck::recordResult($number, $row['country_code'], VatNumberCheck::STATUS_VALID, VatNumberCheck::SOURCE_VIES, $result['requestIdentifier'], $result['name'], $result['address'], $idAddress, $idCustomer);
                $summary['confirmed']++;

                return true;
            }
            VatNumberCheck::recordResult($number, $row['country_code'], VatNumberCheck::STATUS_INVALID, VatNumberCheck::SOURCE_VIES, $result['requestIdentifier'], '', '', $idAddress, $idCustomer);
            $summary['rejected']++;
            $rejected[] = $number;
        } catch (Exception $e) {
            static::log('Background verification: saving the result for %s failed: %s', 3, $number, $e->getMessage());
            $summary['failed']++;
            static::rotateRow($row);

            return true;
        }

        if (Configuration::get('VATNUMBER_CLEAR_REJECTED')) {
            try {
                $summary['cleared'] += static::clearRejectedNumber($number);
            } catch (Exception $e) {
                static::log('Removing the rejected VAT number %s from customer addresses failed: %s', 3, $number, $e->getMessage());
            }
        }

        return true;
    }

    /**
     * Move an unverified row to the back of the queue after a failed
     * attempt. Valid rows keep their date_upd: it is the audit timestamp of
     * the last confirmation.
     *
     * @param array{id_vatnumber_check:string,vat_number:string,country_code:string,status:string} $row
     *        Table row (all columns; only the ones used are listed).
     *
     * @return void
     * @throws PrestaShopException
     */
    protected static function rotateRow(array $row): void
    {
        if ($row['status'] !== VatNumberCheck::STATUS_UNVERIFIED) {
            return;
        }
        try {
            VatNumberCheck::touchRow((int) $row['id_vatnumber_check']);
        } catch (Exception $e) {
            static::log('Background verification: %s could not be moved to the back of the queue: %s', 3, $row['vat_number'], $e->getMessage());
        }
    }

    /**
     * Log the outcome of a run for the merchant: numbers VIES rejected need
     * follow up (severity 3, so email logging catches them), malformed
     * stored numbers are informational.
     *
     * @param string[] $rejected
     * @param string[] $malformed
     *
     * @return void
     * @throws PrestaShopException
     */
    protected static function logRejections(array $rejected, array $malformed): void
    {
        if ($rejected) {
            static::log('Background verification: VIES rejected VAT number(s) %s. Review the orders of these customers, VAT may have to be re-invoiced.', 3, static::describeNumberList($rejected));
        }
        if ($malformed) {
            static::log('Background verification: %d stored number(s) do not match any EU VAT number format and were marked invalid without asking VIES: %s', 2, count($malformed), static::describeNumberList($malformed));
        }
    }

    /**
     * Country name in the employee's language for a VIES prefix, for
     * messages; the prefix itself when no country matches.
     *
     * @param string $prefix VIES prefix, e.g. 'BE' or 'EL'.
     *
     * @return string
     * @throws PrestaShopException
     */
    protected function countryNameForPrefix(string $prefix): string
    {
        $iso = $prefix === 'XI' ? 'GB' : array_search($prefix, static::getPrefixIntracomVAT(), true);
        $idCountry = is_string($iso) ? (int) Country::getByIso($iso) : 0;
        if ($idCountry) {
            $name = Country::getNameById((int) $this->context->language->id, $idCountry);
            if (is_string($name) && $name !== '') {
                return $name;
            }
        }

        return $prefix;
    }

    /**
     * Comma separated list of at most MAX_REJECTED_IN_LOG numbers, followed
     * by how many were left out, so one log line stays readable.
     *
     * @param string[] $numbers
     *
     * @return string
     */
    protected static function describeNumberList(array $numbers): string
    {
        $shown = array_slice($numbers, 0, static::MAX_REJECTED_IN_LOG);
        $list = implode(', ', $shown);
        if (count($numbers) > count($shown)) {
            $list .= ' '.sprintf(static::translate('and %d more'), count($numbers) - count($shown));
        }

        return $list;
    }

    /**
     * A plain words status line, so a run that had nothing to do does not
     * look broken to whoever reads the JSON.
     *
     * @param array{checked:int,confirmed:int,rejected:int,malformed:int,failed:int,pending:int,vies_down:bool,paused:string[],cleared:int,purged:int,dropped_old:int,queued:int} $summary
     *
     * @return string
     */
    protected static function describeRun(array $summary): string
    {
        if ($summary['vies_down']) {
            return 'VIES was unreachable, the run stopped early; pending numbers are retried next run';
        }
        if ($summary['checked'] === 0 && $summary['malformed'] === 0 && $summary['pending'] === 0) {
            return 'Queue empty, nothing to do';
        }

        $message = sprintf(
            'Checked %d number(s) at VIES: %d confirmed, %d rejected; %d malformed settled locally; %d still pending',
            $summary['checked'],
            $summary['confirmed'],
            $summary['rejected'],
            $summary['malformed'],
            $summary['pending']
        );
        if ($summary['cleared']) {
            $message .= sprintf('; rejected numbers removed from %d address(es)', $summary['cleared']);
        }
        if ($summary['paused']) {
            $message .= '; busy or unavailable this run: '.implode(', ', $summary['paused']);
        }

        return $message;
    }

    /**
     * Remove a number VIES rejected from every live customer address that
     * carries it, so it no longer reaches new invoices or the accounting
     * export. An address that orders already point at is handled the way
     * core handles editing such an address: the old row is kept (soft
     * deleted) for those orders and their invoices, the customer gets a
     * copy without the number, and open carts move to the copy.
     *
     * @param string $normalizedNumber
     *
     * @return int Number of addresses changed.
     * @throws PrestaShopException
     */
    public static function clearRejectedNumber(string $normalizedNumber): int
    {
        $cleared = 0;
        foreach (VatNumberCheck::findAddresses($normalizedNumber, true) as $found) {
            $address = new Address($found['id_address']);
            if (!Validate::isLoadedObject($address) || $address->deleted) {
                continue;
            }
            if ($address->isUsed()) {
                $copy = clone $address;
                $copy->id = null;
                $copy->vat_number = '';
                if (!$copy->add()) {
                    throw new PrestaShopException('Could not create a copy of address '.(int) $address->id.' without VAT number');
                }
                if (!$address->delete()) {
                    throw new PrestaShopException('Could not retire address '.(int) $address->id.' after copying it');
                }
                static::moveOpenCarts((int) $address->id, (int) $copy->id);
                static::log('The rejected VAT number %s was removed from the customer: address %d was replaced by address %d without VAT number; orders keep the old address.', 2, $normalizedNumber, (int) $address->id, (int) $copy->id);
            } else {
                $address->vat_number = '';
                if (!$address->update()) {
                    throw new PrestaShopException('Could not remove the VAT number from address '.(int) $address->id);
                }
                static::log('The rejected VAT number %s was removed from address %d.', 2, $normalizedNumber, (int) $address->id);
            }
            $cleared++;
        }
        if ($cleared) {
            VatNumberCheck::forgetAddressMap();
        }

        return $cleared;
    }

    /**
     * Point carts that did not become an order yet from one address to
     * another, as core does when a customer edits an address in use.
     *
     * @param int $idOldAddress
     * @param int $idNewAddress
     *
     * @return void
     * @throws PrestaShopException
     */
    protected static function moveOpenCarts(int $idOldAddress, int $idNewAddress): void
    {
        $rows = Db::getInstance()->executeS(
            (new DbQuery())
                ->select('c.`id_cart`')
                ->from('cart', 'c')
                ->leftJoin('orders', 'o', 'o.`id_cart` = c.`id_cart`')
                ->where('o.`id_order` IS NULL')
                ->where('c.`id_address_invoice` = '.$idOldAddress.' OR c.`id_address_delivery` = '.$idOldAddress)
        );
        if ($rows === false) {
            throw new PrestaShopException('Failed to find open carts for address '.$idOldAddress.': '.Db::getInstance()->getMsgError());
        }
        foreach ($rows as $row) {
            $cart = new Cart((int) $row['id_cart']);
            $cart->updateAddressId($idOldAddress, $idNewAddress);
        }
    }

    /**
     * VAT facts of one order, for other modules (tborderflags uses it to
     * flag exempt orders whose number is not confirmed).
     *
     * @param Order $order
     *
     * @return array{exempt: bool, vat_number: string, status: string|null}
     *         exempt: no VAT was charged on the order; vat_number: the
     *         normalized number of the invoice address ('' when none);
     *         status: one of the VatNumberCheck::STATUS_* constants, null
     *         when the number was never checked.
     * @throws PrestaShopException
     */
    public static function getOrderVatInfo(Order $order): array
    {
        $exempt = ((float) $order->total_paid_tax_incl - (float) $order->total_paid_tax_excl) <= static::VAT_CHARGED_EPSILON;
        $address = new Address((int) $order->id_address_invoice);
        $raw = Validate::isLoadedObject($address) ? trim((string) $address->vat_number) : '';
        if ($raw === '' || VatNumberCheck::isLegacySentinel($raw)) {
            return ['exempt' => $exempt, 'vat_number' => '', 'status' => null];
        }
        $normalized = VatNumberCheck::normalize($raw);

        return ['exempt' => $exempt, 'vat_number' => $normalized, 'status' => VatNumberCheck::getStatus($normalized)];
    }

    /**
     * Module configuration page.
     *
     * @return string
     * @throws PrestaShopException
     * @throws SmartyException
     */
    public function getContent()
    {
        $saveResult = '';
        $checkResult = '';
        // State changes only via POST, so a crafted link with a leaked
        // admin token cannot flip settings or trigger VIES lookups.
        $isPost = isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST';
        if ($isPost && Tools::isSubmit('SAVE_SETTINGS')) {
            $saveResult = $this->processSaveSettings();
        }
        if ($isPost && Tools::isSubmit('CHECK_VATNUMBER_PROCESS')) {
            $checkResult = $this->processVatNumberCheck();
        }

        return $this->renderTabBar('settings').$saveResult.$this->renderExplanationPanel().$this->renderForm($checkResult).$this->renderStatusPanel();
    }

    /**
     * A request value that must be a string (never an array).
     *
     * @param string $key
     * @param string $default
     *
     * @return string
     */
    protected static function getStringValue(string $key, string $default = ''): string
    {
        $value = Tools::getValue($key, $default);

        return is_string($value) ? $value : $default;
    }

    /**
     * Short introduction at the top of the configuration page; the full
     * explanation is on the how-to tab.
     *
     * @return string
     */
    protected function renderExplanationPanel(): string
    {
        $html = '<div class="panel"><h3><i class="icon icon-info-circle"></i> '.$this->l('How this module works').'</h3>';
        $html .= '<p>'.$this->l('Business customers in another EU country pay no VAT when they provide a valid VAT number (reverse charge). The customer enters the number on their address, the module validates it (first locally, then against VIES, the official EU database), and prices, cart and invoices for that customer switch to 0% VAT.').'</p>';
        $html .= '<p>'.$this->l('Customers from your own country always pay VAT. Spaces and dots in the number are fine, Greek numbers typed with the GR prefix are treated as EL, and Northern Ireland businesses (XI number, GB address) are supported.').'</p>';
        $html .= '</div>';

        return $html;
    }

    /**
     * Tab bar shared by the module's two back office pages: the settings
     * (module configuration) and the how-to page.
     *
     * @param string $active settings|rejected|howto
     *
     * @return string
     * @throws PrestaShopException
     * @throws SmartyException
     */
    public function renderTabBar(string $active): string
    {
        $link = $this->context->link;
        $tabs = [
            'settings' => [
                'label' => $this->l('Settings'),
                'icon' => 'icon-cogs',
                'url' => $link->getAdminLink('AdminModules', true).'&configure='.$this->name.'&module_name='.$this->name,
            ],
            'rejected' => [
                'label' => sprintf($this->l('Rejected numbers (%d)'), VatNumberCheck::countByStatus(VatNumberCheck::STATUS_INVALID)),
                'icon' => 'icon-ban',
                'url' => $link->getAdminLink('AdminVatNumberRejected', true),
            ],
            'howto' => [
                'label' => $this->l('How-to'),
                'icon' => 'icon-book',
                'url' => $link->getAdminLink('AdminVatNumberHowTo', true),
            ],
        ];
        $items = [];
        foreach ($tabs as $key => $tab) {
            $tab['active'] = $key === $active;
            $items[] = $tab;
        }
        $this->context->smarty->assign('vatnumber_tabs', $items);

        return $this->context->smarty->fetch($this->local_path.'views/templates/admin/tabs.tpl');
    }

    /**
     * Save the settings form. Reports the exact keys that failed instead of
     * a generic error, and never skips remaining settings after a failure.
     *
     * @return string Confirmation or error HTML.
     * @throws PrestaShopException
     */
    protected function processSaveSettings(): string
    {
        $verifySince = trim(static::getStringValue('VATNUMBER_VERIFY_SINCE'));
        if ($verifySince !== '' && (!Validate::isDate($verifySince) || !strtotime($verifySince))) {
            return $this->displayError($this->l('The verification start date must be a valid date (YYYY-MM-DD), or empty to verify all numbers.'));
        }

        $ownNumber = VatNumberCheck::normalize(static::getStringValue('VATNUMBER_OWN_NUMBER'));
        if ($ownNumber !== '' && static::checkNumberShape($ownNumber) !== null) {
            return $this->displayError($this->l('Your own VAT number is not a valid EU VAT number. Enter it with the country prefix, or leave it empty.'));
        }

        $idCountry = (int) Tools::getValue('VATNUMBER_COUNTRY');
        if ($idCountry && !Validate::isLoadedObject(new Country($idCountry))) {
            return $this->displayError($this->l('The selected country does not exist.'));
        }

        $mode = static::getStringValue('VATNUMBER_UNAVAILABLE_MODE');
        if (!in_array($mode, [static::MODE_BLOCK, static::MODE_TAX, static::MODE_HOLD], true)) {
            return $this->displayError($this->l('Choose what happens when VIES does not answer right away.'));
        }
        $releaseState = (int) Tools::getValue('VATNUMBER_RELEASE_STATE');
        if ($releaseState && !static::isPaidTargetState($releaseState)) {
            return $this->displayError($this->l('The status after a successful check must be a paid status that is not shipped.'));
        }
        $unpaidFailedState = (int) Tools::getValue('VATNUMBER_UNPAID_FAILED_STATE');
        if ($unpaidFailedState && !static::isUnpaidTargetState($unpaidFailedState)) {
            return $this->displayError($this->l('The status for a rejection before payment must be a status that is neither paid nor shipped.'));
        }

        $previousSince = trim((string) Configuration::get('VATNUMBER_VERIFY_SINCE'));
        $updates = [
            'VATNUMBER_COUNTRY'            => $idCountry,
            'VATNUMBER_CHECKING'           => (int) (bool) Tools::getValue('VATNUMBER_CHECKING'),
            'VATNUMBER_UNAVAILABLE_MODE'   => $mode,
            'VATNUMBER_RELEASE_STATE'      => $releaseState,
            'VATNUMBER_UNPAID_FAILED_STATE' => $unpaidFailedState,
            'VATNUMBER_FAILED_MAIL'        => (int) (bool) Tools::getValue('VATNUMBER_FAILED_MAIL'),
            'VATNUMBER_CHECK_DOMESTIC'     => (int) (bool) Tools::getValue('VATNUMBER_CHECK_DOMESTIC'),
            'VATNUMBER_CLEAR_REJECTED'     => (int) (bool) Tools::getValue('VATNUMBER_CLEAR_REJECTED'),
            'VATNUMBER_OWN_NUMBER'         => $ownNumber,
            'VATNUMBER_VERIFY_SINCE'       => $verifySince,
        ];
        $failed = [];
        foreach ($updates as $key => $value) {
            if (!Configuration::updateValue($key, $value)) {
                $failed[] = $key;
            }
        }
        if ($failed) {
            return $this->displayError(sprintf($this->l('Failed to update setting(s): %s'), implode(', ', $failed)));
        }

        // Apply a new start date right away, so the merchant sees its effect
        // instead of waiting for the next cron run. A failure here must not
        // hide that the settings themselves were saved.
        if ($verifySince !== '' && $verifySince !== $previousSince) {
            try {
                $dropped = VatNumberCheck::removeInactiveUnverified(VatNumberCheck::getAddressNumbers($verifySince, true));
                $pending = VatNumberCheck::countPending();

                return $this->displayConfirmation(sprintf(
                    $this->l('Settings updated. %d queued number(s) fell outside the verification start date and were removed; %d remain pending.'),
                    $dropped,
                    $pending
                ));
            } catch (Exception $e) {
                static::log('Applying the verification start date failed: %s', 3, $e->getMessage());

                return $this->displayConfirmation($this->l('Settings updated. The start date will be applied on the next scheduled run.'));
            }
        }

        return $this->displayConfirmation($this->l('Settings updated successfully.'));
    }

    /**
     * Status panel below the settings: how many numbers still await
     * verification, whether the cron actually runs, and the cron URL.
     *
     * @return string
     * @throws PrestaShopException
     */
    protected function renderStatusPanel(): string
    {
        $pending = VatNumberCheck::countPending();
        $lastRun = (int) static::getGlobal('VATNUMBER_CRON_LAST_RUN');
        $token = (string) static::getGlobal('VATNUMBER_CRON_TOKEN');
        $cronUrl = $this->context->link->getModuleLink($this->name, 'cron', ['token' => $token]);

        $html = '<div class="panel"><h3><i class="icon icon-time"></i> '.$this->l('Background verification').'</h3>';
        if ($pending) {
            $html .= '<div class="alert alert-warning">'.sprintf($this->l('%d VAT number(s) are awaiting VIES verification.'), $pending).'</div>';
        } else {
            $html .= '<div class="alert alert-success">'.$this->l('No VAT numbers are awaiting verification.').'</div>';
        }
        if ((time() - $lastRun) > static::CRON_STALE_HOURS * 3600) {
            $html .= '<div class="alert alert-danger">'.sprintf($this->l('The verification task has not run in the last %d hours. New numbers stay unverified and confirmed numbers are not re-checked until it runs. Set up the URL below as a scheduled task.'), static::CRON_STALE_HOURS).'</div>';
        } else {
            $html .= '<p>'.sprintf($this->l('Last verification run: %s'), Tools::safeOutput(date('Y-m-d H:i:s', $lastRun))).'</p>';
        }
        $summary = json_decode((string) static::getGlobal('VATNUMBER_CRON_LAST_SUMMARY'), true);
        if (is_array($summary) && isset($summary['checked'], $summary['confirmed'], $summary['rejected'], $summary['malformed'], $summary['pending'])) {
            $html .= '<p>'.sprintf(
                $this->l('Result of that run: %1$d checked at VIES, %2$d confirmed, %3$d rejected, %4$d with an impossible format; %5$d still waiting.'),
                (int) $summary['checked'],
                (int) $summary['confirmed'],
                (int) $summary['rejected'],
                (int) $summary['malformed'],
                (int) $summary['pending']
            ).'</p>';
            if (!empty($summary['vies_down'])) {
                $html .= '<p>'.$this->l('VIES could not be reached during that run; the remaining numbers are checked in the next run.').'</p>';
            }
        }
        if (static::getMode() === static::MODE_HOLD) {
            $html .= '<div class="alert alert-info">'.sprintf($this->l('Exempt and hold is on: orders placed without VAT wait in the status "Awaiting VAT number check" until VIES has confirmed the number. Orders waiting now: %d.'), VatNumberOrderHold::countHeld()).'</div>';
        }
        if ($token === '') {
            $html .= '<div class="alert alert-danger">'.$this->l('No cron token is stored; the cron URL would be refused. Reset the module to generate one.').'</div>';
        }
        $verifySince = static::getVerifySince();
        if ($verifySince !== null) {
            $html .= '<p>'.sprintf($this->l('Verification start date active: queued numbers of customers inactive since %s are dropped automatically.'), Tools::safeOutput($verifySince)).'</p>';
        }
        $html .= '<p>'.$this->l('To verify pending numbers and re-check old ones automatically, call this URL from a scheduled task (for example every hour, via the cronjobs module or your server\'s crontab):').'</p>';
        $html .= '<p><code>'.Tools::safeOutput($cronUrl).'</code></p>';
        $html .= '<p>'.sprintf($this->l('Each run checks %d numbers. To drain a large queue faster, append &limit=%d to the URL (the maximum per run).'), static::CRON_BATCH_SIZE, static::CRON_MAX_BATCH_SIZE).'</p>';
        $html .= '</div>';

        return $html;
    }

    /**
     * Shared on/off values block for switch inputs. The admin form template
     * renders its own Yes/No labels.
     *
     * @return array<int, array{id: string, value: int}>
     */
    protected function getSwitchValues(): array
    {
        return [
            ['id' => 'active_on', 'value' => 1],
            ['id' => 'active_off', 'value' => 0],
        ];
    }

    /**
     * Order statuses for the hold settings: paid ones for the release, not
     * paid ones for rejections before payment (see isPaidTargetState() and
     * isUnpaidTargetState()), never shipped ones and never the module's own.
     *
     * @param bool $paid
     * @param string $firstLabel Label of the "no status change" choice (value 0).
     *
     * @return array<int, array{id: int, name: string}>
     * @throws PrestaShopException
     */
    protected function getOrderStateOptions(bool $paid, string $firstLabel): array
    {
        $own = [(int) static::getGlobal('VATNUMBER_OS_HOLD'), (int) static::getGlobal('VATNUMBER_OS_FAILED')];
        $options = [['id' => 0, 'name' => $firstLabel]];
        foreach (OrderState::getOrderStates((int) $this->context->language->id) as $state) {
            $idState = (int) $state['id_order_state'];
            if (in_array($idState, $own, true) || !empty($state['shipped']) || (bool) $state['paid'] !== $paid) {
                continue;
            }
            $options[] = ['id' => $idState, 'name' => (string) $state['name']];
        }

        return $options;
    }

    /**
     * Settings form definition.
     *
     * @return array<string, mixed>
     * @throws PrestaShopException
     */
    protected function getSettingsForm(): array
    {
        $countries = Country::getCountries($this->context->language->id);
        $countriesFmt = [
            0 => [
                'id' => 0,
                'name' => $this->l('-- Choose a country --')
            ],
        ];
        foreach ($countries as $country) {
            $countriesFmt[] = [
                'id'    => $country['id_country'],
                'name'  => $country['name'],
            ];
        }

        return [
            'form' => [
                'id_form' => 'vatnumber_settings_form',
                'legend' => [
                    'title' => $this->l('Settings'),
                    'icon'  => 'icon-cogs'
                ],
                'input' => [
                    [
                        'type'      => 'select',
                        'label'     => $this->l('Always add VAT for customers from:'),
                        'desc'      => $this->l('In EU legislation, this should be the country where the business is located, usually your own country.'),
                        'name'      => 'VATNUMBER_COUNTRY',
                        'hint'      => $this->l('Customers with an address in this country always pay VAT, even with a valid VAT number. Choose the country where your business is registered.'),
                        'required'  => false,
                        'default_value' => (int) $this->context->country->id,
                        'options'   => [
                            'query'     => $countriesFmt,
                            'id'        => 'id',
                            'name'      => 'name',
                        ],
                    ],
                    [
                        'type'      => 'switch',
                        'label'     => $this->l('Check VAT number automatically'),
                        'name'      => 'VATNUMBER_CHECKING',
                        'hint'      => $this->l('Asks VIES, the EU database, whether a VAT number really exists. Keep this on; switch it off only while testing.'),
                        'is_bool'   => true,
                        'desc'      => $this->l('This uses VIES, the official web service of the European Community. Confirmed numbers are cached locally, so repeated checks need no network access. What happens during a VIES outage is set below. Outages and rejections are logged; if you also want to receive email on such events, set \'Minimum severity level\' in Advanced Parameters -> Logs to 3 or lower.'),
                        'values'    => $this->getSwitchValues(),
                    ],
                    [
                        'type'      => 'select',
                        'label'     => $this->l('When VIES does not answer right away'),
                        'name'      => 'VATNUMBER_UNAVAILABLE_MODE',
                        'hint'      => $this->l('Decides what a customer gets when VIES is down or busy at the moment the VAT number is saved. Block is the safest: every order without VAT then has a number VIES confirmed.'),
                        'desc'      => $this->l('Block: the number cannot be saved until VIES answers; the customer can try again later or order with VAT. Charge VAT: the number is saved, the customer pays VAT until VIES confirms it, refund it afterwards if you like. Exempt and hold: the customer pays no VAT; once paid, the order waits in the status "Awaiting VAT number check" until VIES confirms the number. Numbers that VIES rejected never get the exemption.'),
                        'options'   => [
                            'query' => [
                                ['id' => static::MODE_BLOCK, 'name' => $this->l('Block: refuse the number until VIES answers')],
                                ['id' => static::MODE_TAX, 'name' => $this->l('Charge VAT until VIES has confirmed the number')],
                                ['id' => static::MODE_HOLD, 'name' => $this->l('Exempt right away and hold the paid order until VIES has confirmed the number')],
                            ],
                            'id'    => 'id',
                            'name'  => 'name',
                        ],
                    ],
                    [
                        'type'      => 'select',
                        'label'     => $this->l('Status after a successful check'),
                        'name'      => 'VATNUMBER_RELEASE_STATE',
                        'hint'      => $this->l('Only for "Exempt and hold": the status a held order gets once VIES has confirmed its number.'),
                        'options'   => [
                            'query' => $this->getOrderStateOptions(true, $this->l('Back to the paid status the order came from')),
                            'id'    => 'id',
                            'name'  => 'name',
                        ],
                    ],
                    [
                        'type'      => 'select',
                        'label'     => $this->l('Rejected before payment'),
                        'name'      => 'VATNUMBER_UNPAID_FAILED_STATE',
                        'hint'      => $this->l('Only for "Exempt and hold": what happens to an order that is not paid yet (for example awaiting a bank transfer) when VIES rejects its number. Paid orders always go to "VAT number check failed".'),
                        'options'   => [
                            'query' => $this->getOrderStateOptions(false, $this->l('Keep the current status')),
                            'id'    => 'id',
                            'name'  => 'name',
                        ],
                    ],
                    [
                        'type'      => 'switch',
                        'label'     => $this->l('Mail the shop about rejected orders'),
                        'name'      => 'VATNUMBER_FAILED_MAIL',
                        'hint'      => $this->l('Only for "Exempt and hold": sends a mail to the shop e-mail address when VIES rejects the number of an order that was placed without VAT.'),
                        'is_bool'   => true,
                        'values'    => $this->getSwitchValues(),
                    ],
                    [
                        'type'      => 'switch',
                        'label'     => $this->l('Also check numbers from your own country'),
                        'name'      => 'VATNUMBER_CHECK_DOMESTIC',
                        'hint'      => $this->l('Customers from your own country always pay VAT, so normally their number is only checked for its format. Turn this on to have VIES confirm those numbers too, so a non-existing number cannot be saved.'),
                        'is_bool'   => true,
                        'desc'      => $this->l('Useful when VAT numbers are passed on to your accounting or another system that refuses unknown numbers. The scheduled task verifies stored domestic numbers in any case.'),
                        'values'    => $this->getSwitchValues(),
                    ],
                    [
                        'type'      => 'switch',
                        'label'     => $this->l('Remove rejected numbers from addresses'),
                        'name'      => 'VATNUMBER_CLEAR_REJECTED',
                        'hint'      => $this->l('When VIES rejects a VAT number, it is removed from the customer addresses that carry it, so it no longer reaches invoices and your accounting. Every removal is written to the shop log.'),
                        'is_bool'   => true,
                        'desc'      => $this->l('Applies to rejections by the scheduled task and by the manual check below. Orders already placed keep their address as it was: an address used in orders is replaced by a copy without the number, the old one stays attached to those orders.'),
                        'values'    => $this->getSwitchValues(),
                    ],
                    [
                        'type'      => 'text',
                        'label'     => $this->l('Your own VAT number'),
                        'name'      => 'VATNUMBER_OWN_NUMBER',
                        'hint'      => $this->l('The VAT number of your shop with country code. Fill it in to receive a consultation ID from VIES as proof of every check.'),
                        'desc'      => $this->l('The VAT number of this shop, including country prefix. When set, it is sent along with every VIES check and VIES then returns a consultation ID: the formal proof of the check that tax authorities ask for. Leave empty to check without proof IDs.'),
                    ],
                    [
                        'type'      => 'date',
                        'label'     => $this->l('Only verify numbers used since'),
                        'name'      => 'VATNUMBER_VERIFY_SINCE',
                        'hint'      => $this->l('Numbers of customers without an order or address change since this date are not verified. Use it after an upgrade to skip years of old addresses.'),
                        'desc'      => $this->l('Date in YYYY-MM-DD format, or empty to verify everything. Queued numbers of customers with no address change and no order since this date are dropped from the verification queue, immediately when you save and again on every scheduled run. Useful after upgrading a shop with years of old addresses. Dropped numbers are simply checked live again if such a customer ever returns.'),
                    ],
                ],
                'submit' => [
                    'title' => $this->l('Save'),
                    'name' => 'SAVE_SETTINGS'
                ],
            ],
        ];
    }

    /**
     * Manual check tool form definition.
     *
     * @param string $checkResultHtml Result of a check just performed.
     *
     * @return array<string, mixed>
     */
    protected function getManualCheckForm(string $checkResultHtml): array
    {
        return [
            'form' => [
                'id_form' => 'vatnumber_check_form',
                'legend' => [
                    'title' => $this->l('VAT number validation'),
                    'icon'  => 'icon-check'
                ],
                'input' => [
                    [
                        'type'      => 'text',
                        'label'     => $this->l('VAT number'),
                        'name'      => 'CHECK_VATNUMBER',
                        'hint'      => $this->l('Type a VAT number with country code to check it at VIES right now. The result counts immediately for every customer who uses this number.'),
                        'desc'      => $this->l('Use this to verify a customer\'s VAT number by hand: for example after a log entry says VIES rejected a number, before you refund or re-invoice VAT, or when a customer claims their number is valid after all. The result is stored in the local cache, so a number confirmed here immediately counts as verified for that customer in the shop.')
                            .'<br/>'
                            .sprintf($this->l('Enter the full number including the two letter country prefix, for example %s. Spaces, dots and dashes are fine. Use EL or GR for Greece and XI for Northern Ireland.'), 'NL822090313B01')
                            .$checkResultHtml,
                    ]
                ],
                'submit' => [
                    'title' => $this->l('Check'),
                    'name' => 'CHECK_VATNUMBER_PROCESS'
                ],
            ],
        ];
    }

    /**
     * Render the settings form and the manual check form.
     *
     * @param string $checkResultHtml Result of a manual check just performed.
     *
     * @return string
     * @throws PrestaShopException
     * @throws SmartyException
     */
    public function renderForm(string $checkResultHtml = ''): string
    {
        /** @var AdminController $controller */
        $controller = $this->context->controller;
        $helper = new HelperForm();
        $helper->module = $this;
        $helper->show_toolbar = false;
        $helper->table = $this->table;
        $lang = new Language((int) Configuration::get('PS_LANG_DEFAULT'));
        $helper->default_form_language = $lang->id;
        $helper->allow_employee_form_lang = (bool) Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG');

        $helper->identifier = $this->identifier;
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false).'&configure='.$this->name.'&tab_module='.$this->tab.'&module_name='.$this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->tpl_vars = [
            'fields_value'  => $this->getConfigFieldsValues(),
            'languages'     => $controller->getLanguages(),
            'id_language'   => $this->context->language->id
        ];

        return (
            $helper->generateForm([$this->getSettingsForm()]) .
            $helper->generateForm([$this->getManualCheckForm($checkResultHtml)])
        );
    }

    /**
     * Current values for the settings and manual check forms; a submitted
     * value wins over the stored one.
     *
     * @return array<string, int|string>
     * @throws PrestaShopException
     */
    public function getConfigFieldsValues(): array
    {
        return [
            'VATNUMBER_COUNTRY' => (int) Tools::getValue('VATNUMBER_COUNTRY', Configuration::get('VATNUMBER_COUNTRY')),
            'VATNUMBER_CHECKING' => (int) Tools::getValue('VATNUMBER_CHECKING', Configuration::get('VATNUMBER_CHECKING')),
            'VATNUMBER_UNAVAILABLE_MODE' => static::getStringValue('VATNUMBER_UNAVAILABLE_MODE', static::getMode()),
            'VATNUMBER_RELEASE_STATE' => (int) Tools::getValue('VATNUMBER_RELEASE_STATE', Configuration::get('VATNUMBER_RELEASE_STATE')),
            'VATNUMBER_UNPAID_FAILED_STATE' => (int) Tools::getValue('VATNUMBER_UNPAID_FAILED_STATE', Configuration::get('VATNUMBER_UNPAID_FAILED_STATE')),
            'VATNUMBER_FAILED_MAIL' => (int) Tools::getValue('VATNUMBER_FAILED_MAIL', Configuration::get('VATNUMBER_FAILED_MAIL')),
            'VATNUMBER_CHECK_DOMESTIC' => (int) Tools::getValue('VATNUMBER_CHECK_DOMESTIC', Configuration::get('VATNUMBER_CHECK_DOMESTIC')),
            'VATNUMBER_CLEAR_REJECTED' => (int) Tools::getValue('VATNUMBER_CLEAR_REJECTED', Configuration::get('VATNUMBER_CLEAR_REJECTED')),
            'VATNUMBER_OWN_NUMBER' => static::getStringValue('VATNUMBER_OWN_NUMBER', (string) Configuration::get('VATNUMBER_OWN_NUMBER')),
            'VATNUMBER_VERIFY_SINCE' => static::getStringValue('VATNUMBER_VERIFY_SINCE', (string) Configuration::get('VATNUMBER_VERIFY_SINCE')),
            'CHECK_VATNUMBER' => static::getStringValue('CHECK_VATNUMBER', ''),
        ];
    }

    /**
     * Assign template vars related to VAT number. Called by core from the
     * address, authentication and one page checkout controllers.
     *
     * vat_display: 0 = module inactive, 1 = not applicable for the current
     * country, 2 = applicable. Themes decide what to do with it; the
     * bundled theme drives field visibility through vatnumber_ajax_call
     * and ajax.php instead.
     *
     * @param Context $context
     *
     * @return void
     * @throws PrestaShopException
     */
    public static function assignTemplateVars(Context $context)
    {
        $vatDisplay = 0;
        if (Configuration::get('VATNUMBER_MANAGEMENT')) {
            $vatDisplay = static::isApplicable((int) Tools::getCountry()) ? 2 : 1;
        }

        $context->smarty->assign([
            'vatnumber_ajax_call' => true,
            'vat_display'         => $vatDisplay,
        ]);
    }

    /**
     * Run the manual check from the module configuration page and build the
     * result HTML.
     *
     * @return string
     * @throws PrestaShopException
     */
    protected function processVatNumberCheck(): string
    {
        $result = $this->checkNumberNow(VatNumberCheck::normalize(static::getStringValue('CHECK_VATNUMBER')));
        $message = $result['message'];
        switch ($result['state']) {
            case 'valid':
                $ret = '<div class="alert alert-success">'.$message.'</div>';
                $ret .= '<div class="well">';
                $ret .= '<b>'.$this->l('Trader name').':</b>&nbsp;'.Tools::safeOutput($result['trader_name']).'<br/>';
                $ret .= '<b>'.$this->l('Trader address').':</b>&nbsp;'.Tools::safeOutput($result['trader_address']).'<br/>';
                if ($result['note'] !== '') {
                    $ret .= '<i>'.$result['note'].'</i><br/>';
                }
                $ret .= '<b>'.$this->l('VIES consultation ID').':</b>&nbsp;'.Tools::safeOutput($result['request_id'] !== '' ? $result['request_id'] : $this->l('none - set your own VAT number in the settings to receive consultation IDs'));
                $ret .= '</div>';

                return $ret;
            case 'invalid':
                $ret = '<div class="alert alert-warning">'.$message.'</div>';
                if ($result['cleared']) {
                    $ret .= '<div class="alert alert-info">'.sprintf($this->l('The number was removed from %d customer address(es), see the shop log.'), $result['cleared']).'</div>';
                }

                return $ret;
            case 'unavailable':
                $ret = '<div class="alert alert-warning">'.$message.'</div>';
                if ($result['note'] !== '') {
                    $ret .= '<div class="alert alert-info">'.$result['note'].'</div>';
                }

                return $ret;
            default:
                return '<div class="alert alert-danger">'.$message.'</div>';
        }
    }

    /**
     * Check the VAT number of an order's invoice address at VIES right now,
     * for the popup on the order page. The number is read from the order,
     * never taken from the request. When the answer settles a held order
     * (released or failed), the popup says so and the page reloads on close,
     * so the status history is never stale.
     *
     * @param int $idOrder
     *
     * @return array{state: string, message: string, trader_name: string, trader_address: string, request_id: string, note: string, cleared: int, badge: array{class: string, label: string}, order_state_changed: bool, order_note: string}
     * @throws PrestaShopException
     */
    public function checkOrderNumberNow(int $idOrder): array
    {
        $order = new Order($idOrder);
        $stateBefore = (int) $order->current_state;
        $info = static::getOrderVatInfo($order);
        if ($info['vat_number'] === '') {
            $result = $this->checkResult('error', $this->l('This order has no VAT number to check.'));
        } else {
            $result = $this->checkNumberNow($info['vat_number']);
        }
        $result['badge'] = static::badgeFor($info['vat_number'] === '' ? null : VatNumberCheck::getStatus($info['vat_number']));
        // ObjectModel::update() clears the object cache, so a fresh load
        // sees a status that resolveHolds() wrote during the check.
        $result['order_state_changed'] = (int) (new Order($idOrder))->current_state !== $stateBefore;
        $result['order_note'] = $result['order_state_changed']
            ? $this->l('This check changed the status of this order. The page reloads when you close this window.')
            : '';

        return $result;
    }

    /**
     * Ask VIES about one number now and store the answer, like a check on
     * address save would. Shared by the manual check on the configuration
     * page and the popup on the order page.
     *
     * Messages are translated and HTML escaped; trader name, address and
     * request id are raw values the caller escapes.
     *
     * @param string $normalized Normalized number including prefix.
     *
     * @return array{state: string, message: string, trader_name: string, trader_address: string, request_id: string, note: string, cleared: int}
     *         state: valid, invalid, unavailable (VIES busy or down), error
     *         (impossible format or failure).
     * @throws PrestaShopException
     */
    public function checkNumberNow(string $normalized): array
    {
        $shapeError = static::checkNumberShape($normalized);
        if ($shapeError !== null) {
            return $this->checkResult('error', $shapeError);
        }
        $prefix = substr($normalized, 0, 2);
        try {
            $res = VatNumberViesClient::checkVat($prefix, substr($normalized, 2), static::getRequester());
            $linked = VatNumberCheck::findPrimaryAddress($normalized);
            $idAddress = $linked ? $linked['id_address'] : 0;
            $idCustomer = $linked ? $linked['id_customer'] : 0;
            if ($res['valid']) {
                VatNumberCheck::recordResult($normalized, $prefix, VatNumberCheck::STATUS_VALID, VatNumberCheck::SOURCE_VIES, $res['requestIdentifier'], $res['name'], $res['address'], $idAddress, $idCustomer);
                $result = $this->checkResult('valid', sprintf($this->l('%s is a valid VAT number'), $normalized));
                $result['trader_name'] = $res['name'];
                $result['trader_address'] = $res['address'];
                $result['request_id'] = $res['requestIdentifier'];
                if ($res['name'] === '' && $res['address'] === '') {
                    $result['note'] = $this->l('Some countries (for example Germany) do not disclose trader name and address through VIES. The number is valid all the same.');
                }

                return $result;
            }
            VatNumberCheck::recordResult($normalized, $prefix, VatNumberCheck::STATUS_INVALID, VatNumberCheck::SOURCE_VIES, $res['requestIdentifier'], '', '', $idAddress, $idCustomer);
            $result = $this->checkResult('invalid', sprintf($this->l('%s is NOT a valid VAT number'), $normalized));
            if (Configuration::get('VATNUMBER_CLEAR_REJECTED')) {
                $result['cleared'] = static::clearRejectedNumber($normalized);
            }

            return $result;
        } catch (VatNumberViesUnavailableException $e) {
            $country = Tools::safeOutput($this->countryNameForPrefix($prefix));
            if ($e->isBusy()) {
                $message = $e->isMemberStateProblem()
                    ? sprintf($this->l('The VAT database of %s is busy right now (too many requests at the same time). Wait a minute and try again.'), $country)
                    : $this->l('VIES is busy right now (too many requests at the same time). Wait a minute and try again.');
            } elseif ($e->isMemberStateProblem()) {
                $message = sprintf($this->l('The VAT database of %s is temporarily unavailable. Try again later.'), $country);
            } else {
                $message = sprintf($this->l('VIES could not be reached (%s). Try again later.'), Tools::safeOutput($e->getMessage()));
            }
            $result = $this->checkResult('unavailable', $message);
            $result['note'] = $this->queueAfterOutage($normalized, $prefix);

            return $result;
        } catch (Exception $e) {
            static::log('The manual check of %s failed: %s', 3, $normalized, $e->getMessage());

            return $this->checkResult('error', sprintf($this->l('VAT number check failed: %s'), Tools::safeOutput($e->getMessage())));
        }
    }

    /**
     * After VIES could not answer a manual check, tell the employee what
     * happens next. A number that was never checked goes into the
     * verification queue, so the scheduled task asks VIES again by itself
     * (the same row the task would create from the address on its next run).
     * A number that already has a status keeps it: an outage says nothing
     * about the number.
     *
     * @param string $normalized Normalized number including prefix.
     * @param string $prefix VIES country code.
     *
     * @return string Translated, HTML escaped note.
     * @throws PrestaShopException
     */
    protected function queueAfterOutage(string $normalized, string $prefix): string
    {
        $status = VatNumberCheck::getStatus($normalized);
        if ($status === null) {
            $linked = VatNumberCheck::findPrimaryAddress($normalized);
            VatNumberCheck::recordResult(
                $normalized,
                $prefix,
                VatNumberCheck::STATUS_UNVERIFIED,
                VatNumberCheck::SOURCE_FORMAT,
                '',
                '',
                '',
                $linked ? (int) $linked['id_address'] : 0,
                $linked ? (int) $linked['id_customer'] : 0
            );
            $status = VatNumberCheck::STATUS_UNVERIFIED;
        }
        if ($status === VatNumberCheck::STATUS_UNVERIFIED) {
            return $this->l('You do not need to try again yourself: the number is waiting for verification and the scheduled task checks it automatically as soon as VIES answers again.');
        }

        return $this->l('The number keeps the status it already had; this outage changes nothing about it.');
    }

    /**
     * Empty result of checkNumberNow() with a state and message.
     *
     * @param string $state
     * @param string $message Translated, HTML escaped.
     *
     * @return array{state: string, message: string, trader_name: string, trader_address: string, request_id: string, note: string, cleared: int}
     */
    protected function checkResult(string $state, string $message): array
    {
        return [
            'state'          => $state,
            'message'        => $message,
            'trader_name'    => '',
            'trader_address' => '',
            'request_id'     => '',
            'note'           => '',
            'cleared'        => 0,
        ];
    }
}
