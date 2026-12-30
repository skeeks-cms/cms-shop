<?php

namespace skeeks\cms\shop\blocks;

use skeeks\cms\models\CmsCountry;
use skeeks\cms\shop\controllers\CollectionController;
use skeeks\cms\shop\models\ShopBrand;
use skeeks\cms\shop\models\ShopCollection;
use skeeks\cms\shop\models\ShopCollectionSticker;
use skeeks\siteblocks\source\SourceContext;
use yii\db\Query;

/** Поле «Коллекция»: item.props.collection.name, item.props.collections[].brand.name. */
final class CollectionLinks extends ReferenceLinks
{
    public static function name(): string
    {
        return 'collection';
    }

    public function fields(SourceContext $context): array
    {
        $fields = parent::fields($context);

        return ['image' => $fields['image']->about('Главное фото; пусто — его нет'), 'brand' => $fields['brand']->about('Бренд коллекции; пусто — его нет или он выключен')] + $fields;
    }

    protected function create(): ReferenceSource
    {
        return new CollectionSource;
    }

    protected static function model(): string
    {
        return ShopCollection::class;
    }

    protected static function controller(): string
    {
        return CollectionController::class;
    }

    protected static function words(): array
    {
        return ['Коллекции', 'коллекций', 'collection'];
    }

    protected static function columns(): array
    {
        return ['image' => ['cms_image_id'], 'images' => ['cms_image_id'], 'intro' => ['description_short'], 'brand' => ['shop_brand_id']];
    }

    protected function more(callable $uses, Query $named): array
    {
        $brands = (new Query)->select('shop_brand_id')->from(ShopCollection::tableName())->where(['id' => $named]);

        return [
            ...($uses('brand') ? [self::sum(ShopBrand::tableName(), ['id' => $brands], ['is_active', 'code', 'name', 'logo_image_id', 'country_alpha2'])] : []),
            ...($uses('brand.country') ? [self::sum(CmsCountry::tableName(), [], ['alpha2', 'name'])] : []),
            ...($uses('labels') ? [self::sum(ShopCollectionSticker::tableName(), [], ['name', 'color', 'priority']), self::sum('{{%shop_collection2sticker}}', ['shop_collection_id' => $named], ['shop_collection_id', 'shop_collection_sticker_id'])] : []),
            ...($uses('images') ? [self::sum('{{%shop_collection2image}}', ['shop_collection_id' => $named], ['shop_collection_id', 'storage_file_id'])] : []),
        ];
    }
}
