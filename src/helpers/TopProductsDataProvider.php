<?php

namespace skeeks\cms\shop\helpers;

use skeeks\cms\shop\models\ShopCmsContentElement;
use yii\base\Component;
use yii\data\ActiveDataProvider;
use yii\db\ActiveQuery;

/**
 * «Популярные» и «новые» товары слайдера без перебора всего каталога.
 *
 * База сортирует все подходящие товары сайта ради первых пятнадцати. Здесь тот же запрос сначала ищет их среди верхних записей
 * таблицы: граница — значение порядка у записи номер WINDOW, она читается из индекса. Набралось нужное число товаров, и все их
 * значения разные — это и есть ответ полного запроса, до порядка. Во всех остальных случаях выполняется полный запрос.
 *
 * Решение принимается при загрузке списка, когда шаблон уже закончил менять запрос, порядок, предел и страницы.
 * Сам запрос не меняется: count(), all() и чтение условий в шаблоне работают как с обычным поставщиком.
 */
class TopProductsDataProvider extends ActiveDataProvider
{
    const WINDOW = 1000;

    /**
     * @var bool Последняя загрузка обошлась верхними записями
     */
    private $_isTop = false;

    /**
     * Поставщик с теми же запросом, порядком и страницами. Свой класс проекта, обработчики, поведения и уже загруженный список
     * не подменяются.
     */
    public static function from($provider)
    {
        if (!is_object($provider) || get_class($provider) !== ActiveDataProvider::class) {
            return $provider;
        }
        $values = [];
        for ($class = new \ReflectionClass($provider); $class; $class = $class->getParentClass()) {
            foreach ($class->getProperties() as $property) {
                if (!$property->isStatic() && $property->getDeclaringClass()->getName() === $class->getName()) {
                    $property->setAccessible(true);
                    $value = $property->getValue($provider);
                    if ($value && ($property->getName() === '_models' || $class->getName() === Component::class)) {
                        return $provider;
                    }
                    $values[] = [$property, $value];
                }
            }
        }
        $top = (new \ReflectionClass(static::class))->newInstanceWithoutConstructor();
        foreach ($values as [$property, $value]) {
            $property->setValue($top, $value);
        }

        return $top;
    }

    public function getIsTop()
    {
        return $this->_isTop;
    }

    protected function prepareModels()
    {
        $this->_isTop = false;
        $ids = null;
        try {
            $ids = $this->topIds();
        } catch (\Throwable $e) {
            \Yii::warning($e->getMessage(), __METHOD__);
        }
        if (!$ids) {
            return parent::prepareModels();
        }

        $query = $this->query;
        $this->query = (clone $query)->andWhere([ShopCmsContentElement::tableName().'.id' => $ids]);
        try {
            $models = parent::prepareModels();
        } finally {
            $this->query = $query;
        }
        if (count($models) !== count($ids)) {
            return parent::prepareModels(); // товары изменились между двумя запросами
        }
        $this->_isTop = true;

        return $models;
    }

    /**
     * @return int[]|null номера товаров списка или null, если нужен полный запрос
     */
    private function topIds()
    {
        $query = $this->query;
        if ($this->getPagination() !== false || !($sort = $this->getSort()) || !self::isPlain($query)) {
            return null;
        }
        $orders = $sort->getOrders();
        $column = (string)key($orders);
        // Только столбцы с индексом и только по убыванию: пустые значения там последние.
        if (count($orders) !== 1 || current($orders) !== SORT_DESC || !in_array($column, ['show_counter', 'published_at'], true)) {
            return null;
        }
        $limit = (int)$query->limit;
        $table = ShopCmsContentElement::tableName();
        $db = $this->db ?: ShopCmsContentElement::getDb();
        $border = self::border($column, $db);
        if ($border === null) {
            return null; // записей меньше окна: полный запрос и так мал
        }
        // На одно значение больше: равные на границе набора тоже видны.
        $rows = (clone $query)->select(["$table.id", 'sx_top' => "$table.$column"])->andWhere(['>', "$table.$column", $border])
            ->orderBy(["$table.$column" => SORT_DESC])->limit($limit + 1)
            ->createCommand($db)->queryAll();
        if (count($rows) <= $limit || count(array_unique(array_column($rows, 'sx_top'))) !== count($rows)) {
            return null;
        }

        return array_map('intval', array_column(array_slice($rows, 0, $limit), 'id'));
    }

    /**
     * Значение порядка у записи номер WINDOW: выше него — верхние записи таблицы, читается из индекса.
     *
     * @return int|null null — записей меньше
     */
    public static function border($column, $db)
    {
        $border = (new \yii\db\Query())->select($column)->from(ShopCmsContentElement::tableName())->orderBy([$column => SORT_DESC])->offset(self::WINDOW - 1)->limit(1)->scalar($db);

        return is_numeric($border) ? (int)$border : null;
    }

    /**
     * Запрос из одних условий и соединений: всё, что меняет строки ответа иначе, сокращать нельзя.
     */
    private static function isPlain($query)
    {
        if (!$query instanceof ActiveQuery || !is_a($query->modelClass, ShopCmsContentElement::class, true)
            || $query->primaryModel || $query->via || $query->sql || $query->on || $query->emulateExecution) {
            return false;
        }
        foreach (['selectOption', 'distinct', 'having', 'union', 'withQueries', 'orderBy', 'indexBy', 'asArray'] as $property) {
            if (!empty($query->{$property})) {
                return false;
            }
        }
        // count() и exists() в шаблоне сами записывают в запрос его же таблицу и все её столбцы
        $table = ShopCmsContentElement::tableName();
        if (($query->from && $query->from !== [$table]) || ($query->select && $query->select !== ["$table.*"])) {
            return false;
        }
        // offset(0) и offset(-1) — «без сдвига»
        if (!($query->offset === null || (is_numeric($query->offset) && $query->offset <= 0))) {
            return false;
        }
        if (!is_numeric($query->limit) || $query->limit < 1 || $query->limit > 100 || (int)$query->limit != $query->limit) {
            return false;
        }

        return $query->groupBy === ["$table.id"];
    }
}
