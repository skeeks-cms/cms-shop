<?php

namespace skeeks\cms\shop\blocks;

use skeeks\cms\models\CmsTree;
use skeeks\cms\shop\models\ShopBrand;
use skeeks\cms\shop\models\ShopCollection;
use skeeks\cms\shop\models\ShopSite;
use skeeks\siteblocks\cache\DataTags;
use skeeks\siteblocks\source\CacheRule;
use skeeks\siteblocks\source\ItemList;
use skeeks\siteblocks\source\Sections;
use skeeks\siteblocks\source\SectionSource;
use skeeks\siteblocks\source\SourceContext;
use skeeks\siteblocks\source\SourceInterface;
use skeeks\siteblocks\template\Type;
use yii\db\Expression;
use yii\db\Query;

/** Показатели магазина одним элементом: <sx-block type="stats" view="shop-numbers"></sx-block>. Считается только то, что посетитель может открыть. */
final class StatsSource implements SourceInterface
{
    private $isRefreshed = false;

    public function title(): string
    {
        return 'Показатели магазина: сколько сейчас товаров, брендов, коллекций и разделов каталога. Один элемент; вписывать числа вручную не нужно';
    }

    public function params(): array
    {
        return [];
    }

    public function type(?array $params, SourceContext $context): Type
    {
        return Type::object('stats', [
            'products' => Type::int()->about('Товаров, которые магазин сейчас показывает; товар с вариантами — один', '1240'),
            'brands' => Type::int()->about('Брендов, у которых есть такие товары', '35'),
            'collections' => Type::int()->about('Коллекций, в которых есть такие товары', '80'),
            'sections' => Type::int()->about('Разделов каталога, в которых есть такие товары, вместе с подразделами', '46'),
        ])->about('Показатели')->hints(array_fill_keys(['products_count', 'goods', 'total', 'count'], 'Товаров — item.products') + ['brands_count' => 'Брендов — item.brands', 'collections_count' => 'Коллекций — item.collections', 'categories' => 'Разделов — item.sections', 'sections_count' => 'Разделов — item.sections']);
    }

    public function load(array $params, SourceContext $context): ItemList
    {
        $counts = ShownProducts::counts($context);
        // Товаров нет — нет и блока: «в магазине 0 товаров» никому не нужно.
        $item = $counts->total() ? [
            'products' => $counts->total(),
            'brands' => $context->uses('brands') ? self::active(ShopBrand::tableName(), $counts->brands()) : 0,
            'collections' => $context->uses('collections') ? self::active(ShopCollection::tableName(), $counts->collections()) : 0,
            'sections' => $context->uses('sections') ? self::catalog($counts->sections(), $context) : 0,
        ] : null;

        return new ItemList($item ? [$item] : [], ['stats'], $counts->until());
    }

    public function cache(array $params, SourceContext $context): ?CacheRule
    {
        $this->isRefreshed = $this->isRefreshed || ProductSignature::refreshSettings();
        $key = ShownProducts::key($context);

        return $key === null ? null : new CacheRule([DataTags::schema(), DataTags::tree((int)$context->site->id), (new ShopBrand)->getTableCacheTag(), (new ShopCollection)->getTableCacheTag(), (new ShopSite)->getTableCacheTag()], md5(serialize($key)));
    }

    public function placeScopes(array $params, SourceContext $context): array
    {
        return [];
    }

    private static function active(string $table, array $shown): int
    {
        return $shown ? (int)(new Query)->from($table)->where(['is_active' => 1])->andWhere(new Expression('id IN ('.implode(',', array_keys($shown)).')'))->count('*', \Yii::$app->db) : 0;
    }

    /** Разделы внутри каталога, до которых ведут действующие: сам каталог и главная страница — не разделы. */
    private static function catalog(array $shown, SourceContext $context): int
    {
        $siteId = (int)$context->site->id;
        $id = (int)\Yii::$app->skeeks->site->shopSite->catalog_cms_tree_id;
        $root = $id ? CmsTree::find()->select(['id', 'pid', 'pids', 'level', 'cms_site_id'])->andWhere(['id' => $id, 'cms_site_id' => $siteId])->one() : null;
        $root = $root ?: SectionSource::root($siteId);

        return $root ? count(array_intersect_key(Sections::below($root), $shown)) : 0;
    }
}
