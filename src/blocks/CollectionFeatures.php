<?php

namespace skeeks\cms\shop\blocks;

use skeeks\cms\models\CmsContentElement;
use skeeks\cms\models\CmsContentElementProperty;
use skeeks\cms\models\CmsContentProperty;
use skeeks\cms\models\CmsContentPropertyEnum;
use skeeks\cms\measure\models\CmsMeasure;
use skeeks\cms\relatedProperties\PropertyType;
use skeeks\cms\shop\helpers\CatalogProducts;
use skeeks\cms\shop\models\ShopCmsContentElement;
use skeeks\cms\shop\models\ShopCollection;
use skeeks\siteblocks\html\VisibleText;
use skeeks\siteblocks\template\Type;
use yii\db\Expression;
use yii\db\Query;

/** Характеристики товаров коллекции на её своей странице: item.features. Подписи, значения и порядок — те же, что выводит вид темы. */
final class CollectionFeatures
{
    /** Их не выводит и вид темы: у каждого товара свой артикул, а коллекция и так названа. */
    private const SKIP = ['collection', 'sku'];

    public static function type(): Type
    {
        return Type::list(Type::object('collection_feature', [
            'code' => Type::string()->about('Код характеристики', 'color'),
            'name' => Type::string()->about('Подпись', 'Цвет'),
            'value' => Type::string()->about('Все значения через запятую, с единицей измерения', 'белый, серый'),
            'values' => Type::list(Type::string())->about('Те же значения по одному, без единицы'),
            'unit' => Type::string()->about('Единица измерения', 'см'),
        ]))->about('Характеристики товаров коллекции: code, name, value (все значения через запятую с единицей), values (по одному), unit');
    }

    public static function rows(ShopCollection $collection): array
    {
        $db = \Yii::$app->db;
        $products = CatalogProducts::ofCollectionPage((int)$collection->id)->select([ShopCmsContentElement::tableName().'.id']);
        $values = [];
        foreach (CmsContentElementProperty::find()->select(['property_id', 'value', 'value_enum' => new Expression('MAX(value_enum)')])->andWhere(['element_id' => $products])
            ->groupBy(['property_id', 'value'])->orderBy(['property_id' => SORT_ASC, 'value' => SORT_ASC])->asArray()->all() as $row) {
            $values[(int)$row['property_id']][] = $row;
        }
        if (!$values) {
            return [];
        }
        $properties = (new Query)->select(['id', 'code', 'name', 'property_type', 'cms_measure_code'])->from(CmsContentProperty::tableName())->where(['id' => array_keys($values)])->andWhere(['not in', 'code', self::SKIP])
            ->orderBy(['priority' => SORT_ASC, 'id' => SORT_ASC])->all($db);
        // Значение списка и ссылка хранятся номерами: названия всех полей читаются двумя запросами.
        $names = [];
        foreach ([PropertyType::CODE_ELEMENT => [CmsContentElement::tableName(), 'name'], PropertyType::CODE_LIST => [CmsContentPropertyEnum::tableName(), 'value']] as $kind => [$table, $column]) {
            $ids = [];
            foreach ($properties as $property) {
                $property['property_type'] === $kind && array_push($ids, ...array_column($values[(int)$property['id']], 'value_enum'));
            }
            $ids = array_values(array_unique(array_filter($ids)));
            $names[$kind] = $ids ? (new Query)->select([$column, 'id'])->from($table)->where(['id' => $ids])->orderBy(['id' => SORT_ASC])->indexBy('id')->column($db) : [];
        }
        $codes = array_values(array_unique(array_filter(array_column($properties, 'cms_measure_code'))));
        $units = $codes ? (new Query)->select(['symbol', 'code'])->from(CmsMeasure::tableName())->where(['code' => $codes])->indexBy('code')->column($db) : [];

        $rows = [];
        foreach ($properties as $property) {
            $own = $values[(int)$property['id']];
            $list = match ($property['property_type']) {
                PropertyType::CODE_ELEMENT, PropertyType::CODE_LIST => array_values(array_intersect_key($names[$property['property_type']], array_flip(array_filter(array_column($own, 'value_enum'))))),
                PropertyType::CODE_NUMBER, PropertyType::CODE_STRING => array_column($own, 'value'),
                default => [], // да/нет, файл, раздел: вид темы оставляет от них пустую строку
            };
            $list = array_values(array_filter(array_map(self::text(...), $list), fn ($text) => $text !== ''));
            $unit = trim((string)($units[$property['cms_measure_code']] ?? ''));
            $list && $rows[] = ['code' => (string)$property['code'], 'name' => self::text($property['name']), 'value' => implode(', ', $list).($unit === '' ? '' : " $unit"), 'values' => $list, 'unit' => $unit ?: null];
        }

        return $rows;
    }

    /** Вид темы выводит значение как HTML. Здесь это строка: берётся то, что из него увидел бы посетитель. */
    private static function text(?string $value): string
    {
        return strpbrk((string)$value, '<&') === false ? trim((string)$value) : VisibleText::of((string)$value);
    }
}
