<?php

use yii\db\Migration;

/**
 * «Канал заказа»: где оформлен заказ — корзина сайта, «Купить в 1 клик» на сайте, касса,
 * админка или внешняя система (код системы — external_system, например ycp для «Купить в
 * 1 клик» в Яндексе). Это не «Откуда узнали» (рекламный источник сделки CmsLeadReferral).
 * Старые заказы остаются без канала (NULL).
 */
class m261201_100000__alter_table__shop_order_channel extends Migration
{
    public function safeUp()
    {
        $table = '{{%shop_order}}';
        $schema = $this->db->getTableSchema($table, true);
        if (!$schema->getColumn('channel')) {
            $this->addColumn($table, 'channel', $this->string(16)->null()->comment('Канал заказа: site, one_click, cashier, admin, external'));
        }
        if (!$this->db->getTableSchema($table, true)->getColumn('external_system')) {
            $this->addColumn($table, 'external_system', $this->string(32)->null()->comment('Внешняя система канала external, например ycp'));
        }
        $indexes = $this->db->getSchema()->getTableIndexes($table, true);
        $hasIndex = false;
        foreach ($indexes as $index) {
            if ($index->name === 'shop_order__site_channel') {
                $hasIndex = true;
            }
        }
        if (!$hasIndex) {
            $this->createIndex('shop_order__site_channel', $table, ['cms_site_id', 'channel']);
        }
    }

    public function safeDown()
    {
        $table = '{{%shop_order}}';
        $schema = $this->db->getTableSchema($table, true);
        if ($schema->getColumn('channel')
            && (new \yii\db\Query())->from($table)->andWhere(['not', ['channel' => null]])->exists($this->db)) {
            echo "    > Откат невозможен: у заказов заполнен «Канал заказа». Схема не изменена.\n";
            return false;
        }
        foreach ($this->db->getSchema()->getTableIndexes($table, true) as $index) {
            if ($index->name === 'shop_order__site_channel') {
                $this->dropIndex('shop_order__site_channel', $table);
            }
        }
        if ($this->db->getTableSchema($table, true)->getColumn('external_system')) {
            $this->dropColumn($table, 'external_system');
        }
        if ($this->db->getTableSchema($table, true)->getColumn('channel')) {
            $this->dropColumn($table, 'channel');
        }
    }
}
