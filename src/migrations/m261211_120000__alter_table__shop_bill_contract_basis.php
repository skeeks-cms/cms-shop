<?php

use yii\db\Migration;

/**
 * Договоры в CRM, шаг Д1-10: основание-договор записывается в счёт при выставлении
 * (`shop_bill.contract_basis`, JSON: когда записано, отпечаток состава счёта, вид
 * основания и по каждому договору — id, вид, номер, дата) и дальше печатается из
 * записи (contract\BillContracts). Счета, выставленные раньше, записи не имеют (NULL):
 * их основание считается по текущему состоянию договоров, как до этого шага.
 */
class m261211_120000__alter_table__shop_bill_contract_basis extends Migration
{
    public function safeUp()
    {
        $table = '{{%shop_bill}}';
        if (!$this->db->getTableSchema($table, true)->getColumn('contract_basis')) {
            $this->addColumn($table, 'contract_basis', $this->text()->null()->comment('Основание-договор, записанное при выставлении счёта (JSON)'));
        }
    }

    public function safeDown()
    {
        $table = '{{%shop_bill}}';
        if ($this->db->getTableSchema($table, true)->getColumn('contract_basis')) {
            // Запись — то, что напечатано в выставленных счетах: без неё основание снова считалось бы по
            // текущему состоянию договоров, и повторный up её не вернёт.
            $recorded = (int)(new \yii\db\Query())->from($table)->where(['not', ['contract_basis' => null]])->count('*', $this->db);
            if ($recorded) {
                throw new \yii\base\Exception('Откат невозможен: он безвозвратно удалит основание, записанное в выставленных счетах ('.$recorded
                    .'). Схема не изменена. Снимите дамп базы; если запись действительно не нужна, очистите колонку вручную и повторите откат.');
            }
            $this->dropColumn($table, 'contract_basis');
        }
    }
}
