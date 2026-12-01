<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\shop\payment;

use skeeks\cms\models\CmsContractor;
use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\shop\models\ShopBill2payment;
use skeeks\cms\shop\models\ShopDocument;
use skeeks\cms\shop\models\ShopDocument2bill;
use skeeks\cms\shop\models\ShopPayment;
use skeeks\cms\shop\models\ShopPaymentAllocationOp;
use yii\base\Exception;
use yii\db\Expression;
use yii\helpers\Json;

/**
 * Плательщик счёта = плательщик оплаты (решение владельца 01.12.2026).
 *
 * Плательщик счёта — sender_contractor_id; из него берутся покупатель в актах и
 * УПД (ShopDocument::createFromBill). Плательщик входящего платежа —
 * sender_contractor_id платежа. Платёж «распознан», если контрагент указан и это
 * не банк-посредник: перевод с карты физлица приходит с ИНН банка, и в выписке
 * контрагент выглядит как «ПАО СБЕРБАНК//ФИО//ИНН//адрес//». По нераспознанному
 * платежу проверка молчит.
 *
 * Одна проверка для всех мест: выставление счёта (плательщик по умолчанию и
 * предупреждение), привязка платежа (разноска, подсказка, онлайн-оплата, API),
 * документ из счёта, фильтр списка счетов.
 */
class PayerCheck
{
    /**
     * Контрагент — банк-посредник перевода (плательщик не распознан).
     *
     * @param CmsContractor|null $contractor
     * @return bool
     */
    public static function isIntermediary($contractor)
    {
        return $contractor && strpos((string)$contractor->name, '//') !== false;
    }

    /**
     * Распознанный плательщик входящего платежа или null.
     *
     * @param ShopPayment $payment
     * @return CmsContractor|null
     */
    public static function paymentPayer(ShopPayment $payment)
    {
        if (!$payment->is_debit || !$payment->sender_contractor_id) {
            return null;
        }
        $contractor = $payment->senderContractor;

        // Наше юрлицо плательщиком клиента не бывает: это ошибка в выписке.
        return $contractor && !static::isIntermediary($contractor) && !$contractor->is_our ? $contractor : null;
    }

    /**
     * Есть ли у счёта действующие документы (акт, УПД и т.п., не отменённые).
     *
     * @param ShopBill $bill
     * @return bool
     */
    public static function hasDocuments(ShopBill $bill)
    {
        return ShopDocument2bill::find()
            ->innerJoin(['d' => ShopDocument::tableName()], 'd.id = '.ShopDocument2bill::tableName().'.shop_document_id')
            ->andWhere([ShopDocument2bill::tableName().'.shop_bill_id' => $bill->id])
            ->andWhere(['<>', 'd.status', ShopDocument::STATUS_CANCELED])
            ->exists();
    }

    /**
     * Условие «у счёта есть действующие документы» для запроса счетов.
     *
     * @param string $billTable
     * @return array
     */
    public static function documentsCondition($billTable)
    {
        $sub = ShopDocument2bill::find()->alias('pd_db')
            ->select(new Expression('1'))
            ->innerJoin(['pd_d' => ShopDocument::tableName()], 'pd_d.id = pd_db.shop_document_id')
            ->andWhere(new Expression('pd_db.shop_bill_id = '.$billTable.'.id'))
            ->andWhere(['<>', 'pd_d.status', ShopDocument::STATUS_CANCELED]);

        return ['exists', $sub];
    }

    /**
     * Расхождение плательщика счёта и платежа.
     *
     * @param ShopBill    $bill
     * @param ShopPayment $payment
     * @return array|null ['payer' => CmsContractor из платежа, 'billPayer' => CmsContractor|null, 'hasDocuments' => bool]
     */
    public static function mismatch(ShopBill $bill, ShopPayment $payment)
    {
        $payer = static::paymentPayer($payment);
        if (!$payer || (int)$bill->sender_contractor_id === (int)$payer->id) {
            return null;
        }

        return [
            'payer'        => $payer,
            'billPayer'    => $bill->senderContractor,
            'hasDocuments' => static::hasDocuments($bill),
            'payment'      => $payment,
        ];
    }

    /**
     * Расхождения счёта со всеми привязанными входящими платежами (по одному на плательщика).
     *
     * @param ShopBill $bill
     * @return array[] см. mismatch()
     */
    public static function billMismatches(ShopBill $bill)
    {
        $result = [];
        $payments = $bill->payments;
        // Старая онлайн-оплата без строки связи — только ссылка shop_payment_id.
        if ($bill->shop_payment_id && !in_array((int)$bill->shop_payment_id, array_map('intval', array_column($payments, 'id')), true)
            && ($gateway = ShopPayment::findOne($bill->shop_payment_id))
        ) {
            $payments[] = $gateway;
        }
        foreach ($payments as $payment) {
            if ($m = static::mismatch($bill, $payment)) {
                $result[(int)$m['payer']->id] = $m;
            }
        }

        return array_values($result);
    }

    /**
     * Условие «плательщик счёта не совпадает с оплатой» для запроса счетов.
     *
     * @param string $billTable имя или псевдоним таблицы счетов в запросе
     * @return array
     */
    public static function mismatchCondition($billTable)
    {
        // Фактические платежи счёта: строки связи и старая онлайн-оплата по shop_payment_id.
        $sub = ShopPayment::find()->alias('pm_p')
            ->select(new Expression('1'))
            ->innerJoin(['pm_c' => CmsContractor::tableName()], 'pm_c.id = pm_p.sender_contractor_id')
            ->andWhere(['or',
                new Expression('pm_p.id = '.$billTable.'.shop_payment_id'),
                new Expression('EXISTS (SELECT 1 FROM '.ShopBill2payment::tableName().' pm_bp WHERE pm_bp.shop_payment_id = pm_p.id AND pm_bp.shop_bill_id = '.$billTable.'.id)'),
            ])
            ->andWhere(['pm_p.is_debit' => 1])
            ->andWhere(['not like', 'pm_c.name', '//'])
            ->andWhere(['pm_c.is_our' => 0])
            ->andWhere(new Expression('('.$billTable.'.sender_contractor_id IS NULL OR '.$billTable.'.sender_contractor_id <> pm_p.sender_contractor_id)'));

        return ['exists', $sub];
    }

    /**
     * Контрагенты клиента, которые платили, — последний платёж первым.
     *
     * @param int|null $companyId
     * @param int|null $userId клиент без компании
     * @return array[] ['contractor' => CmsContractor, 'paid_at' => int]
     */
    public static function recentPayers($companyId, $userId = null)
    {
        $table = ShopPayment::tableName();
        $query = ShopPayment::find()
            ->select(['sender_contractor_id', 'last' => new Expression('MAX(COALESCE('.$table.'.operation_at, '.$table.'.created_at))')])
            ->andWhere([$table.'.is_debit' => 1])
            ->andWhere(['not', [$table.'.sender_contractor_id' => null]])
            ->groupBy('sender_contractor_id')
            ->orderBy(['last' => SORT_DESC])
            ->asArray();
        if ($companyId) {
            $query->andWhere([$table.'.cms_company_id' => $companyId]);
        } elseif ($userId) {
            $query->andWhere([$table.'.cms_company_id' => null, $table.'.cms_user_id' => $userId]);
        } else {
            return [];
        }

        $rows = $query->all();
        $contractors = CmsContractor::find()->andWhere(['id' => array_column($rows, 'sender_contractor_id') ?: [0]])->indexBy('id')->all();
        $result = [];
        foreach ($rows as $row) {
            $contractor = $contractors[(int)$row['sender_contractor_id']] ?? null;
            if ($contractor && !static::isIntermediary($contractor) && !$contractor->is_our) {
                $result[] = ['contractor' => $contractor, 'paid_at' => (int)$row['last']];
            }
        }

        return $result;
    }

    /**
     * Плательщик по умолчанию для нового счёта: кто платил последним из
     * допустимых контрагентов клиента.
     *
     * @param int|null $companyId
     * @param int|null $userId
     * @param int[]    $allowedIds контрагенты, доступные в счёте (пусто — любые)
     * @return CmsContractor|null
     */
    public static function defaultPayer($companyId, $userId = null, array $allowedIds = [])
    {
        foreach (static::recentPayers($companyId, $userId) as $row) {
            if (!$allowedIds || in_array((int)$row['contractor']->id, array_map('intval', $allowedIds), true)) {
                return $row['contractor'];
            }
        }

        return null;
    }

    /**
     * Предупреждение при выборе плательщика счёта: выбран тот, кто ни разу не
     * платил, хотя другие юрлица клиента платили.
     *
     * @param ShopBill $bill
     * @return string|null
     */
    public static function billPayerWarning(ShopBill $bill)
    {
        $recent = static::recentPayers($bill->cms_company_id, $bill->cms_company_id ? null : $bill->cms_user_id);
        if (!$recent || !$bill->sender_contractor_id) {
            return null;
        }
        foreach ($recent as $row) {
            if ((int)$row['contractor']->id === (int)$bill->sender_contractor_id) {
                return null;
            }
        }

        return 'Этот плательщик ещё ни разу не платил. Последние оплаты были от '.static::contractorName($recent[0]['contractor']).'.';
    }

    /**
     * «Сделать плательщиком счёта» контрагента из оплаты. Только без действующих
     * документов: документы уже выставлены на прежнего плательщика.
     *
     * @param ShopBill    $bill
     * @param ShopPayment $payment
     * @param string      $eventKey
     * @return array
     */
    public static function applyPaymentPayer(ShopBill $bill, ShopPayment $payment, $eventKey)
    {
        $db = ShopBill::getDb();
        $tx = $db->beginTransaction();
        try {
            if ($done = ShopPaymentAllocationOp::find()->andWhere(['event_key' => $eventKey])->one()) {
                $tx->commit();
                return ['repeated' => true] + ($done->result ? Json::decode($done->result) : []);
            }
            // Блокировка счёта: смена плательщика и создание документа по нему не идут одновременно.
            $db->createCommand('SELECT id FROM '.$db->quoteTableName(ShopBill::tableName()).' WHERE id = :id FOR UPDATE', [':id' => (int)$bill->id])->execute();
            $bill = ShopBill::findOne($bill->id);
            $payer = static::paymentPayer($payment);
            if (!$payer) {
                throw new Exception('Плательщик платежа не распознан.');
            }
            if ((int)$bill->shop_payment_id !== (int)$payment->id
                && !ShopBill2payment::find()->andWhere(['shop_bill_id' => $bill->id, 'shop_payment_id' => $payment->id])->exists()) {
                throw new Exception('Платёж не привязан к этому счёту.');
            }
            if (static::hasDocuments($bill)) {
                throw new Exception('По счёту уже есть документы на другого плательщика — плательщика счёта не меняем, исправьте документы.');
            }
            $old = $bill->sender_contractor_id;
            $bill->sender_contractor_id = $payer->id;
            // Снимок реквизитов плательщика в счёте (из него печатаются счёт и документы);
            // save(false) обработчики проверки не вызывает.
            $bill->ensureSnapshotData();
            if (!$bill->save(false)) {
                throw new Exception('Не удалось изменить плательщика счёта.');
            }
            $result = ['bill' => (int)$bill->id, 'old_payer' => $old ? (int)$old : null, 'payer' => (int)$payer->id, 'payment' => (int)$payment->id];
            $op = new ShopPaymentAllocationOp([
                'event_key'       => $eventKey,
                'action'          => 'bill-payer',
                'shop_payment_id' => $payment->id,
                'shop_bill_id'    => $bill->id,
                'result'          => Json::encode($result),
            ]);
            $op->save(false);
            $tx->commit();
        } catch (\Throwable $e) {
            $tx->rollBack();
            throw $e;
        }

        return $result;
    }

    /**
     * @param CmsContractor|null $contractor
     * @return string
     */
    public static function contractorName($contractor)
    {
        if (!$contractor) {
            return 'не указан';
        }
        $name = trim((string)$contractor->name) ?: trim($contractor->last_name.' '.$contractor->first_name.' '.$contractor->patronymic);

        return ($name ?: 'контрагент №'.$contractor->id).($contractor->inn ? ', ИНН '.$contractor->inn : '');
    }
}
