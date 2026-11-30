<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\shop\payment;

use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\shop\models\ShopPayment;
use yii\base\Event;

/**
 * Событие службы разноски {@see PaymentAllocator}: счёт оплачен полностью, оплата
 * счёта уменьшилась или платёж разнесён. Приходит после фиксации транзакции.
 *
 * Подписчик (продление услуги П4, уведомления) обязан быть идемпотентным по
 * $eventKey и перечитывать счёт: событие о счёте могло устареть.
 */
class AllocationEvent extends Event
{
    /**
     * @var ShopBill|null
     */
    public $bill;

    /**
     * @var ShopPayment|null
     */
    public $payment;

    /**
     * @var string|null ключ перехода счёта: bill-paid:<счёт>:<paid_at>
     */
    public $eventKey;

    /**
     * @var array|null итог разноски платежа (для EVENT_ALLOCATED)
     */
    public $result;
}
