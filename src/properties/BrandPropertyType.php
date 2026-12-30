<?php

namespace skeeks\cms\shop\properties;

use skeeks\cms\shop\models\ShopBrand;
use yii\db\Query;

/** Дополнительное поле «Бренд»: дилер с его брендами, статья о бренде. */
class BrandPropertyType extends ReferencePropertyType
{
    /** Своя буква вида: см. ReferencePropertyType. */
    const CODE = 'V';

    public $code = self::CODE;

    public static function modelClass(): string
    {
        return ShopBrand::class;
    }

    protected static function words(): array
    {
        return ['Бренд', 'бренд', 'Брендов', 'не найден', 'shop_brand_list'];
    }

    protected static function captions(array $ids): array
    {
        $rows = (new Query)->select(['id', 'name', 'is_active'])->from(ShopBrand::tableName())->where(['id' => $ids])->indexBy('id')->all(ShopBrand::getDb());

        return array_map(fn ($row) => $row['name'].($row['is_active'] ? '' : ' (выключен)'), $rows);
    }
}
