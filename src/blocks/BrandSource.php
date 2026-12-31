<?php

namespace skeeks\cms\shop\blocks;

use skeeks\cms\models\CmsTree;
use skeeks\cms\shop\helpers\ProductCounts;
use skeeks\cms\shop\models\ShopBrand;
use skeeks\cms\shop\models\ShopCollection;
use skeeks\siteblocks\BlockError;
use skeeks\siteblocks\source\ContentRecords;
use skeeks\siteblocks\source\Files;
use skeeks\siteblocks\source\Param;
use skeeks\siteblocks\source\SourceContext;
use skeeks\siteblocks\template\Type;
use yii\db\Query;

/** Бренды в блоке сайта: <sx-block type="brand" has="logo" min-products="3" limit="24" view="brand-logos"></sx-block>. */
final class BrandSource extends ReferenceSource
{
    public function title(): string
    {
        return 'Бренды магазина: логотип, страна, число товаров. Выгружать и вписывать их вручную не нужно: блок сам берёт те, у которых есть товары, показанные сейчас на этом сайте';
    }

    public function params(): array
    {
        return ['country' => Param::code('Страна бренда: код из двух букв, например it')]
            + $this->listParams('Порядок: own — поле «Сортировка», затем название; name — по алфавиту; products — у кого больше товаров. Не указан — own, а у ids — как перечислены. Просмотров у брендов нет, поэтому popular тоже нет: берите products',
                ['own', 'name', 'products'], 'logo', 'Только бренды с логотипом');
    }

    public function type(?array $params, SourceContext $context): Type
    {
        $count = 'Число товаров бренда — item.products_count, коллекций — item.collections_count';

        return Type::object('shop_brand', [
            'id' => Type::int()->about('Номер', '12'),
            'code' => Type::string()->about('Код', 'kerama'),
            'name' => Type::string()->about('Название', 'Kerama Marazzi'),
            'url' => Type::url()->about('Адрес страницы бренда', '/kerama-b12'),
            'logo' => Type::image()->about('Логотип; пусто — его нет. Только с логотипом — параметр has="logo"'),
            'intro' => Type::html()->about('Краткое описание'),
            'country' => Type::string()->about('Страна словом', 'Италия'),
            'site_url' => Type::url()->about('Официальный сайт бренда'),
            'products_count' => Type::int()->about('Сколько товаров бренда показано сейчас на этом сайте, во всех разделах; обновляется раз в несколько минут', '128'),
            'collections_count' => Type::int()->about('Сколько у бренда коллекций с такими товарами', '7'),
        ])->about('Бренд')->hints(array_fill_keys(['image', 'img', 'picture', 'photo', 'logo_image'], 'Логотип — item.logo')
            + array_fill_keys(['count', 'products', 'total', 'quantity', 'goods', 'product_count', 'total_products'], $count)
            + array_fill_keys(['description', 'text', 'description_short'], 'Краткое описание — item.intro')
            + ['collections' => $count, 'title' => 'Название — item.name', 'link' => 'Адрес — item.url', 'website' => 'Сайт бренда — item.site_url', 'website_url' => 'Сайт бренда — item.site_url', 'popular' => 'Просмотров у брендов нет']);
    }

    protected function model(): string
    {
        return ShopBrand::class;
    }

    protected function directoryColumns(string $sort, array $params): array
    {
        return [...(['own' => ['priority', 'name'], 'name' => ['name']][$sort] ?? []), ...(isset($params['has']) ? ['logo_image_id'] : []), ...(isset($params['country']) ? ['country_alpha2'] : [])];
    }

    protected function orders(): array
    {
        return ['own' => ['t.priority' => SORT_ASC, 't.name' => SORT_ASC, 't.id' => SORT_ASC], 'name' => ['t.name' => SORT_ASC, 't.id' => SORT_ASC]];
    }

    protected function filter(Query $query, array $params): void
    {
        if (isset($params['has'])) {
            $query->andWhere(['>', 't.logo_image_id', 0]);
        }
        if (isset($params['country'])) {
            if (!self::countries([$params['country']])) {
                throw new BlockError('country.unknown', "Страны «{$params['country']}» нет. Нужен код из двух букв: it, es, ru");
            }
            $query->andWhere(['t.country_alpha2' => $params['country']]);
        }
    }

    protected function products(ProductCounts $counts): array
    {
        return $counts->brands();
    }

    protected function inSection(ProductCounts $counts, int $sectionId): array
    {
        return $counts->brandsIn($sectionId);
    }

    protected function words(): array
    {
        return ['brand', 'Брендов', 'Эти бренды'];
    }

    protected function content(array $ids, SourceContext $context): array
    {
        $rows = self::plain(ShopBrand::tableName(), ['id', 'code', 'name', 'logo_image_id', 'website_url', 'country_alpha2', ...($context->uses('intro') ? ['description_short'] : [])], $ids);

        return [$rows, $context->uses('country') ? self::countries(array_column($rows, 'country_alpha2')) : []];
    }

    public function rows(array $ids, SourceContext $context, string $path = '', ?array $models = null): array
    {
        $uses = fn (string $field) => $context->uses(ContentRecords::join($path, $field));
        $models ??= ShopBrand::find()->andWhere(['id' => $ids])->indexBy('id')->all();
        $files = $uses('logo') ? Files::load(array_map(fn ($model) => $model->logo_image_id, $models)) : [];
        $countries = $uses('country') ? self::countries(array_map(fn ($model) => $model->country_alpha2, $models)) : [];
        $products = $path === '' || $uses('products_count') ? $this->counts($context)->brands() : [];
        $collections = $uses('collections_count') && $models ? $this->collections($ids, $context) : [];

        return array_map(fn ($model) => [
            'id' => (int)$model->id, 'code' => $model->code, 'name' => (string)$model->name, 'url' => (string)$model->getUrl(),
            'logo' => $context->image($files[(int)$model->logo_image_id] ?? null, (string)$model->name, (string)$model->code, true),
            'intro' => $uses('intro') ? $context->html($model->description_short) : null,
            'country' => $countries[$model->country_alpha2] ?? null,
            'site_url' => $model->website_url,
            'products_count' => $products[(int)$model->id] ?? 0,
            'collections_count' => $collections[(int)$model->id] ?? 0,
        ], $models);
    }

    public function listPages(SourceContext $context, ?CmsTree $section): array
    {
        $tree = SectionLists::pageOf('brands', $context, $section);

        return $tree ? [SectionLists::page('страница всех брендов', $tree)] : [];
    }

    /** @return array<int, int> бренд => сколько у него действующих коллекций с показанными товарами */
    private function collections(array $ids, SourceContext $context): array
    {
        $shown = $this->counts($context)->collections();
        $result = [];
        foreach ((new Query)->select(['id', 'shop_brand_id'])->from(ShopCollection::tableName())->where(['is_active' => 1, 'shop_brand_id' => $ids])->all(\Yii::$app->db) as $row) {
            isset($shown[(int)$row['id']]) && $result[(int)$row['shop_brand_id']] = ($result[(int)$row['shop_brand_id']] ?? 0) + 1;
        }

        return $result;
    }
}
