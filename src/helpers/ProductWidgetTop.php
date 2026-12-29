<?php

namespace skeeks\cms\shop\helpers;

use skeeks\cms\shop\models\ShopCmsContentElement;
use yii\data\ActiveDataProvider;

/**
 * «Популярные» и «новые» товары слайдера без перебора всего каталога.
 *
 * База сортирует все подходящие товары сайта ради первых пятнадцати. Здесь запрос блока остаётся прежним, к нему добавляется
 * список номеров, найденных тем же запросом среди верхних записей таблицы: граница — значение порядка у записи номер WINDOW,
 * она читается из индекса. Набралось нужное число товаров, и все их значения разные — ответ тот же, что у полного запроса,
 * до порядка. Иначе выполняется полный запрос. Номера живут один показ.
 */
class ProductWidgetTop
{
    const WINDOW = 1000;

    public static function narrow($widget)
    {
        $provider = $widget->dataProvider;
        if (!$provider instanceof ActiveDataProvider || $provider->pagination !== false || !$provider->getSort()) {
            return;
        }
        $query = $provider->query;
        $limit = is_numeric($query->limit) ? (int)$query->limit : 0;
        $orders = $provider->getSort()->getOrders();
        $column = (string)key($orders);
        // Только столбцы с индексом и только по убыванию: пустые значения там последние.
        if ($limit < 1 || $limit > 100 || $query->offset || $query->orderBy || count($orders) !== 1 || current($orders) !== SORT_DESC
            || !in_array($column, ['show_counter', 'published_at'], true)) {
            return;
        }
        $table = ShopCmsContentElement::tableName();
        $border = (new \yii\db\Query())->select($column)->from($table)->orderBy([$column => SORT_DESC])
            ->offset(self::WINDOW - 1)->limit(1)->scalar($provider->db ?: ShopCmsContentElement::getDb());
        if (!is_numeric($border)) {
            return; // записей меньше окна: полный запрос и так мал
        }
        $condition = ['>', "$table.$column", (int)$border];

        // На одно значение больше: равные на границе набора тоже видны.
        $probe = clone $query;
        $rows = $probe->select(["$table.id", 'sx_top' => "$table.$column"])->andWhere(['>', "$table.$column", (int)$border])
            ->orderBy(["$table.$column" => SORT_DESC])->limit($limit + 1)
            ->createCommand($provider->db)->queryAll();
        $values = array_column($rows, 'sx_top');
        if (count($rows) > $limit && count(array_unique($values)) === count($rows)) {
            $query->andWhere(["$table.id" => array_map('intval', array_column(array_slice($rows, 0, $limit), 'id'))]);
        }
    }
}
