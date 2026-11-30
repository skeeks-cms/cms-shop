<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\shop\models;

/**
 * Операция разноски платежа: защита от повторов по ключу события и журнал.
 *
 * @property int         $id
 * @property int|null    $created_by
 * @property int|null    $created_at
 * @property string      $event_key
 * @property string      $action
 * @property int|null    $shop_payment_id
 * @property int|null    $shop_bill_id
 * @property string|null $result JSON итога операции
 */
class ShopPaymentAllocationOp extends \skeeks\cms\base\ActiveRecord
{
    public static function tableName()
    {
        return '{{%shop_payment_allocation_op}}';
    }

    public function rules()
    {
        return [
            [['event_key', 'action'], 'required'],
            [['event_key'], 'string', 'max' => 191],
            [['action'], 'string', 'max' => 32],
            [['shop_payment_id', 'shop_bill_id'], 'integer'],
            [['result'], 'string'],
        ];
    }
}
