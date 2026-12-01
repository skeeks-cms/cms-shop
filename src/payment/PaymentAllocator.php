<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\shop\payment;

use skeeks\cms\models\CmsDeal;
use skeeks\cms\models\CmsDeal2bill;
use skeeks\cms\models\CmsDeal2payment;
use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\shop\models\ShopBill2payment;
use skeeks\cms\shop\models\ShopPayment;
use skeeks\cms\shop\models\ShopPaymentAllocationOp;
use yii\base\Event;
use yii\base\Exception;
use yii\db\Connection;
use yii\db\Expression;
use yii\db\Query;
use yii\helpers\ArrayHelper;
use yii\helpers\Json;

/**
 * Разноска платежей по счетам (П4б): одна служба для формы платежа, подсказки
 * «Привязать к счёту и услуге», кнопки «Разнести», онлайн-оплаты и API.
 *
 * Правила:
 * - сумма связи счёт ↔ платёж хранится в shop_bill2payment.amount; пустая сумма —
 *   старая запись, «весь платёж в этот счёт, как раньше», её не пересчитываем;
 * - платёж в новом режиме (allocated_amount не пуст) разносится суммами, остаток
 *   входящего платежа — аванс плательщика; платёж со старыми связями остаётся по
 *   старым правилам, пока бухгалтер не укажет суммы;
 * - счёт оплачен полностью (paid_at) — когда сумма оплат по нему не меньше суммы
 *   счёта с точностью до копейки; paid_amount — итог оплат счёта, если у него
 *   есть хоть одна связь с суммой (иначе NULL, счёт по старым правилам);
 * - разносить можно только платёж и счёт в одной валюте; отменённый счёт денег не
 *   получает; счёт выбирается того же плательщика ({@see PaymentBillSuggestion::payerCondition()});
 * - сначала закрываются старые счета (дата выставления, номер); не хватает —
 *   последний оплачен частично;
 * - счёт делится между услугами по строкам со ссылкой на услугу, остаток —
 *   пропорционально тарифу услуги ({@see dealShares()});
 * - каждая операция с ключом события выполняется один раз (shop_payment_allocation_op);
 * - события {@see EVENT_BILL_PAID} и {@see EVENT_BILL_UNPAID} — на каждый переход
 *   счёта; на «счёт оплачен» подписывается продление услуг (П4).
 */
class PaymentAllocator
{
    const EVENT_BILL_PAID = 'billPaid';
    const EVENT_BILL_UNPAID = 'billUnpaid';
    const EVENT_ALLOCATED = 'allocated';

    const SOURCE_AUTO = 'auto';
    const SOURCE_MANUAL = 'manual';
    const SOURCE_GATEWAY = 'gateway';
    const SOURCE_ADVANCE = 'advance';
    const SOURCE_API = 'api';

    /**
     * Погрешность сравнения денег: суммы округляются до копеек.
     */
    const EPSILON = 0.005;

    /**
     * @var AllocationEvent[] события, отложенные до конца внешней операции
     */
    private $_events = [];

    /**
     * @var int глубина транзакций разноски: чтения связей в них блокирующие
     */
    private static $_lockingReads = 0;

    /**
     * @var bool|null схема с суммами разноски применена
     */
    private static $_ready;

    /**
     * Миграция П4б применена. До неё код работает по старым правилам (весь
     * платёж в каждый счёт), не обращаясь к новым колонкам.
     *
     * @return bool
     */
    public static function isReady()
    {
        if (static::$_ready === null) {
            $schema = ShopBill2payment::getDb()->getTableSchema(ShopBill2payment::tableName());
            static::$_ready = $schema && isset($schema->columns['amount']);
        }

        return static::$_ready;
    }

    /**
     * Направление денег счёта: счёт клиенту оплачивается поступлением, счёт, где
     * плательщик — наш контрагент (счёт поставщика), — списанием.
     *
     * @param ShopBill    $bill
     * @param ShopPayment $payment
     * @return bool
     */
    public static function isDirectionAllowed(ShopBill $bill, ShopPayment $payment)
    {
        $ours = $bill->sender_contractor_id && $bill->senderContractor && $bill->senderContractor->is_our;

        return (bool)$payment->is_debit !== (bool)$ours;
    }

    /**
     * Разделить сумму по весам целыми копейками: остаток копеек — по наибольшим
     * дробным частям, сумма частей равна сумме.
     *
     * @param float $amount
     * @param array $weights key => вес
     * @return float[] key => часть
     */
    public static function splitKopecks($amount, array $weights)
    {
        $kopecks = (int)round(static::money($amount) * 100);
        $total = array_sum($weights);
        if (!$weights || $total <= 0 || $kopecks <= 0) {
            return array_fill_keys(array_keys($weights), 0.0);
        }
        $parts = [];
        $fractions = [];
        $given = 0;
        foreach ($weights as $key => $weight) {
            $exact = $kopecks * $weight / $total;
            $parts[$key] = (int)floor($exact);
            $fractions[$key] = $exact - $parts[$key];
            $given += $parts[$key];
        }
        arsort($fractions);
        foreach (array_keys($fractions) as $key) {
            if ($given >= $kopecks) {
                break;
            }
            $parts[$key]++;
            $given++;
        }
        foreach ($parts as $key => $part) {
            $parts[$key] = $part / 100;
        }

        return $parts;
    }

    /**
     * @param mixed $value
     * @return float сумма в копейках
     */
    public static function money($value)
    {
        return round((float)$value, 2);
    }

    /**
     * Сумма из формы или API: «5 000,50», «5000.50», с неразрывными пробелами.
     *
     * @param mixed $value
     * @return float
     */
    public static function parseAmount($value)
    {
        if (is_int($value) || is_float($value)) {
            return static::money($value);
        }
        $value = preg_replace('/[\s\x{00A0}\x{202F}\x{2009}]+/u', '', (string)$value);
        $value = str_replace(',', '.', $value);
        if ($value !== '' && !is_numeric($value)) {
            throw new Exception('Не понял сумму «'.$value.'».');
        }

        return static::money($value);
    }

    /**
     * Платёж разнесён по старым правилам: есть связи со счетами без сумм.
     *
     * @param ShopPayment $payment
     * @return bool
     */
    public static function isLegacyPayment(ShopPayment $payment)
    {
        if (!static::isReady()) {
            return true;
        }
        if ($payment->allocated_amount !== null) {
            return false;
        }

        return ShopBill2payment::find()
            ->andWhere(['shop_payment_id' => $payment->id, 'amount' => null])
            ->exists();
    }

    /**
     * Неразнесённый остаток платежа нового режима (для входящего — аванс).
     *
     * @param ShopPayment $payment
     * @return float|null null — платёж не разнесён или разнесён по старым правилам
     */
    public static function freeAmount(ShopPayment $payment)
    {
        if (!$payment->hasAttribute('allocated_amount') || $payment->allocated_amount === null) {
            return null;
        }

        return max(0.0, static::money($payment->amount) - static::money($payment->allocated_amount));
    }

    /**
     * Сколько оплачено по счёту: связи с суммой — своей суммой, старые связи —
     * всем платежом, как раньше; платёж шлюза без связи — всей суммой.
     *
     * @param ShopBill $bill
     * @param int|null $exceptPaymentId не считать этот платёж
     * @return float
     */
    public static function billPaidAmount(ShopBill $bill, $exceptPaymentId = null)
    {
        $rows = static::billRows($bill);
        $paid = 0;
        foreach ($rows as $row) {
            if ($exceptPaymentId && (int)$row['payment_id'] == (int)$exceptPaymentId) {
                continue;
            }
            $paid += $row['amount'] === null ? (float)$row['payment_amount'] : (float)$row['amount'];
        }

        return static::money($paid);
    }

    /**
     * Остаток к оплате по счёту.
     *
     * @param ShopBill $bill
     * @param int|null $exceptPaymentId
     * @return float
     */
    public static function billRemaining(ShopBill $bill, $exceptPaymentId = null)
    {
        if ($bill->closed_at) {
            return 0.0;
        }

        return max(0.0, static::money($bill->amount) - static::billPaidAmount($bill, $exceptPaymentId));
    }

    /**
     * Связи счёта с платежами, включая платёж шлюза без строки связи.
     *
     * @param ShopBill $bill
     * @return array[] payment_id, amount (null — старая связь), payment_amount, paid_at, source
     */
    public static function billRows(ShopBill $bill)
    {
        $ready = static::isReady();
        $query = (new Query())
            ->select([
                'payment_id'     => 'bp.shop_payment_id',
                'amount'         => $ready ? 'bp.amount' : new Expression('NULL'),
                'source'         => $ready ? 'bp.source' : new Expression('NULL'),
                'payment_amount' => 'p.amount',
                'paid_at'        => new Expression('COALESCE(p.operation_at, p.created_at)'),
            ])
            ->from(['bp' => ShopBill2payment::tableName()])
            ->innerJoin(['p' => ShopPayment::tableName()], 'p.id = bp.shop_payment_id')
            ->andWhere(['bp.shop_bill_id' => (int)$bill->id])
            ->orderBy(['p.created_at' => SORT_ASC, 'p.id' => SORT_ASC]);
        $db = ShopBill::getDb();
        $sql = $query->createCommand($db)->getRawSql();
        // Внутри операции разноски — блокирующее чтение: при REPEATABLE READ обычное
        // чтение после ожидания блокировки видело бы старый снимок связей счёта.
        if (static::$_lockingReads > 0) {
            $sql .= ' LOCK IN SHARE MODE';
        }
        $rows = $db->createCommand($sql)->queryAll();

        $result = [];
        foreach ($rows as $row) {
            $row['amount'] = $row['amount'] === null ? null : (float)$row['amount'];
            $result[(int)$row['payment_id']] = $row;
        }

        if ($bill->shop_payment_id && !isset($result[(int)$bill->shop_payment_id])) {
            if ($payment = ShopPayment::findOne($bill->shop_payment_id)) {
                $result[(int)$payment->id] = [
                    'payment_id'     => (int)$payment->id,
                    'amount'         => null,
                    'source'         => static::SOURCE_GATEWAY,
                    'payment_amount' => (float)$payment->amount,
                    'paid_at'        => (int)($payment->operation_at ?: $payment->created_at),
                ];
            }
        }

        return $result;
    }

    /**
     * Доли счёта по услугам: строки счёта со ссылкой на услугу — их суммой, остаток
     * счёта — услугам без своих строк (если их нет — всем) пропорционально тарифу
     * услуги, при нулевых тарифах поровну; копеечный остаток — самой крупной доле.
     *
     * @param ShopBill $bill
     * @return float[] cms_deal_id => доля
     */
    public static function dealShares(ShopBill $bill)
    {
        $deals = ArrayHelper::index($bill->deals, 'id');
        if (!$deals) {
            return [];
        }

        $total = static::money($bill->amount);
        $shares = array_fill_keys(array_keys($deals), 0.0);
        if (count($deals) == 1) {
            $shares[key($deals)] = $total;
            return $shares;
        }

        $covered = [];
        foreach ($bill->billItems as $item) {
            if ($item->cms_deal_id && isset($deals[$item->cms_deal_id])) {
                $covered[$item->cms_deal_id] = ($covered[$item->cms_deal_id] ?? 0) + (float)$item->amount;
            }
        }
        foreach ($covered as $dealId => $amount) {
            $shares[$dealId] = static::money($amount);
        }

        $rest = static::money($total - array_sum($shares));
        if ($rest > 0) {
            $targets = array_diff_key($deals, $covered) ?: $deals;
            $weights = [];
            foreach ($targets as $dealId => $deal) {
                $weights[$dealId] = max(0.0, (float)$deal->amount);
            }
            if (array_sum($weights) <= 0) {
                $weights = array_fill_keys(array_keys($targets), 1);
            }
            $weightSum = array_sum($weights);
            $given = 0;
            foreach ($weights as $dealId => $weight) {
                $part = floor($rest * $weight / $weightSum * 100) / 100;
                $shares[$dealId] = static::money($shares[$dealId] + $part);
                $given += $part;
            }
            arsort($weights);
            $largest = key($weights);
            $shares[$largest] = static::money($shares[$largest] + $rest - $given);
        }

        return $shares;
    }

    /**
     * Платёж сохранён (форма, API, подсказка): восстановить суммы связей, которые
     * пересоздал RelationalBehavior, разнести новые связи и пересчитать счета.
     *
     * @param ShopPayment $payment
     * @param array       $snapshot shop_bill_id => строка связи до сохранения
     * @param int[]|null  $oldBillIds счета до сохранения, если связь «Счета» присваивали
     */
    public function afterPaymentSaved(ShopPayment $payment, array $snapshot, $oldBillIds)
    {
        if (!static::isReady()) {
            // Код обновлён раньше миграции: старые правила, новых колонок не трогаем.
            $this->transaction(function () use ($payment, $oldBillIds) {
                $current = array_map('intval', ShopBill2payment::find()->select('shop_bill_id')->andWhere(['shop_payment_id' => $payment->id])->column());
                $removed = $oldBillIds === null ? [] : array_diff(array_map('intval', $oldBillIds), $current);
                foreach (ShopBill::find()->andWhere(['id' => array_merge($current, $removed) ?: [0]])->all() as $bill) {
                    $this->recalcBill($bill, in_array((int)$bill->id, $removed, true) ? $payment->id : null);
                }
            });
            return;
        }

        $this->transaction(function () use ($payment, $snapshot, $oldBillIds) {
            $links = ShopBill2payment::find()->andWhere(['shop_payment_id' => $payment->id])->indexBy('shop_bill_id')->all();

            foreach ($links as $billId => $link) {
                $old = $snapshot[$billId] ?? null;
                if ($old && $link->amount === null && $old['amount'] !== null) {
                    ShopBill2payment::updateAll([
                        'amount'     => $old['amount'],
                        'source'     => $old['source'],
                        'created_by' => $old['created_by'],
                        'created_at' => $old['created_at'],
                        'updated_by' => $old['updated_by'],
                        'updated_at' => $old['updated_at'],
                    ], ['id' => $link->id]);
                    $link->amount = $old['amount'];
                }
            }

            $hadLegacy = false;
            foreach ($snapshot as $row) {
                if ($row['amount'] === null) {
                    $hadLegacy = true;
                }
            }

            $removedIds = $oldBillIds === null ? [] : array_diff(array_map('intval', $oldBillIds), array_map('intval', array_keys($links)));
            $isNewMode = $payment->allocated_amount !== null || ($links && !$hadLegacy);

            if ($isNewMode) {
                // Старая онлайн-оплата этим платежом — тоже связь с суммой, до раздачи новым.
                $this->materializeGatewayRefs($payment);
                $links = ShopBill2payment::find()->andWhere(['shop_payment_id' => $payment->id])->indexBy('shop_bill_id')->all();
                $this->fill($payment, $links, static::SOURCE_AUTO);
            }

            $billIds = array_unique(array_merge(array_keys($links), $removedIds));
            foreach (ShopBill::find()->andWhere(['id' => $billIds ?: [0]])->all() as $bill) {
                $this->recalcBill($bill, in_array($bill->id, $removedIds) ? $payment->id : null);
            }

            if ($isNewMode) {
                $this->recalcPaymentDeals($payment);
            }
        });
    }

    /**
     * Изменилась сумма счёта: пересчитать «оплачен», оплату и доли услуг.
     *
     * @param ShopBill $bill
     */
    public function afterBillAmountChanged(ShopBill $bill)
    {
        $this->transaction(function () use ($bill) {
            $this->lock(ShopBill::tableName(), [$bill->id]);
            $bill = ShopBill::findOne($bill->id);
            // Счёт уменьшили: лишнее из платежей (сначала из последних) освобождается и
            // становится их неразнесённым остатком — авансом клиента. Старые связи без
            // сумм не трогаем.
            $links = ShopBill2payment::find()->alias('bp')
                ->innerJoin(['p' => ShopPayment::tableName()], 'p.id = bp.shop_payment_id')
                ->andWhere(['bp.shop_bill_id' => $bill->id])
                ->andWhere(['not', ['bp.amount' => null]])
                ->orderBy(['p.created_at' => SORT_DESC, 'p.id' => SORT_DESC])
                ->all();
            $excess = static::money(static::billPaidAmount($bill) - static::money($bill->amount));
            foreach ($links as $link) {
                if ($excess <= 0) {
                    break;
                }
                $cut = static::money(min((float)$link->amount, $excess));
                if ($cut <= 0) {
                    continue;
                }
                $this->lock(ShopPayment::tableName(), [$link->shop_payment_id]);
                ShopBill2payment::updateAll(['amount' => static::money((float)$link->amount - $cut)], ['id' => $link->id]);
                $payment = ShopPayment::findOne($link->shop_payment_id);
                $allocated = (float)ShopBill2payment::find()->andWhere(['shop_payment_id' => $payment->id])->sum('COALESCE(amount, 0)');
                $payment->allocated_amount = static::money($allocated);
                $payment->updateAttributes(['allocated_amount']);
                $excess = static::money($excess - $cut);
            }
            $this->recalcBill($bill);
            $paymentIds = ShopBill2payment::find()->select('shop_payment_id')->andWhere(['shop_bill_id' => $bill->id])->andWhere(['not', ['amount' => null]])->column();
            foreach (ShopPayment::find()->andWhere(['id' => $paymentIds ?: [0]])->all() as $payment) {
                $this->recalcPaymentDeals($payment);
            }
        });
    }

    /**
     * Платёж удалён: пересчитать его бывшие счета.
     *
     * @param int[] $billIds
     * @param int   $paymentId
     */
    public function afterPaymentDeleted(array $billIds, $paymentId)
    {
        $this->transaction(function () use ($billIds, $paymentId) {
            foreach (ShopBill::find()->andWhere(['id' => $billIds ?: [0]])->all() as $bill) {
                $this->recalcBill($bill, $paymentId);
            }
        });
    }

    /**
     * Предложение разноски платежа: уже привязанные и открытые счета плательщика
     * в валюте платежа, сначала старые. Другие платежи по счетам не меняются.
     *
     * @param ShopPayment $payment
     * @param int[]|null  $billIds только эти счета
     * @return array ['bills' => [shop_bill_id => сумма], 'free' => остаток]
     */
    public function plan(ShopPayment $payment, array $billIds = null)
    {
        $bills = $this->candidateBills($payment, $billIds);
        $available = static::money($payment->amount);
        $result = [];
        // Онлайн-оплата сделана за конкретный счёт: её назначение закреплено и
        // авторазноской не переносится — и старая ссылка shop_payment_id без строки
        // связи, и связь с источником «онлайн-оплата». Сначала резервируем их.
        $fixed = static::implicitGatewayBills($payment);
        foreach (ShopBill2payment::find()->andWhere(['shop_payment_id' => $payment->id, 'source' => static::SOURCE_GATEWAY])->andWhere(['not', ['amount' => null]])->all() as $gatewayLink) {
            $fixed[(int)$gatewayLink->shop_bill_id] = static::money($gatewayLink->amount);
        }
        foreach ($fixed as $fixedBillId => $fixedAmount) {
            $available = max(0.0, static::money($available - $fixedAmount));
            if ($billIds === null || in_array((int)$fixedBillId, array_map('intval', $billIds), true)) {
                $result[(int)$fixedBillId] = $fixedAmount;
            }
        }
        if ($billIds !== null) {
            // Разноска только по выбранным счетам: деньги, уже отнесённые на другие
            // счета этого платежа, остаются там и тратиться второй раз не могут.
            foreach ($this->currentMap($payment) as $otherBillId => $otherAmount) {
                if (!in_array((int)$otherBillId, array_map('intval', $billIds), true) && !isset($fixed[(int)$otherBillId])) {
                    $available = static::money($available - $otherAmount);
                }
            }
            $available = max(0.0, $available);
        }
        foreach ($bills as $bill) {
            if (isset($result[(int)$bill->id]) || !static::isDirectionAllowed($bill, $payment)) {
                continue;
            }
            $give = min(static::billRemaining($bill, $payment->id), $available);
            $give = max(0.0, static::money($give));
            $result[(int)$bill->id] = $give;
            $available = static::money($available - $give);
        }

        return ['bills' => $result, 'free' => $available];
    }

    /**
     * Счета, по которым можно разнести платёж: привязанные к нему и открытые
     * счета плательщика в той же валюте, сначала старые.
     *
     * @param ShopPayment $payment
     * @param int[]|null  $billIds
     * @return ShopBill[]
     */
    public function candidateBills(ShopPayment $payment, array $billIds = null)
    {
        $table = ShopBill::tableName();
        $linked = ShopBill2payment::find()->select('shop_bill_id')->andWhere(['shop_payment_id' => $payment->id])->column();
        // И счета старой онлайн-оплаты этим платежом (только ссылка shop_payment_id).
        $linked = array_merge($linked, array_keys(static::implicitGatewayBills($payment)));

        $query = ShopBill::find()->forManager();
        $query->andWhere([$table.'.currency_code' => $this->currency($payment)]);
        $open = ['and', [$table.'.paid_at' => null, $table.'.closed_at' => null], PaymentBillSuggestion::payerCondition($payment, $table) ?: '0=1'];
        $query->andWhere($linked ? ['or', [$table.'.id' => $linked], $open] : $open);
        if ($billIds !== null) {
            $query->andWhere([$table.'.id' => $billIds ?: [0]]);
        }

        return $query->orderBy([$table.'.created_at' => SORT_ASC, $table.'.id' => SORT_ASC])->all();
    }

    /**
     * Разнести платёж автоматически по {@see plan()}.
     *
     * @param ShopPayment $payment
     * @param string      $eventKey
     * @param int[]|null  $billIds
     * @param string      $source
     * @return array результат операции
     */
    public function auto(ShopPayment $payment, $eventKey, array $billIds = null, $source = self::SOURCE_AUTO)
    {
        return $this->operation($eventKey, 'auto', $payment, null, function () use ($payment, $billIds, $source) {
            $plan = $this->plan($payment, $billIds);
            return $this->write($payment, array_filter($plan['bills'], function ($amount) {
                return $amount > 0;
            }), $source, $billIds === null);
        });
    }

    /**
     * Указать суммы разноски платежа (бухгалтер, API). Задаёт всю разноску
     * платежа: счета не из списка или с нулевой суммой отвязываются. Платёж со
     * старыми связями переходит на суммы.
     *
     * @param ShopPayment $payment
     * @param array       $amounts shop_bill_id => сумма
     * @param string      $eventKey
     * @param string      $source
     * @return array результат операции
     */
    public function manual(ShopPayment $payment, array $amounts, $eventKey, $source = self::SOURCE_MANUAL)
    {
        return $this->operation($eventKey, 'manual', $payment, null, function () use ($payment, $amounts, $source) {
            $clean = [];
            foreach ($amounts as $billId => $amount) {
                $amount = static::parseAmount($amount);
                if ($amount < 0) {
                    throw new Exception('Сумма по счёту №'.(int)$billId.' не может быть отрицательной.');
                }
                if ($amount > 0) {
                    $clean[(int)$billId] = $amount;
                }
            }

            return $this->write($payment, $clean, $source, true);
        });
    }

    /**
     * Зачесть аванс плательщика в счёт: неразнесённые остатки его входящих
     * платежей в той же валюте, сначала старые платежи.
     *
     * @param ShopBill $bill
     * @param string   $eventKey
     * @return array результат операции
     */
    public function applyAdvance(ShopBill $bill, $eventKey)
    {
        return $this->operation($eventKey, 'advance', null, $bill, function () use ($bill) {
            if ($bill->closed_at) {
                throw new Exception('Счёт отменён.');
            }
            $this->lock(ShopBill::tableName(), [$bill->id]);
            $need = static::billRemaining($bill);
            $used = [];
            $payments = $this->advancePaymentsQuery($bill->cms_company_id, $bill->cms_company_id ? null : $bill->cms_user_id, $bill->currency_code);
            // Сотрудник зачитывает только видимые ему платежи.
            if (isset(\Yii::$app->user) && !\Yii::$app->user->isGuest) {
                $payments->forManager();
            }
            foreach ($payments->all() as $payment) {
                if (!static::isDirectionAllowed($bill, $payment)) {
                    continue;
                }
                if ($need <= 0) {
                    break;
                }
                $this->lock(ShopPayment::tableName(), [$payment->id]);
                $payment->refresh();
                $free = static::freeAmount($payment);
                if (!$free) {
                    continue;
                }
                $give = static::money(min($free, $need));
                $map = $this->currentMap($payment);
                $map[(int)$bill->id] = static::money(($map[(int)$bill->id] ?? 0) + $give);
                $this->write($payment, $map, static::SOURCE_ADVANCE, false, [(int)$bill->id]);
                $used[(int)$payment->id] = $give;
                $need = static::money($need - $give);
            }

            if (!$used) {
                throw new Exception('У клиента нет аванса в валюте счёта.');
            }

            return ['bill' => (int)$bill->id, 'payments' => $used, 'remaining' => $need];
        });
    }

    /**
     * Онлайн-оплата: шлюз поставил счёту shop_payment_id — записать связь с суммой.
     *
     * @param ShopBill    $bill
     * @param ShopPayment $payment
     * @return array|null
     */
    public function gateway(ShopBill $bill, ShopPayment $payment)
    {
        if (ShopBill2payment::find()->andWhere(['shop_bill_id' => $bill->id, 'shop_payment_id' => $payment->id])->exists()) {
            return null;
        }

        return $this->operation('gateway:'.$payment->id.':'.$bill->id, 'gateway', $payment, $bill, function () use ($bill, $payment) {
            $this->lock(ShopBill::tableName(), [$bill->id]);
            $map = $payment->allocated_amount === null && !static::isLegacyPayment($payment) ? [] : $this->currentMap($payment);
            // На счёт — только его остаток: если часть уже оплачена другим способом, лишнее
            // поступление банка остаётся неразнесённым (аванс клиента), а не задваивает оплату.
            $map[(int)$bill->id] = static::money(min((float)$payment->amount, static::billRemaining(ShopBill::findOne($bill->id), $payment->id)));
            // Шлюз сам выбрал счёт: плательщика и видимость не проверяем.
            return $this->write($payment, $map, static::SOURCE_GATEWAY, false, [(int)$bill->id], false);
        });
    }

    /**
     * Входящие платежи плательщика с неразнесённым остатком (аванс), сначала старые.
     *
     * @param int|null $companyId
     * @param int|null $userId
     * @param string   $currency
     * @return \yii\db\ActiveQuery
     */
    public function advancePaymentsQuery($companyId, $userId, $currency = null)
    {
        $table = ShopPayment::tableName();
        $query = ShopPayment::find()
            ->andWhere([$table.'.is_debit' => 1])
            ->andWhere(['not', [$table.'.allocated_amount' => null]])
            ->andWhere(new Expression('ROUND('.$table.'.amount, 2) - ROUND('.$table.'.allocated_amount, 2) > 0.005'))
            ->orderBy([$table.'.created_at' => SORT_ASC, $table.'.id' => SORT_ASC]);

        if ($companyId) {
            $query->andWhere([$table.'.cms_company_id' => $companyId]);
        } elseif ($userId) {
            $query->andWhere([$table.'.cms_company_id' => null, $table.'.cms_user_id' => $userId]);
        } else {
            $query->andWhere('0=1');
        }
        if ($currency) {
            $query->andWhere([$table.'.currency_code' => $currency]);
        }

        return $query;
    }

    /**
     * Аванс и долг клиента по валютам.
     *
     * Аванс — неразнесённые остатки входящих платежей нового режима. Долг —
     * остатки неоплаченных и не отменённых счетов; просрочено — с истёкшим сроком.
     *
     * @param int|null $companyId
     * @param int|null $userId клиент без компании
     * @return array currency => ['advance' =>, 'debt' =>, 'overdue' =>, 'bills' => число]
     */
    public function balance($companyId, $userId = null)
    {
        $result = [];
        foreach ($this->advancePaymentsQuery($companyId, $userId)->all() as $payment) {
            $currency = (string)$payment->currency_code;
            $result[$currency]['advance'] = static::money(($result[$currency]['advance'] ?? 0) + static::freeAmount($payment));
        }

        $table = ShopBill::tableName();
        $bills = ShopBill::find()->andWhere([$table.'.paid_at' => null, $table.'.closed_at' => null]);
        if ($companyId) {
            $bills->andWhere([$table.'.cms_company_id' => $companyId]);
        } elseif ($userId) {
            $bills->andWhere([$table.'.cms_company_id' => null, $table.'.cms_user_id' => $userId]);
        } else {
            return [];
        }
        foreach ($bills->all() as $bill) {
            $currency = (string)$bill->currency_code;
            $remaining = static::billRemaining($bill);
            $result[$currency]['debt'] = static::money(($result[$currency]['debt'] ?? 0) + $remaining);
            $result[$currency]['bills'] = ($result[$currency]['bills'] ?? 0) + 1;
            if ($bill->due_at && $bill->due_at < time()) {
                $result[$currency]['overdue'] = static::money(($result[$currency]['overdue'] ?? 0) + $remaining);
            }
        }

        foreach ($result as $currency => $row) {
            $result[$currency] = array_merge(['advance' => 0.0, 'debt' => 0.0, 'overdue' => 0.0, 'bills' => 0], $row);
        }

        return $result;
    }

    /**
     * Оплачено за услугу: доля услуги в оплаченной части каждого её счёта.
     * Старый полностью оплаченный счёт без сумм — доля услуги целиком.
     *
     * @param CmsDeal $deal
     * @return array currency => ['billed' =>, 'paid' =>, 'remaining' =>]
     */
    public function dealPaid(CmsDeal $deal)
    {
        $result = [];
        foreach ($deal->getBills()->andWhere([ShopBill::tableName().'.closed_at' => null])->all() as $bill) {
            $shares = static::dealShares($bill);
            $share = $shares[(int)$deal->id] ?? 0;
            // То же деление, что записывается в платежи (cms_deal2payment): старые и новые
            // оплаты счёта вместе, по порядку, с учётом уже оплаченного по каждой услуге.
            $paid = 0;
            foreach (static::dealPaymentSplit($bill) as $parts) {
                $paid += $parts[(int)$deal->id] ?? 0;
            }
            $paid = static::money($paid);
            $currency = (string)$bill->currency_code;
            $result[$currency]['billed'] = static::money(($result[$currency]['billed'] ?? 0) + $share);
            $result[$currency]['paid'] = static::money(($result[$currency]['paid'] ?? 0) + $paid);
        }
        foreach ($result as $currency => $row) {
            $result[$currency]['remaining'] = max(0.0, static::money($row['billed'] - $row['paid']));
        }

        return $result;
    }

    /**
     * Как оплаты счёта делятся между его услугами. Оплаты — все, как в самом счёте
     * (связи с суммой, старые связи без суммы — всем платежом, старая онлайн-оплата),
     * по порядку и не больше суммы счёта. Каждая делится целыми копейками по ещё не
     * оплаченной части долей услуг: полностью оплаченный счёт закрывает каждую услугу
     * ровно на её долю, без копеечных «долгов».
     *
     * @param ShopBill $bill
     * @return array shop_payment_id => [cms_deal_id => сумма] (0 — счёт оплачен без платежей)
     */
    public static function dealPaymentSplit(ShopBill $bill)
    {
        $shares = static::dealShares($bill);
        $billAmount = static::money($bill->amount);
        if (!$shares || $billAmount <= 0) {
            return [];
        }

        $parts = [];
        $total = 0.0;
        $rows = static::billRows($bill);
        foreach ($rows as $paymentId => $row) {
            $part = $row['amount'] === null ? (float)$row['payment_amount'] : (float)$row['amount'];
            $part = static::money(min($part, max(0.0, $billAmount - $total)));
            if ($part > 0) {
                $parts[(int)$paymentId] = $part;
                $total = static::money($total + $part);
            }
        }
        if (!$rows && $bill->paid_at) {
            $parts[0] = $billAmount;
        }

        $given = array_fill_keys(array_keys($shares), 0.0);
        $result = [];
        foreach ($parts as $paymentId => $part) {
            $weights = [];
            foreach ($shares as $dealId => $share) {
                $weights[$dealId] = max(0.0, static::money($share - $given[$dealId]));
            }
            $split = static::splitKopecks($part, $weights);
            foreach ($split as $dealId => $value) {
                $given[$dealId] = static::money($given[$dealId] + $value);
            }
            $result[$paymentId] = $split;
        }

        return $result;
    }

    /**
     * Пересчитать оплату счёта, его отметку «оплачен» и доли услуг.
     *
     * @param ShopBill $bill
     * @param int|null $unlinkedPaymentId платёж отвязан или удалён: старый счёт
     *                                    может стать неоплаченным, как раньше
     */
    public function recalcBill(ShopBill $bill, $unlinkedPaymentId = null)
    {
        $bill->refresh();
        // Платёж шлюза явно отвязали (перенос суммы, отвязка в форме, удаление): ссылка
        // shop_payment_id не должна вернуть его в оплату счёта неявной строкой.
        if ($unlinkedPaymentId && (int)$bill->shop_payment_id === (int)$unlinkedPaymentId
            && !ShopBill2payment::find()->andWhere(['shop_bill_id' => $bill->id, 'shop_payment_id' => $unlinkedPaymentId])->exists()
        ) {
            $bill->shop_payment_id = null;
            $bill->updateAttributes(['shop_payment_id']);
        }
        $rows = static::billRows($bill);
        $hasAmounts = false;
        $paid = 0;
        $lastAt = 0;
        foreach ($rows as $row) {
            if ($row['amount'] !== null) {
                $hasAmounts = true;
            }
            $part = $row['amount'] === null ? (float)$row['payment_amount'] : (float)$row['amount'];
            $paid += $part;
            if ($part > 0) {
                $lastAt = max($lastAt, (int)$row['paid_at']);
            }
        }
        $paid = static::money($paid);
        $enough = $rows && ShopPayment::isAmountEnoughForBill($paid, $bill->amount);

        $attributes = [];
        $newPaidAmount = $hasAmounts ? $paid : null;
        if (static::isReady() && ($bill->paid_amount === null ? $newPaidAmount !== null : ($newPaidAmount === null || static::money($bill->paid_amount) != $newPaidAmount))) {
            $bill->paid_amount = $newPaidAmount;
            $attributes[] = 'paid_amount';
        }

        $event = null;
        if ($enough && !$bill->paid_at && !$bill->closed_at) {
            $bill->paid_at = $lastAt ?: time();
            $attributes[] = 'paid_at';
            $event = static::EVENT_BILL_PAID;
        } elseif (!$enough && $bill->paid_at && ($hasAmounts || $unlinkedPaymentId)) {
            // Старый счёт, оплаченный другим платежом шлюза, остаётся оплаченным.
            if (!$hasAmounts && $bill->shop_payment_id && $bill->shop_payment_id != $unlinkedPaymentId) {
                $event = null;
            } else {
                $bill->paid_at = null;
                $attributes[] = 'paid_at';
                if ($bill->shop_payment_id && (!isset($rows[(int)$bill->shop_payment_id]) || $bill->shop_payment_id == $unlinkedPaymentId)) {
                    $bill->shop_payment_id = null;
                    $attributes[] = 'shop_payment_id';
                }
                $event = static::EVENT_BILL_UNPAID;
            }
        }

        if ($attributes) {
            static::$_internalUpdate++;
            try {
                $bill->update(false, array_unique($attributes));
            } finally {
                static::$_internalUpdate--;
            }
        }

        if ($hasAmounts) {
            foreach (static::dealShares($bill) as $dealId => $share) {
                CmsDeal2bill::updateAll(['amount' => $share], ['cms_deal_id' => $dealId, 'shop_bill_id' => $bill->id]);
            }
            // Деление оплат по услугам идёт по порядку оплат счёта: изменение одной
            // оплаты может сдвинуть доли других — пересчитываем все оплаты счёта.
            $paymentIds = ShopBill2payment::find()->select('shop_payment_id')->andWhere(['shop_bill_id' => $bill->id])->andWhere(['not', ['amount' => null]])->column();
            foreach (ShopPayment::find()->andWhere(['id' => $paymentIds ?: [0]])->all() as $billPayment) {
                $this->recalcPaymentDeals($billPayment);
            }
        }

        if ($event) {
            $this->addTransition($bill, $event);
        }
    }

    /**
     * @var int счёт обновляет сама служба (переход она записывает сама)
     */
    private static $_internalUpdate = 0;

    /**
     * Отметку «оплачен» счёта меняет служба разноски (а не шлюз или человек).
     *
     * @return bool
     */
    public static function isInternalUpdate()
    {
        return static::$_internalUpdate > 0;
    }

    /**
     * Переход счёта, сделанный не службой: шлюз или код поставил или снял paid_at
     * сам. Записывается так же, как переходы службы.
     *
     * @param ShopBill $bill
     * @param string   $event EVENT_BILL_PAID | EVENT_BILL_UNPAID
     */
    public function recordTransition(ShopBill $bill, $event)
    {
        $this->transaction(function () use ($bill, $event) {
            $this->addTransition($bill, $event);
        });
    }

    /**
     * Переход записывается в журнал той же транзакцией: событие уходит, только если
     * запись пережила фиксацию (откат точки сохранения её уберёт). Ключ свой у
     * каждого перехода: повторная оплата после снятия «оплачен» — новый переход.
     *
     * @param ShopBill $bill
     * @param string   $event
     */
    protected function addTransition(ShopBill $bill, $event)
    {
        $eventKey = ($event == static::EVENT_BILL_PAID ? 'bill-paid:' : 'bill-unpaid:').$bill->id.':'.\Yii::$app->security->generateRandomString(16);
        if (static::isReady()) {
            $op = new ShopPaymentAllocationOp([
                'event_key'    => $eventKey,
                'action'       => $event == static::EVENT_BILL_PAID ? 'bill-paid' : 'bill-unpaid',
                'shop_bill_id' => $bill->id,
                'result'       => Json::encode(['paid_at' => $bill->paid_at ? (int)$bill->paid_at : null]),
            ]);
            $op->save(false);
        }
        $this->_events[] = new AllocationEvent([
            'name'     => $event,
            'bill'     => $bill,
            'eventKey' => $eventKey,
        ]);
    }

    /**
     * Строки счёта отнесены к услугам по-новому: пересчитать доли услуг счёта и
     * суммы, оплаченные за услуги его платежами.
     *
     * @param ShopBill $bill
     */
    public function refreshDealShares(ShopBill $bill)
    {
        $this->transaction(function () use ($bill) {
            $bill = ShopBill::findOne($bill->id);
            foreach (static::dealShares($bill) as $dealId => $share) {
                CmsDeal2bill::updateAll(['amount' => $share], ['cms_deal_id' => $dealId, 'shop_bill_id' => $bill->id]);
            }
            $paymentIds = ShopBill2payment::find()->select('shop_payment_id')->andWhere(['shop_bill_id' => $bill->id])->andWhere(['not', ['amount' => null]])->column();
            foreach (ShopPayment::find()->andWhere(['id' => $paymentIds ?: [0]])->all() as $payment) {
                $this->recalcPaymentDeals($payment);
            }
        });
    }

    /**
     * Суммы, оплаченные платежом за услуги его счетов (кеш cms_deal2payment.amount).
     *
     * @param ShopPayment $payment
     */
    public function recalcPaymentDeals(ShopPayment $payment)
    {
        $byDeal = [];
        foreach (ShopBill2payment::find()->andWhere(['shop_payment_id' => $payment->id])->andWhere(['not', ['amount' => null]])->with('bill')->all() as $link) {
            $bill = $link->bill;
            if (static::money($bill->amount) <= 0) {
                continue;
            }
            // Доля этого платежа в общем делении оплат счёта (dealPaymentSplit()).
            foreach (static::dealPaymentSplit($bill)[(int)$payment->id] ?? [] as $dealId => $part) {
                $byDeal[$dealId] = static::money(($byDeal[$dealId] ?? 0) + $part);
            }
        }

        $existing = CmsDeal2payment::find()->andWhere(['shop_payment_id' => $payment->id])->indexBy('cms_deal_id')->all();
        foreach ($byDeal as $dealId => $amount) {
            $amount = static::money($amount);
            if (isset($existing[$dealId])) {
                CmsDeal2payment::updateAll(['amount' => $amount], ['id' => $existing[$dealId]->id]);
            } else {
                $row = new CmsDeal2payment(['cms_deal_id' => $dealId, 'shop_payment_id' => $payment->id]);
                $row->save(false);
                CmsDeal2payment::updateAll(['amount' => $amount], ['id' => $row->id]);
            }
        }
        foreach ($existing as $dealId => $row) {
            if (!isset($byDeal[$dealId]) && $row->amount !== null) {
                CmsDeal2payment::updateAll(['amount' => 0], ['id' => $row->id]);
            }
        }
    }

    /**
     * Записать разноску платежа целиком.
     *
     * @param ShopPayment $payment
     * @param float[]     $amounts shop_bill_id => сумма (> 0)
     * @param string      $source
     * @param bool        $replace отвязать счета не из списка
     * @param int[]       $touched счета, источник которых меняется (по умолчанию — все из списка)
     * @param bool        $checkPayer новые счета — только того же плательщика и видимые сотруднику
     * @return array
     */
    protected function write(ShopPayment $payment, array $amounts, $source, $replace, array $touched = null, $checkPayer = true)
    {
        $this->lock(ShopPayment::tableName(), [$payment->id]);
        $payment->refresh();
        $this->materializeGatewayRefs($payment);
        $links = ShopBill2payment::find()->andWhere(['shop_payment_id' => $payment->id])->indexBy('shop_bill_id')->all();
        // Блокируем все затронутые счета (новые суммы и снимаемые связи) в одном порядке.
        $touchedBillIds = array_unique(array_merge(array_map('intval', array_keys($amounts)), $replace ? array_map('intval', array_keys($links)) : []));
        sort($touchedBillIds);
        $this->lock(ShopBill::tableName(), $touchedBillIds);

        $currency = $this->currency($payment);
        $bills = ShopBill::find()->andWhere(['id' => array_keys($amounts) ?: [0]])->indexBy('id')->all();
        $table = ShopBill::tableName();
        $payer = PaymentBillSuggestion::payerCondition($payment, $table);
        $allowed = $payer ? ShopBill::find()->forManager()->select($table.'.id')->andWhere($payer)->andWhere([$table.'.id' => array_keys($amounts) ?: [0]])->column() : [];
        // Сотрудник меняет только видимые ему счета — и новые, и уже привязанные, и снимаемые.
        if ($checkPayer && isset(\Yii::$app->user) && !\Yii::$app->user->isGuest && $touchedBillIds) {
            $visible = array_map('intval', ShopBill::find()->forManager()->select($table.'.id')->andWhere([$table.'.id' => $touchedBillIds])->column());
            if ($hidden = array_diff($touchedBillIds, $visible)) {
                throw new Exception('Платёж связан со счётом, который вам недоступен (№'.implode(', №', $hidden).'). Разнести его может сотрудник с доступом к этому счёту.');
            }
        }

        $total = 0;
        foreach ($amounts as $billId => $amount) {
            $bill = $bills[$billId] ?? null;
            if (!$bill) {
                throw new Exception('Счёт №'.$billId.' не найден.');
            }
            if ($checkPayer && !isset($links[$billId]) && !in_array($billId, $allowed)) {
                throw new Exception('Счёт №'.$billId.' другого плательщика или недоступен.');
            }
            if (!static::isDirectionAllowed($bill, $payment)) {
                throw new Exception($payment->is_debit
                    ? 'Счёт №'.$billId.' — счёт поставщика: его оплачивает списание, а не поступление.'
                    : 'Платёж — списание: им нельзя оплатить счёт клиента №'.$billId.'.');
            }
            if ((string)$bill->currency_code !== $currency) {
                throw new Exception('Счёт №'.$billId.' в валюте '.$bill->currency_code.', платёж — в '.$currency.'. Разносить можно только в одной валюте.');
            }
            if ($bill->closed_at) {
                throw new Exception('Счёт №'.$billId.' отменён.');
            }
            $remaining = static::billRemaining($bill, $payment->id);
            if ($amount > $remaining + static::EPSILON) {
                throw new Exception('На счёт №'.$billId.' можно отнести не больше '.\Yii::$app->formatter->asDecimal($remaining, 2).' — остаток к оплате.');
            }
            $total += $amount;
        }
        if (static::money($total) > static::money($payment->amount) + static::EPSILON) {
            throw new Exception('Сумма по счетам ('.\Yii::$app->formatter->asDecimal($total, 2).') больше суммы платежа ('.\Yii::$app->formatter->asDecimal($payment->amount, 2).').');
        }

        $touched = $touched === null ? array_keys($amounts) : $touched;
        $userId = isset(\Yii::$app->user) && !\Yii::$app->user->isGuest ? \Yii::$app->user->id : null;
        $removed = [];
        foreach ($links as $billId => $link) {
            if (!isset($amounts[$billId])) {
                if ($replace) {
                    $link->delete();
                    $removed[] = (int)$billId;
                }
                continue;
            }
        }
        foreach ($amounts as $billId => $amount) {
            if (isset($links[$billId])) {
                $link = $links[$billId];
                $values = ['amount' => $amount, 'updated_by' => $userId, 'updated_at' => time()];
                // Источник «онлайн-оплата» сохраняется: это закреплённое назначение.
                if ((in_array($billId, $touched) || $link->source === null) && $link->source !== static::SOURCE_GATEWAY) {
                    $values['source'] = $source;
                }
                ShopBill2payment::updateAll($values, ['id' => $link->id]);
            } else {
                $link = new ShopBill2payment(['shop_bill_id' => $billId, 'shop_payment_id' => $payment->id]);
                $link->save(false);
                ShopBill2payment::updateAll(['amount' => $amount, 'source' => $source], ['id' => $link->id]);
            }
        }

        // Связи без суммы остаются только у счетов вне $amounts при частичной записи.
        $allocated = (float)ShopBill2payment::find()->andWhere(['shop_payment_id' => $payment->id])->sum('COALESCE(amount, 0)');
        // Итог по всем связям платежа (и не затронутым этой записью) не больше платежа.
        if (static::money($allocated) > static::money($payment->amount) + static::EPSILON) {
            throw new Exception('Разнесено бы '.\Yii::$app->formatter->asDecimal($allocated, 2).' — больше суммы платежа '.\Yii::$app->formatter->asDecimal($payment->amount, 2).'. Уменьшите суммы по другим счетам этого платежа.');
        }
        $payment->allocated_amount = static::money($allocated);
        $payment->updateAttributes(['allocated_amount']);

        foreach (ShopBill::find()->andWhere(['id' => array_merge(array_keys($amounts), $removed) ?: [0]])->all() as $bill) {
            $this->recalcBill($bill, in_array($bill->id, $removed) ? $payment->id : null);
        }
        $this->recalcPaymentDeals($payment);

        $result = [
            'payment' => (int)$payment->id,
            'bills'   => $amounts,
            'removed' => $removed,
            'free'    => static::freeAmount($payment),
        ];
        $this->_events[] = new AllocationEvent([
            'name'     => static::EVENT_ALLOCATED,
            'payment'  => $payment,
            'result'   => $result,
        ]);

        return $result;
    }

    /**
     * Связи без суммы у платежа нового режима (выбраны в форме) получают суммы
     * по порядку счетов; если платёж уменьшили — суммы срезаются с новых счетов.
     *
     * @param ShopPayment        $payment
     * @param ShopBill2payment[] $links
     * @param string             $source
     */
    protected function fill(ShopPayment $payment, array $links, $source)
    {
        $this->lock(ShopPayment::tableName(), [$payment->id]);
        $billIds = array_map('intval', array_keys($links));
        sort($billIds);
        $this->lock(ShopBill::tableName(), $billIds);
        $bills = ShopBill::find()->andWhere(['id' => $billIds ?: [0]])->orderBy(['created_at' => SORT_ASC, 'id' => SORT_ASC])->all();

        $known = 0;
        foreach ($links as $link) {
            $known += (float)$link->amount;
        }
        $available = static::money($payment->amount - $known);

        if ($available < 0) {
            foreach (array_reverse($bills) as $bill) {
                $link = $links[$bill->id];
                if ($available >= 0 || !(float)$link->amount) {
                    continue;
                }
                $cut = min((float)$link->amount, -$available);
                $link->amount = static::money((float)$link->amount - $cut);
                ShopBill2payment::updateAll(['amount' => $link->amount], ['id' => $link->id]);
                $available = static::money($available + $cut);
            }
        }

        foreach ($bills as $bill) {
            $link = $links[$bill->id];
            if ($link->amount !== null) {
                continue;
            }
            // Другая валюта или не то направление денег (списание на счёт клиента) — 0.
            $give = ((string)$bill->currency_code === $this->currency($payment) && static::isDirectionAllowed($bill, $payment))
                ? min(static::billRemaining($bill, $payment->id), max(0.0, $available)) : 0;
            $give = static::money($give);
            ShopBill2payment::updateAll(['amount' => $give, 'source' => $link->source ?: $source], ['id' => $link->id]);
            $link->amount = $give;
            $available = static::money($available - $give);
        }

        $allocated = 0;
        foreach ($links as $link) {
            $allocated += (float)$link->amount;
        }
        $payment->allocated_amount = static::money($allocated);
        $payment->updateAttributes(['allocated_amount']);
    }

    /**
     * Счета, оплаченные этим платежом только по ссылке shop_payment_id (старая онлайн-
     * оплата без строки связи), и сколько платёж на них потратил.
     *
     * @param ShopPayment $payment
     * @return float[] shop_bill_id => сумма
     */
    public static function implicitGatewayBills(ShopPayment $payment)
    {
        $result = [];
        $available = static::money($payment->amount);
        $bills = ShopBill::find()
            ->andWhere(['shop_payment_id' => $payment->id])
            ->andWhere(['not exists', ShopBill2payment::find()->alias('ig')->andWhere(new Expression('ig.shop_bill_id = '.ShopBill::tableName().'.id'))->andWhere(['ig.shop_payment_id' => $payment->id])])
            ->orderBy(['id' => SORT_ASC])
            ->all();
        foreach ($bills as $bill) {
            $give = static::money(min($available, (float)$bill->amount));
            $result[(int)$bill->id] = $give;
            $available = max(0.0, static::money($available - $give));
        }

        return $result;
    }

    /**
     * Старую онлайн-оплату (только ссылка shop_payment_id) записать обычной связью с
     * суммой: иначе разноска не видит, что деньги платежа уже ушли на этот счёт, и
     * отдаёт их второй раз.
     *
     * @param ShopPayment $payment
     */
    protected function materializeGatewayRefs(ShopPayment $payment)
    {
        if (!static::isReady()) {
            return;
        }
        foreach (static::implicitGatewayBills($payment) as $billId => $amount) {
            $link = new ShopBill2payment(['shop_bill_id' => $billId, 'shop_payment_id' => $payment->id]);
            $link->save(false);
            ShopBill2payment::updateAll(['amount' => $amount, 'source' => static::SOURCE_GATEWAY], ['id' => $link->id]);
        }
    }

    /**
     * @param ShopPayment $payment
     * @return float[] текущая разноска платежа: shop_bill_id => сумма
     */
    protected function currentMap(ShopPayment $payment)
    {
        $map = [];
        foreach (ShopBill2payment::find()->andWhere(['shop_payment_id' => $payment->id])->all() as $link) {
            $map[(int)$link->shop_bill_id] = $link->amount === null ? static::money($payment->amount) : static::money($link->amount);
        }

        return $map;
    }

    /**
     * Выполнить операцию один раз по ключу события.
     *
     * @param string           $eventKey
     * @param string           $action
     * @param ShopPayment|null $payment
     * @param ShopBill|null    $bill
     * @param callable         $callback
     * @return array
     */
    protected function operation($eventKey, $action, $payment, $bill, callable $callback)
    {
        $eventKey = trim((string)$eventKey);
        if ($eventKey === '' || mb_strlen($eventKey) > 191) {
            throw new Exception('Нужен ключ события разноски (до 191 символа).');
        }

        return $this->transaction(function () use ($eventKey, $action, $payment, $bill, $callback) {
            if ($payment) {
                $this->lock(ShopPayment::tableName(), [$payment->id]);
            }
            if ($done = ShopPaymentAllocationOp::find()->andWhere(['event_key' => $eventKey])->one()) {
                $result = $done->result ? Json::decode($done->result) : [];
                $result['repeated'] = true;
                return $result;
            }

            $result = $callback();

            $op = new ShopPaymentAllocationOp([
                'event_key'       => $eventKey,
                'action'          => $action,
                'shop_payment_id' => $payment ? $payment->id : null,
                'shop_bill_id'    => $bill ? $bill->id : null,
                'result'          => Json::encode($result),
            ]);
            if (!$op->save()) {
                throw new Exception('Не удалось записать операцию разноски: '.implode(' ', $op->getFirstErrors()));
            }
            // «Платёж разнесён» привязан к записи этой операции: откат (предпросмотр
            // API) уберёт запись, и событие не уйдёт.
            foreach ($this->_events as $event) {
                if ($event->name === static::EVENT_ALLOCATED && !$event->eventKey) {
                    $event->eventKey = $eventKey;
                }
            }

            return $result;
        });
    }

    /**
     * Транзакция; события уходят после её успешного завершения.
     *
     * @param callable $callback
     * @return mixed
     */
    protected function transaction(callable $callback)
    {
        $db = ShopPayment::getDb();
        $transaction = $db->beginTransaction();
        static::$_lockingReads++;
        try {
            $result = $callback();
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            $this->_events = [];
            throw $e;
        } finally {
            static::$_lockingReads--;
        }

        $events = $this->_events;
        $this->_events = [];
        if (!$events) {
            return $result;
        }

        if (!$db->getTransaction()) {
            static::dispatch($events);
        } else {
            // Внешняя транзакция (сохранение платежа, подсказка): события — после
            // её фиксации, при откате — никаких.
            static::$_pending = array_merge(static::$_pending, $events);
            if (!static::$_listening) {
                static::$_listening = true;
                $db->on(Connection::EVENT_COMMIT_TRANSACTION, [static::class, 'flushPending']);
                $db->on(Connection::EVENT_ROLLBACK_TRANSACTION, [static::class, 'dropPending']);
            }
        }

        return $result;
    }

    /**
     * @var AllocationEvent[] события, ждущие фиксации внешней транзакции
     */
    private static $_pending = [];
    private static $_listening = false;

    /**
     * @internal обработчик фиксации внешней транзакции
     */
    public static function flushPending()
    {
        $events = static::$_pending;
        static::$_pending = [];
        static::dispatch($events);
    }

    /**
     * @internal обработчик отката внешней транзакции
     */
    public static function dropPending()
    {
        static::$_pending = [];
    }

    /**
     * @param AllocationEvent[] $events
     */
    protected static function dispatch(array $events)
    {
        foreach ($events as $event) {
            // Операция могла быть отменена откатом точки сохранения внутри внешней
            // транзакции: доставляем только переходы, чья запись в журнале сохранилась.
            if (static::isReady() && (!$event->eventKey || !ShopPaymentAllocationOp::find()->andWhere(['event_key' => $event->eventKey])->exists())) {
                continue;
            }
            Event::trigger(static::class, $event->name, $event);
        }
    }

    /**
     * @param string $table
     * @param int[]  $ids
     */
    protected function lock($table, array $ids)
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) {
            return;
        }
        $db = ShopPayment::getDb();
        $db->createCommand('SELECT id FROM '.$db->quoteTableName($table).' WHERE id IN ('.implode(',', $ids).') FOR UPDATE')->execute();
    }

    /**
     * @param ShopPayment $payment
     * @return string
     */
    protected function currency(ShopPayment $payment)
    {
        return (string)$payment->currency_code ?: (string)\Yii::$app->money->currencyCode;
    }
}
