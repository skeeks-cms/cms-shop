<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 * @author Semenov Alexander <semenov@skeeks.com>
 */

namespace skeeks\cms\shop\queryFilter;

use skeeks\cms\eavqueryfilter\CmsEavQueryFilterHandler;
use skeeks\cms\models\CmsContentElement;
use skeeks\cms\models\CmsContentElementProperty;
use skeeks\cms\models\CmsContentPropertyEnum;
use skeeks\cms\relatedProperties\PropertyType;
use skeeks\cms\shop\models\ShopCmsContentElement;
use skeeks\cms\shop\models\ShopProduct;
use yii\db\ActiveQuery;
use yii\db\Expression;
use yii\db\Query;

/**
 * @author Semenov Alexander <semenov@skeeks.com>
 */
class ShopEavQueryFilterHandler extends CmsEavQueryFilterHandler
{

    public function getElementIds()
    {
        if ($this->_elementIds === null) {
            $this->_baseQuery->with = [];
            $this->_baseQuery->select(['cms_content_element.id as id']);

            $this->_elementIds = [];

            if ($ids = $this->_baseQuery->column()) {
                if ($ids) {
                    $string_ids = implode(",", $ids);
                    $this->elementIds = $ids;
                }
            }
        }

        return $this->_elementIds;
    }

    /**
     * @param $query
     * @return $this
     */
    /*public function initRPByQuery($query)
    {
        if ($rps = $query->all()) {
            foreach ($rps as $rp) {
                $this->_rpInit($rp);
            }
        }

        /**
         * @var $query \yii\db\ActiveQuery
        $query = clone $this->baseQuery;
        $query->with = [];
        $query->select(['cms_content_element.id as id']);

        $this->elementIds = [];
        if ($ids = $query->column()) {
            if ($ids) {
                $string_ids = implode(",", $ids);
                $this->elementIds = $ids;
            } else {
                $this->elementIds = [];
            }
        }

        return $this;
    }*/


    /** С какого числа товаров варианты списков дешевле проверять по одному значению, чем собирать со всех товаров. */
    const MANY_PRODUCTS = 600;

    /**
     * Какие значения списков есть у товаров раздела.
     *
     * В большом разделе общий запрос перебирает все характеристики всех товаров ради сотни вариантов. Здесь вопрос обратный: есть ли у значения хоть
     * один товар из раздела — ответ находится по индексу с первых строк. Ничего не хранится, поэтому правка товара видна сразу, а от посетителя
     * варианты не зависят, как и раньше: в базовом запросе нет ни цен, ни наличия. В небольшом разделе общий запрос и так быстр.
     */
    protected function _getListEnums($property_id = null)
    {
        $ids = $this->_listEnums === null ? $this->manyProductIds() : null;
        $properties = $ids ? $this->propertyIds(PropertyType::CODE_LIST) : [];
        if ($properties) {
            $has = (new Query())->select(new Expression('1'))->from(['ccep' => CmsContentElementProperty::tableName()])
                ->andWhere('ccep.value_enum_id = enum.id')->andWhere('ccep.property_id = enum.property_id')
                ->andWhere(['ccep.element_id' => $ids]);
            $rows = (new Query())->select(['enum.id', 'enum.property_id', 'enum.value'])->from(['enum' => CmsContentPropertyEnum::tableName()])
                ->andWhere(['enum.property_id' => $properties])->andWhere(['exists', $has])
                // id — чтобы одинаковые подписи не менялись местами
                ->orderBy(['enum.value' => SORT_ASC, 'enum.id' => SORT_ASC])->all();
            $this->_listEnums = [];
            foreach ($rows as $row) {
                $this->_listEnums[$row['property_id']][$row['id']] = $row['value'];
            }
        }

        return parent::_getListEnums($property_id);
    }

    /** Границы числовых характеристик: те же, что у общего запроса, но товары берутся списком, без второго соединения с таблицей записей. */
    public function _getMinMaxValues($property_id = null)
    {
        $ids = $this->_minMaxValues === null ? $this->manyProductIds() : null;
        $properties = $ids ? $this->propertyIds(PropertyType::CODE_NUMBER) : [];
        if ($properties) {
            $this->_minMaxValues = (new Query())
                ->select(['max' => new Expression('MAX(ccep.value_enum)'), 'min' => new Expression('MIN(ccep.value_enum)'), 'property_id' => 'ccep.property_id'])
                ->from(['ccep' => CmsContentElementProperty::tableName()])
                ->andWhere(['ccep.element_id' => $ids])->andWhere(['ccep.property_id' => $properties])
                ->groupBy(['ccep.property_id'])->indexBy('property_id')->all();
        }

        return parent::_getMinMaxValues($property_id);
    }

    /** @return int[]|null номера товаров большого раздела; null — раздел невелик или товары заданы не списком */
    private function manyProductIds()
    {
        $ids = $this->elementIds;

        return is_array($ids) && count($ids) >= self::MANY_PRODUCTS ? array_map('intval', $ids) : null;
    }

    private function propertyIds($type)
    {
        $ids = [];
        foreach ($this->_rps as $property) {
            if ($property->property_type == $type) {
                $ids[] = (int)$property->id;
            }
        }

        return $ids;
    }

    /**
     * Элемент подходит сам или через дочерний элемент (товарное предложение).
     *
     * Родители подходящих дочерних элементов выбираются подзапросом, без JOIN
     * childrenContentElements: JOIN размножал строки товара по числу предложений
     * и мешал MariaDB использовать индексы во внешних запросах (подсчёт товаров,
     * список коллекций сохранённого фильтра).
     */
    protected function _applyToQuery(ActiveQuery $activeQuery, $unionQuery) {
        $parentsQuery = (new Query())
            ->select(['childrenContentElements.parent_content_element_id'])
            ->from(['childrenContentElements' => CmsContentElement::tableName()])
            ->andWhere(['in', 'childrenContentElements.id', $unionQuery]);

        $activeQuery->andWhere([
            'or',
            ['in', CmsContentElement::tableName().'.id', $unionQuery],
            ['in', CmsContentElement::tableName().'.id', $parentsQuery],
        ]);
    }
}