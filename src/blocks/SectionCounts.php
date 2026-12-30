<?php

namespace skeeks\cms\shop\blocks;

use skeeks\cms\shop\models\ShopSite;
use skeeks\cms\shop\models\ShopStore;
use skeeks\siteblocks\BlockError;
use skeeks\siteblocks\source\FieldSource;
use skeeks\siteblocks\source\SourceContext;
use skeeks\siteblocks\template\Type;

/** Число товаров у раздела сайта: item.products_count в блоках section и menu и у раздела записи. */
final class SectionCounts implements FieldSource
{
    public static function names(): array
    {
        return ['products_count'];
    }

    public function fields(SourceContext $context): array
    {
        try {
            ShownProducts::contentId($context);
        } catch (BlockError $e) { // на сайте нет магазина — нет и поля
            return [];
        }

        return ['products_count' => Type::int()->about('Сколько товаров показано сейчас в этом разделе вместе с подразделами; обновляется раз в несколько минут. Нет товаров — 0, условие пишут так: {% if item.products_count > 0 %}', '128')];
    }

    public function values(array $ids, array $fields, SourceContext $context): array
    {
        ProductSignature::refreshSettings();
        $counts = ShownProducts::counts($context);
        $context->expire($counts->until());
        $sections = $counts->sections();

        return array_map(fn ($id) => ['products_count' => $sections[$id] ?? 0], array_combine($ids, $ids));
    }

    public function tags(array $fields, SourceContext $context): ?array
    {
        return ShownProducts::key($context) === null ? null : [(new ShopSite)->getTableCacheTag(), (new ShopStore)->getTableCacheTag()];
    }
}
