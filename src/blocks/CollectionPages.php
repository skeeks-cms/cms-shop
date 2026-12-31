<?php

namespace skeeks\cms\shop\blocks;

use skeeks\cms\shop\helpers\CatalogProducts;
use skeeks\cms\shop\helpers\ListSummary;
use skeeks\cms\shop\models\ShopCollection;
use skeeks\siteblocks\html\VisibleText;
use skeeks\siteblocks\source\SourceContext;
use skeeks\siteblocks\template\Type;
use yii\db\ActiveRecord;

/** Своя страница коллекции: CollectionController::actionView(). */
final class CollectionPages extends RecordPages
{
    protected function code(): string
    {
        return 'collection';
    }

    protected function model(): string
    {
        return ShopCollection::class;
    }

    protected function words(): array
    {
        return ['коллекция', 'Коллекция', 'страницу коллекции', 'Коллекции', 'Коллекций'];
    }

    protected function more(): array
    {
        return ['features' => CollectionFeatures::type(),
            'min_price' => Type::string()->about('Наименьшая цена среди показанных товаров коллекции, для этого посетителя, со скидкой и знаком валюты, без «от»; пусто — цены скрыты или их нет', '1 290 ₽')
                ->hints(['' => 'Цена уже посчитана для этого посетителя, считать её в шаблоне не нужно'])];
    }

    protected function moreValues(ActiveRecord $record, SourceContext $context, bool $isShown): array
    {
        return ['features' => fn () => CollectionFeatures::rows($record), 'min_price' => fn () => self::minPrice($record)];
    }

    /** Та же сводка, что над списком штатной страницы. Своя у каждого покупателя: в общий кеш не кладётся. */
    private static function minPrice(ActiveRecord $record): ?string
    {
        $price = (new ListSummary(CatalogProducts::shownOfCollection(CatalogProducts::ofCollectionPage((int)$record->id))))->lowestPrice;

        return $price ? VisibleText::of((string)$price) : null;
    }

    protected function moreAdvice(): array
    {
        return ['features' => 'Характеристик товаров на странице не будет, а у штатной они есть: по ним выбирают и ищут. Выведите список: {% for f in item.features %}<li>{{ f.name }}: {{ f.value }}</li>{% endfor %}',
            'min_price' => 'Цены «от» на странице не будет, а у штатной она есть. Поставьте {% if item.min_price %}от {{ item.min_price }}{% endif %}'];
    }

    protected function moreHints(): array
    {
        return array_fill_keys(['props', 'properties', 'specs', 'characteristics', 'attributes'], 'Характеристики товаров коллекции — item.features') + array_fill_keys(['price', 'price_from', 'lowest_price'], 'Наименьшая цена товаров коллекции — item.min_price');
    }

    /** На странице коллекции current у бренда — её бренд; выключенный посетителю не виден. */
    public function currentId(string $source, ActiveRecord $record): ?int
    {
        return $source === 'brand' ? ($record->brand && $record->brand->is_active ? (int)$record->brand->id : 0) : parent::currentId($source, $record);
    }

    public function pageExample(): string
    {
        return '<div class="container">{% part "breadcrumbs" %}<h1>{{ item.name }}</h1>{% if item.min_price %}<p>Цена товара от {{ item.min_price }}</p>{% endif %}{% if item.features.size > 0 %}<dl>{% for f in item.features %}<div><dt>{{ f.name }}</dt><dd>{{ f.value }}</dd></div>{% endfor %}</dl>{% endif %}</div>'
            .'{% part "catalog" %}<div class="container">{% part "text" %}</div>{% part "schema" %}';
    }

    public function imageColumn(): string
    {
        return 'cms_image_id';
    }
}
