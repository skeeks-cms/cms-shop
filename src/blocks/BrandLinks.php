<?php

namespace skeeks\cms\shop\blocks;

use skeeks\cms\models\CmsCountry;
use skeeks\cms\shop\controllers\BrandController;
use skeeks\cms\shop\models\ShopBrand;
use skeeks\siteblocks\source\SourceContext;
use yii\db\Query;

/** Поле «Бренд»: item.props.brand.name, item.props.brands[].logo. */
final class BrandLinks extends ReferenceLinks
{
    public static function name(): string
    {
        return 'brand';
    }

    public function fields(SourceContext $context): array
    {
        $fields = parent::fields($context);

        return ['logo' => $fields['logo']->about('Логотип; пусто — его нет')] + $fields;
    }

    protected function create(): ReferenceSource
    {
        return new BrandSource;
    }

    protected static function model(): string
    {
        return ShopBrand::class;
    }

    protected static function controller(): string
    {
        return BrandController::class;
    }

    protected static function words(): array
    {
        return ['Бренда', 'брендов', 'brand'];
    }

    protected static function columns(): array
    {
        return ['logo' => ['logo_image_id'], 'intro' => ['description_short'], 'country' => ['country_alpha2'], 'site_url' => ['website_url']];
    }

    protected function more(callable $uses, Query $named): array
    {
        return $uses('country') ? [self::sum(CmsCountry::tableName(), [], ['alpha2', 'name'])] : [];
    }
}
