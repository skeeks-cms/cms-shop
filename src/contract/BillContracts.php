<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\shop\contract;

use skeeks\cms\models\CmsDeal;
use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\shop\models\ShopDocument;
use yii\helpers\ArrayHelper;

/**
 * Договоры счёта и документа. Своей ссылки на договор у счёта нет: договор строки —
 * это договор её услуги (`ShopBillItem.cms_deal_id`), а у строки без услуги — договор
 * единственной услуги счёта (так же делит оплату PaymentAllocator::dealShares());
 * если услуг несколько, но договор у них один и тот же — он.
 *
 * Основанием («Договор №… от …» в счёте, акте, УПД, накладной и XML) печатается
 * только договор, который действует и подтверждённо подписан ({@see isBasis()}).
 * Счёт без такого договора печатается как раньше.
 *
 * Колонка `cms_deal.cms_contract_id` и модель договора появились в skeeks/cms
 * позже этого кода: со старым ядром служба отвечает «договоров нет».
 */
class BillContracts
{
    const KIND_NONE = 'none';
    /** У всех строк счёта один и тот же договор-основание. */
    const KIND_ONE = 'one';
    /** Договоров несколько либо договор есть не у всех строк: основание — перечень. */
    const KIND_MANY = 'many';

    const CONTRACT_CLASS = '\skeeks\cms\models\CmsContract';
    const BASE_NAME = 'Договор';

    /**
     * Строки счёта с услугой и договором.
     *
     * @param ShopBill $bill
     * @return array[] item (ShopBillItem|null — у счёта без строк), deal (CmsDeal|null),
     *                 contract (договор услуги в любом состоянии|null), basis (он же, если годится основанием|null)
     */
    public static function rows(ShopBill $bill)
    {
        // Только услуги клиента счёта: услуга другого клиента (привязанная к счёту или
        // названная строкой) договора строке не даёт — иначе счёт одной компании получил
        // бы основанием договор другой.
        $deals = [];
        foreach ((array)$bill->deals as $one) {
            if (static::dealOfClient($one, $bill)) {
                $deals[$one->id] = $one;
            }
        }
        $single = count($deals) == 1 ? reset($deals) : null;
        // Строка без услуги: договор единственной услуги счёта либо общий договор всех его услуг.
        $common = array_unique(array_map([static::class, 'contractId'], array_values($deals)));
        $common = count($common) == 1 ? (int)reset($common) : 0;

        $rows = [];
        foreach ((array)$bill->billItems as $item) {
            $deal = null;
            // Строка названа услугой другого клиента: у неё нет ни услуги, ни договора.
            $foreign = false;
            if ($item->cms_deal_id) {
                $deal = $deals[$item->cms_deal_id] ?? null;
                if (!$deal) {
                    $found = CmsDeal::findOne((int)$item->cms_deal_id);
                    $deal = static::dealOfClient($found, $bill) ? $found : null;
                    $foreign = !$deal;
                }
            }
            $rows[] = [
                'item' => $item,
                'deal' => $deal ?: ($foreign ? null : $single),
                'contractId' => $deal ? static::contractId($deal) : ($foreign ? 0 : $common),
            ];
        }
        if (!$rows) {
            // Старый счёт без строк печатается одной строкой.
            $rows[] = ['item' => null, 'deal' => $single, 'contractId' => $common];
        }

        return static::withContracts($rows, $bill);
    }

    /**
     * Услуга принадлежит клиенту счёта или документа: та же компания, а у записи без
     * компании — тот же человек и услуга без компании (как сторона услуги для договора,
     * CmsDeal::contractSide()). Запись без клиента услуг не имеет.
     *
     * @param CmsDeal|null $deal
     * @param ShopBill|ShopDocument $record
     * @return bool
     */
    public static function dealOfClient($deal, $record)
    {
        return $deal && static::sameClient($deal, $record);
    }

    /**
     * @param object $owned  услуга или договор: cms_company_id, cms_user_id
     * @param object $record счёт или документ
     * @return bool
     */
    protected static function sameClient($owned, $record)
    {
        if ($record->cms_company_id) {
            return (int)$owned->cms_company_id === (int)$record->cms_company_id;
        }

        return $record->cms_user_id && !$owned->cms_company_id && (int)$owned->cms_user_id === (int)$record->cms_user_id;
    }

    /**
     * Строки документа: строки его счетов; у документа без счетов — его услуги.
     *
     * @param ShopDocument $document
     * @return array[] как {@see rows()}
     */
    public static function documentRows(ShopDocument $document)
    {
        $rows = [];
        $bills = (array)$document->bills;
        foreach ($bills as $bill) {
            $rows = array_merge($rows, static::rows($bill));
        }
        if (!$bills) {
            $deals = [];
            foreach ((array)$document->deals as $deal) {
                if (static::dealOfClient($deal, $document)) {
                    $deals[] = ['item' => null, 'deal' => $deal, 'contractId' => static::contractId($deal)];
                }
            }
            $rows = static::withContracts($deals, $document);
        }

        return $rows;
    }

    /**
     * Договоры-основания по порядку строк, без повторов.
     *
     * @param array[] $rows {@see rows()}
     * @return array id => CmsContract
     */
    public static function basis(array $rows)
    {
        $result = [];
        foreach ($rows as $row) {
            if ($row['basis']) {
                $result[(int)$row['basis']->id] = $row['basis'];
            }
        }

        return $result;
    }

    /**
     * @param array[] $rows {@see rows()}
     * @return string KIND_*
     */
    public static function kind(array $rows)
    {
        $basis = static::basis($rows);
        if (!$basis) {
            return self::KIND_NONE;
        }
        if (count($basis) > 1) {
            return self::KIND_MANY;
        }
        foreach ($rows as $row) {
            if (!$row['basis']) {
                return self::KIND_MANY;
            }
        }

        return self::KIND_ONE;
    }

    /**
     * Договор годится основанием: действует (не черновик, не будущий, не истёк, без
     * заявленного отказа и не расторгнут) и его подпись обеими сторонами подтверждена —
     * то же правило, что у отметки подписи (CmsContract::hasSignProof(): скан,
     * подписанный экземпляр или отправка через ЭДО с номером). Договор, внесённый
     * сразу действующим, отметок подписей не имеет, а подтверждение имеет; договор с
     * обеими отметками, у которого подтверждения не осталось, основанием не печатается.
     *
     * @param object|null $contract CmsContract
     * @return bool
     */
    public static function isBasis($contract)
    {
        if (!$contract || $contract->parent_id) {
            return false;
        }
        $class = self::CONTRACT_CLASS;
        if ($contract->getState() !== $class::STATE_ACTIVE) {
            return false;
        }

        return (bool)$contract->hasSignProof();
    }

    /**
     * Почему договор не печатается основанием — для карточки сотрудника.
     *
     * @param object $contract CmsContract
     * @return string пусто, если печатается
     */
    public static function notBasisReason($contract)
    {
        if (static::isBasis($contract)) {
            return '';
        }
        $class = self::CONTRACT_CLASS;
        if ($contract->getState() !== $class::STATE_ACTIVE) {
            return 'В документах не печатается: '.mb_strtolower($contract->getStateName());
        }

        if ($contract->getSignState() === $class::SIGN_BOTH) {
            return 'В документах не печатается: нет подтверждения подписи (подписанного экземпляра, скана или номера документа в ЭДО)';
        }

        return 'В документах не печатается: не подписан обеими сторонами';
    }

    /**
     * Реквизиты основания одного договора: вид, номер, дата (Y-m-d).
     *
     * @param object $contract CmsContract
     * @return array name, number, date
     */
    public static function baseRow($contract)
    {
        $time = $contract->contract_date ? strtotime((string)$contract->contract_date) : false;

        return [
            'name'   => self::BASE_NAME,
            'number' => trim((string)$contract->number),
            'date'   => $time ? date('Y-m-d', $time) : '',
        ];
    }

    /**
     * @param array[] $rows {@see rows()}
     * @return array[] реквизиты оснований {@see baseRow()}
     */
    public static function baseRows(array $rows)
    {
        return array_values(array_map([static::class, 'baseRow'], static::basis($rows)));
    }

    /**
     * «Договор №12 от 01.02.2026», несколько — через запятую; пусто без основания.
     *
     * @param array[] $baseRows {@see baseRows()}
     * @return string
     */
    public static function text(array $baseRows)
    {
        $parts = [];
        foreach ($baseRows as $row) {
            $text = ShopDocument::formatBaseDocument((array)$row);
            if ($text !== '') {
                $parts[] = $text;
            }
        }

        return implode(', ', $parts);
    }

    /**
     * Основание счёта для печати.
     *
     * @param ShopBill $bill
     * @return string
     */
    public static function billText(ShopBill $bill)
    {
        return static::text(static::baseRows(static::rows($bill)));
    }

    /**
     * Договоры услуг счёта или документа, которые видит сотрудник (в любом состоянии).
     * Недоступный договор в интерфейсе не называется — его здесь нет.
     *
     * @param ShopBill|ShopDocument $record
     * @param \skeeks\cms\models\User|null $user по умолчанию — текущий сотрудник
     * @return array[] contract (CmsContract), note (почему не печатается основанием)
     */
    public static function visible($record, $user = null)
    {
        if ($user === null && (!\Yii::$app->has('user') || \Yii::$app->user->isGuest)) {
            return [];
        }

        $rows = $record instanceof ShopDocument ? static::documentRows($record) : static::rows($record);
        $ids = [];
        foreach ($rows as $row) {
            if ($row['contract']) {
                $ids[(int)$row['contract']->id] = (int)$row['contract']->id;
            }
        }
        if (!$ids) {
            return [];
        }

        $class = self::CONTRACT_CLASS;
        $seen = ArrayHelper::index($class::find()->forManager($user)->andWhere([$class::tableName().'.id' => $ids])->all(), 'id');
        $result = [];
        foreach ($ids as $id) {
            if (isset($seen[$id])) {
                $result[] = ['contract' => $seen[$id], 'note' => static::notBasisReason($seen[$id])];
            }
        }

        return $result;
    }

    /**
     * @param array[] $rows item, deal, contractId
     * @param ShopBill|ShopDocument|null $record чей это договор должен быть: договор другого клиента строке не даётся
     * @return array[] item, deal, contract, basis
     */
    protected static function withContracts(array $rows, $record = null)
    {
        $ids = [];
        foreach ($rows as $row) {
            if ($row['contractId']) {
                $ids[$row['contractId']] = $row['contractId'];
            }
        }
        $contracts = [];
        if ($ids) {
            $class = self::CONTRACT_CLASS;
            $contracts = ArrayHelper::index($class::find()->andWhere([$class::tableName().'.id' => $ids])->all(), 'id');
        }

        // Годность договора считается один раз на договор, а не на каждую его строку.
        $basis = [];
        foreach ($contracts as $id => $contract) {
            if ($record && !static::sameClient($contract, $record)) {
                unset($contracts[$id]);
                continue;
            }
            $basis[$id] = static::isBasis($contract);
        }

        foreach ($rows as &$row) {
            $contract = $contracts[$row['contractId']] ?? null;
            $row['basis'] = $contract && $basis[$row['contractId']] ? $contract : null;
            unset($row['contractId']);
            $row['contract'] = $contract;
        }
        unset($row);

        return $rows;
    }

    /**
     * @param CmsDeal|null $deal
     * @return int 0 — договора нет либо ядро без договоров
     */
    protected static function contractId($deal)
    {
        if (!$deal || !class_exists(self::CONTRACT_CLASS) || !$deal->hasAttribute('cms_contract_id')) {
            return 0;
        }

        return (int)$deal->cms_contract_id;
    }
}
