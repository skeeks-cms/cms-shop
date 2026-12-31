<?php

namespace skeeks\cms\shop\blocks;

use skeeks\cms\shop\models\ShopBrand;
use skeeks\siteblocks\source\SourceContext;
use yii\db\ActiveRecord;

/** Своя страница бренда: BrandController::actionView(). */
final class BrandPages extends RecordPages
{
    protected function code(): string
    {
        return 'brand';
    }

    protected function model(): string
    {
        return ShopBrand::class;
    }

    protected function words(): array
    {
        return ['бренд', 'Бренд', 'страницу бренда', 'Бренда', 'Брендов'];
    }

    protected function more(): array
    {
        return ['sections' => BrandSections::type()];
    }

    protected function moreValues(ActiveRecord $record, SourceContext $context, bool $isShown): array
    {
        return ['sections' => fn () => BrandSections::rows($record, $context, $isShown)];
    }

    protected function moreAdvice(): array
    {
        return ['sections' => 'Ссылок на разделы с товарами бренда на странице не будет, а у штатной они есть: по ним ходят посетители и поисковики. Выведите список: {% for link in item.sections %}<a href="{{ link.url }}" title="{{ link.title }}">{{ link.name }}</a>{% endfor %}'];
    }

    protected function moreHints(): array
    {
        return array_fill_keys(['categories', 'trees', 'links', 'filters'], 'Ссылки на разделы с товарами бренда — item.sections');
    }

    public function pageExample(): string
    {
        return '<div class="container">{% part "breadcrumbs" %}<h1>{{ item.name }}</h1>{% if item.sections.size > 0 %}<ul>{% for link in item.sections %}<li><a href="{{ link.url }}" title="{{ link.title }}">{{ link.name }}</a></li>{% endfor %}</ul>{% endif %}</div>'
            .'{% part "catalog" %}<div class="container">{% part "text" %}</div>{% part "schema" %}';
    }

    public function imageColumn(): string
    {
        return 'logo_image_id';
    }
}
