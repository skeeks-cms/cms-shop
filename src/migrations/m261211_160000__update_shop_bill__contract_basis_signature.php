<?php

use skeeks\cms\shop\contract\BillContracts;
use skeeks\cms\shop\models\ShopBill;
use yii\db\Migration;

/**
 * Договоры в CRM, шаг Д1-12 (решение владельца 11.12.2026): основание счёта
 * пересчитывается только при смене клиента счёта, услуг счёта или услуги строки —
 * отпечаток в записи `shop_bill.contract_basis` теперь считается только по ним.
 *
 * Записи, сделанные раньше, хранят прежний отпечаток (со строками целиком). Здесь они
 * переводятся на новый без пересчёта основания — те, у которых счёт с момента записи не
 * менялся (прежний отпечаток совпадает): иначе первая же правка названия или цены
 * строки пересчитала бы основание только из-за смены формулы. Запись, у которой прежний
 * отпечаток не совпал (счёт меняли мимо сохранения счёта), остаётся как есть: её
 * пересчитает следующее сохранение счёта, как было бы и по прежнему правилу.
 *
 * Основание, время записи и перечень договоров не меняются. Повтор ничего не делает.
 * Откат не нужен: прежний код запись с новым отпечатком читает (лишнее поле `v` ему не
 * мешает) и пересчитает её при следующем сохранении счёта.
 */
class m261211_160000__update_shop_bill__contract_basis_signature extends Migration
{
    public function safeUp()
    {
        $table = ShopBill::tableName();
        if (!$this->db->getTableSchema($table, true)->getColumn(BillContracts::COLUMN)) {
            return;
        }
        $query = ShopBill::find()->andWhere(['not', [BillContracts::COLUMN => null]])->andWhere(['not like', BillContracts::COLUMN, '"v":'])->orderBy(['id' => SORT_ASC]);
        $upgraded = 0;
        foreach ($query->each(100, $this->db) as $bill) {
            $upgraded += BillContracts::upgrade($bill) ? 1 : 0;
        }
        if (!$this->compact) {
            echo "    > shop_bill.contract_basis: переведено на новый отпечаток записей — ".$upgraded."\n";
        }
    }

    public function safeDown()
    {
        return true;
    }
}
