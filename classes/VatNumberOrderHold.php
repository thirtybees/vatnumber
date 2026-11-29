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
 * Orders that were placed without VAT while their VAT number was not yet
 * confirmed by VIES (setting "exempt and hold the order"). One row per
 * order; the row remembers the paid status the order had when it was put
 * on hold, so it can return there once the number is confirmed.
 *
 * Life cycle of the state column:
 *   waiting  - placed, not paid yet, number not confirmed
 *   held     - paid and moved to the "awaiting VAT check" status
 *   released - number confirmed, order continued
 *   failed   - number rejected
 *   closed   - an employee moved the order on by hand
 */
class VatNumberOrderHold
{
    const TABLE = 'vatnumber_order_hold';

    const STATE_WAITING = 'waiting';
    const STATE_HELD = 'held';
    const STATE_RELEASED = 'released';
    const STATE_FAILED = 'failed';
    const STATE_CLOSED = 'closed';

    /**
     * Start watching an order.
     *
     * @param int $idOrder
     * @param string $normalizedNumber
     *
     * @return void
     * @throws PrestaShopException
     */
    public static function create(int $idOrder, string $normalizedNumber): void
    {
        $now = date('Y-m-d H:i:s');
        $saved = Db::getInstance()->insert(static::TABLE, [
            'id_order'            => $idOrder,
            'vat_number'          => pSQL($normalizedNumber),
            'state'               => static::STATE_WAITING,
            'id_order_state_paid' => 0,
            'date_add'            => $now,
            'date_upd'            => $now,
        ], false, true, Db::INSERT_IGNORE);
        if (!$saved) {
            throw new PrestaShopException('Failed to store the VAT hold of order '.$idOrder.': '.Db::getInstance()->getMsgError());
        }
    }

    /**
     * The hold row of an order, or null when the order is not watched.
     *
     * @param int $idOrder
     *
     * @return array{id_order: int, vat_number: string, state: string, id_order_state_paid: int}|null
     * @throws PrestaShopException
     */
    public static function find(int $idOrder): ?array
    {
        $row = Db::getInstance()->getRow(
            (new DbQuery())
                ->select('`id_order`, `vat_number`, `state`, `id_order_state_paid`')
                ->from(static::TABLE)
                ->where('`id_order` = '.$idOrder)
        );
        if ($row === false) {
            $error = Db::getInstance()->getMsgError();
            if ($error !== '') {
                throw new PrestaShopException('Failed to read the VAT hold of order '.$idOrder.': '.$error);
            }

            return null;
        }

        return [
            'id_order'            => (int) $row['id_order'],
            'vat_number'          => (string) $row['vat_number'],
            'state'               => (string) $row['state'],
            'id_order_state_paid' => (int) $row['id_order_state_paid'],
        ];
    }

    /**
     * Open holds (waiting or held) for a number.
     *
     * @param string $normalizedNumber
     *
     * @return int[] Order ids.
     * @throws PrestaShopException
     */
    public static function findOpenOrders(string $normalizedNumber): array
    {
        $rows = Db::getInstance()->executeS(
            (new DbQuery())
                ->select('`id_order`')
                ->from(static::TABLE)
                ->where('`vat_number` = \''.pSQL($normalizedNumber).'\'')
                ->where('`state` IN (\''.static::STATE_WAITING.'\', \''.static::STATE_HELD.'\')')
        );
        if ($rows === false) {
            throw new PrestaShopException('Failed to read the VAT holds of '.$normalizedNumber.': '.Db::getInstance()->getMsgError());
        }

        return array_map(function (array $row): int {
            return (int) $row['id_order'];
        }, $rows);
    }

    /**
     * Number of orders currently held in the "awaiting VAT check" status.
     *
     * @return int
     * @throws PrestaShopException
     */
    public static function countHeld(): int
    {
        $count = Db::getInstance()->getValue(
            (new DbQuery())
                ->select('COUNT(*)')
                ->from(static::TABLE)
                ->where('`state` = \''.static::STATE_HELD.'\'')
        );
        if ($count === false) {
            throw new PrestaShopException('Failed to count held orders: '.Db::getInstance()->getMsgError());
        }

        return (int) $count;
    }

    /**
     * Move a hold to another state.
     *
     * @param int $idOrder
     * @param string $state One of the STATE_* constants.
     * @param int|null $idPaidState Paid status to remember, null to keep the stored one.
     *
     * @return void
     * @throws PrestaShopException
     */
    public static function setState(int $idOrder, string $state, ?int $idPaidState = null): void
    {
        $data = ['state' => pSQL($state), 'date_upd' => date('Y-m-d H:i:s')];
        if ($idPaidState !== null) {
            $data['id_order_state_paid'] = $idPaidState;
        }
        if (!Db::getInstance()->update(static::TABLE, $data, '`id_order` = '.$idOrder)) {
            throw new PrestaShopException('Failed to update the VAT hold of order '.$idOrder.': '.Db::getInstance()->getMsgError());
        }
    }
}
