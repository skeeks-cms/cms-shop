<?php
/**
 * @author Semenov Alexander <semenov@skeeks.com>
 * @link https://skeeks.com/
 * @copyright 2010 SkeekS
 */

use yii\db\Migration;

/**
 * П4б. Суммы распределения платежей по счетам.
 *
 * Только добавление: пустая сумма у старых связей означает «весь платёж, как раньше»,
 * история не пересчитывается.
 * - shop_bill2payment.amount — сколько из платежа пошло на счёт, source — кто разнёс;
 * - shop_bill.paid_amount — итог оплаты счёта (кеш службы разноски);
 * - shop_payment.allocated_amount — сколько из платежа разнесено (NULL — платёж по старым правилам);
 * - shop_bill_item.cms_deal_id — к какой услуге относится строка счёта;
 * - shop_payment_allocation_op — журнал операций разноски с уникальным ключом события.
 */
class m261130_120000__payment_allocation extends Migration
{
    public function safeUp()
    {
        $this->addColumn('{{%shop_bill2payment}}', 'amount', $this->decimal(19, 4)->null()->comment('Сумма из платежа на счёт'));
        $this->addColumn('{{%shop_bill2payment}}', 'source', $this->string(16)->null()->comment('Кто разнёс'));
        $this->addColumn('{{%shop_bill2payment}}', 'updated_by', $this->integer()->null());
        $this->addColumn('{{%shop_bill2payment}}', 'updated_at', $this->integer()->null());

        $this->addColumn('{{%shop_bill}}', 'paid_amount', $this->decimal(19, 4)->null()->comment('Оплачено по счёту'));
        $this->addColumn('{{%shop_payment}}', 'allocated_amount', $this->decimal(19, 4)->null()->comment('Разнесено из платежа'));

        $this->addColumn('{{%shop_bill_item}}', 'cms_deal_id', $this->integer()->null()->comment('Услуга'));
        $this->createIndex('shop_bill_item__cms_deal_id', '{{%shop_bill_item}}', 'cms_deal_id');
        if ($this->db->getTableSchema('{{%cms_deal}}', true)) {
            $this->addForeignKey('shop_bill_item__cms_deal_id', '{{%shop_bill_item}}', 'cms_deal_id', '{{%cms_deal}}', 'id', 'SET NULL', 'SET NULL');
        }

        $this->createTable('{{%shop_payment_allocation_op}}', [
            'id'              => $this->primaryKey(),
            'created_by'      => $this->integer()->null(),
            'created_at'      => $this->integer()->null(),
            'event_key'       => $this->string(191)->notNull(),
            'action'          => $this->string(32)->notNull(),
            'shop_payment_id' => $this->integer()->null(),
            'shop_bill_id'    => $this->integer()->null(),
            'result'          => $this->text()->null(),
        ], "CHARACTER SET utf8 COLLATE utf8_general_ci ENGINE=InnoDB COMMENT='Операции разноски платежей'");
        $this->createIndex('shop_payment_allocation_op__event_key', '{{%shop_payment_allocation_op}}', 'event_key', true);
        $this->createIndex('shop_payment_allocation_op__shop_payment_id', '{{%shop_payment_allocation_op}}', 'shop_payment_id');
        $this->createIndex('shop_payment_allocation_op__shop_bill_id', '{{%shop_payment_allocation_op}}', 'shop_bill_id');
        $this->addForeignKey('shop_payment_allocation_op__shop_payment_id', '{{%shop_payment_allocation_op}}', 'shop_payment_id', '{{%shop_payment}}', 'id', 'SET NULL', 'SET NULL');
        $this->addForeignKey('shop_payment_allocation_op__shop_bill_id', '{{%shop_payment_allocation_op}}', 'shop_bill_id', '{{%shop_bill}}', 'id', 'SET NULL', 'SET NULL');
        $this->addForeignKey('shop_payment_allocation_op__created_by', '{{%shop_payment_allocation_op}}', 'created_by', '{{%cms_user}}', 'id', 'SET NULL', 'SET NULL');
    }

    public function safeDown()
    {
        // После первой разноски суммами откат превратил бы каждую связь платежа во
        // «весь платёж в этот счёт» (старые правила) — платёж 100 ₽ на счета 60 и 40
        // закрыл бы оба полностью. Такой откат не делаем: схема не меняется.
        $allocated = (int)(new \yii\db\Query())
            ->from('{{%shop_bill2payment}}')
            ->where(['not', ['amount' => null]])
            ->count('*', $this->db);
        if ($allocated) {
            throw new \yii\base\Exception('Откат невозможен: у '.$allocated.' связей счёт↔платёж уже есть суммы разноски, по старым правилам они стали бы «весь платёж в каждый счёт». Схема не изменена.');
        }

        $this->dropTable('{{%shop_payment_allocation_op}}');
        if ($this->db->getTableSchema('{{%shop_bill_item}}', true)->foreignKeys['shop_bill_item__cms_deal_id'] ?? null) {
            $this->dropForeignKey('shop_bill_item__cms_deal_id', '{{%shop_bill_item}}');
        }
        $this->dropIndex('shop_bill_item__cms_deal_id', '{{%shop_bill_item}}');
        $this->dropColumn('{{%shop_bill_item}}', 'cms_deal_id');
        $this->dropColumn('{{%shop_payment}}', 'allocated_amount');
        $this->dropColumn('{{%shop_bill}}', 'paid_amount');
        $this->dropColumn('{{%shop_bill2payment}}', 'updated_at');
        $this->dropColumn('{{%shop_bill2payment}}', 'updated_by');
        $this->dropColumn('{{%shop_bill2payment}}', 'source');
        $this->dropColumn('{{%shop_bill2payment}}', 'amount');
    }
}
