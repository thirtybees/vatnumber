<?php
/**
 * Copyright (C) 2017-2026 thirty bees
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
 * @copyright 2017-2026 thirty bees
 * @license   Academic Free License (AFL 3.0)
 */

if (!defined('_TB_VERSION_')) {
    exit;
}

/**
 * v2.7.17: one setting decides what happens when VIES does not answer.
 *
 * The switch "Exempt only after successful check" is replaced by the
 * setting "When VIES does not answer right away" (block / charge VAT /
 * exempt and hold). Every shop starts on "block": a VAT number is only
 * accepted once VIES confirmed it, the classic behaviour, so the meaning of
 * an exempt order does not change behind the merchant's back. The hold mode
 * gets its table, its two order statuses and the hooks that move orders.
 *
 * @param VatNumber $module
 *
 * @return bool
 * @throws PrestaShopException
 */
function upgrade_module_2_7_17(VatNumber $module): bool
{
    $result = $module->executeSqlScript('install');
    $result = $module->registerHook('actionValidateOrder') && $result;
    $result = $module->registerHook('actionOrderHistoryAddAfter') && $result;
    $result = $module->installOrderStates() && $result;
    $result = Configuration::updateValue('VATNUMBER_UNAVAILABLE_MODE', VatNumber::MODE_BLOCK) && $result;
    foreach (['VATNUMBER_RELEASE_STATE' => 0, 'VATNUMBER_UNPAID_FAILED_STATE' => 0, 'VATNUMBER_FAILED_MAIL' => 1] as $key => $default) {
        if (Configuration::get($key) === false) {
            $result = Configuration::updateValue($key, $default) && $result;
        }
    }
    $result = Configuration::deleteByName('VATNUMBER_REQUIRE_VALIDATION') && $result;

    return (bool) $result;
}
