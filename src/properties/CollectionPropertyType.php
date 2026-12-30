<?php

namespace skeeks\cms\shop\properties;

use skeeks\cms\shop\models\ShopBrand;
use skeeks\cms\shop\models\ShopCollection;
use yii\db\Query;

/** Дополнительное поле «Коллекция»: статья о коллекции, работа с её товарами. */
class CollectionPropertyType extends ReferencePropertyType
{
    /** Своя буква вида: см. ReferencePropertyType. */
    const CODE = 'C';

    public $code = self::CODE;

    public static function modelClass(): string
    {
        return ShopCollection::class;
    }

    protected static function words(): array
    {
        return ['Коллекция', 'коллекция', 'Коллекций', 'не найдена', 'shop_collection_list'];
    }

    /** Одинаковые названия у коллекций разных брендов — обычное дело: в выборе их различает бренд. */
    protected static function captions(array $ids): array
    {
        $rows = (new Query)->select(['c.id', 'c.name', 'c.is_active', 'brand' => 'b.name'])->from(['c' => ShopCollection::tableName()])
            ->leftJoin(['b' => ShopBrand::tableName()], 'b.id = c.shop_brand_id')->where(['c.id' => $ids])->indexBy('id')->all(ShopCollection::getDb());

        return array_map(fn ($row) => $row['name'].($row['brand'] !== null ? " — {$row['brand']}" : '').($row['is_active'] ? '' : ' (выключена)'), $rows);
    }
}
