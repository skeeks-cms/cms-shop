<?php

namespace skeeks\cms\shop\blocks;

use skeeks\cms\models\CmsTree;
use skeeks\cms\shop\helpers\ProductCounts;
use skeeks\cms\shop\models\ShopBrand;
use skeeks\cms\shop\models\ShopCmsContentElement;
use skeeks\cms\shop\models\ShopCollection;
use skeeks\cms\shop\models\ShopCollectionSticker;
use skeeks\siteblocks\source\ContentRecords;
use skeeks\siteblocks\source\Files;
use skeeks\siteblocks\source\Param;
use skeeks\siteblocks\source\SourceContext;
use skeeks\siteblocks\template\Type;
use yii\db\Query;

/** Коллекции в блоке сайта: <sx-block type="collection" sort="popular" limit="10" view="collections-slider"></sx-block>. */
final class CollectionSource extends ReferenceSource
{
    private const IMAGES = 20;

    public function title(): string
    {
        return 'Коллекции товаров: фото, метки, бренд, число товаров. Выгружать и вписывать их вручную не нужно: блок сам берёт те, у которых есть товары, показанные сейчас на этом сайте';
    }

    public function params(): array
    {
        return ['brand' => Param::code('Бренд: код, номер или current — открытый, а на странице коллекции — её бренд', ['brand', 'collection'])]
            + $this->listParams('Порядок: own — поле «Сортировка», затем название; popular — чаще смотрят; new — новые; name — по алфавиту; products — где больше товаров. Не указан — own, а у ids — как перечислены',
                ['own', 'popular', 'new', 'name', 'products'], 'image', 'Только коллекции с фото');
    }

    public function type(?array $params, SourceContext $context): Type
    {
        $count = 'Число товаров коллекции — item.products_count';
        $price = 'Цен у коллекции нет: они у товаров, блок type="product" с параметром collection';

        return Type::object('shop_collection', [
            'id' => Type::int()->about('Номер', '40'),
            'code' => Type::string()->about('Код', 'oslo'),
            'name' => Type::string()->about('Название', 'Осло'),
            'url' => Type::url()->about('Адрес страницы коллекции', '/oslo-c40'),
            'image' => Type::image()->about('Главное фото; пусто — его нет. Только с фото — параметр has="image"'),
            'images' => Type::list(Type::image())->about('Все фото, главное — первым'),
            'intro' => Type::html()->about('Краткое описание'),
            'labels' => Type::list(Type::object('collection_label', ['id' => Type::int()->about('Номер, для класса CSS', '3'), 'text' => Type::string()->about('Подпись', 'Новинка'), 'color' => Type::string()->about('Цвет из настроек метки', '#ff0000')]))->about('Метки (стикеры) коллекции'),
            'brand' => Type::link('brand', self::linkFields('Логотип') + ['country' => Type::string()->about('Страна словом', 'Италия')])->about('Бренд; пусто — бренд выключен или его товаров на этом сайте нет'),
            'products_count' => Type::int()->about('Сколько товаров коллекции показано сейчас на этом сайте; обновляется раз в несколько минут', '24'),
        ])->about('Коллекция')->hints(array_fill_keys(['photo', 'picture', 'img', 'logo'], 'Фото — item.image, все — item.images')
            + array_fill_keys(['count', 'products', 'total', 'quantity', 'goods', 'product_count', 'total_products'], $count)
            + array_fill_keys(['stickers', 'badges', 'tags'], 'Метки — item.labels')
            + array_fill_keys(['price', 'min_price', 'price_from', 'old_price'], $price)
            + array_fill_keys(['description', 'text', 'description_short'], 'Краткое описание — item.intro')
            + ['title' => 'Название — item.name', 'link' => 'Адрес — item.url', 'country' => 'Страна — item.brand.country', 'views' => 'Просмотры не выводятся, порядок по ним — sort="popular"']);
    }

    protected function model(): string
    {
        return ShopCollection::class;
    }

    protected function directoryColumns(string $sort, array $params): array
    {
        return [...(['own' => ['priority', 'name'], 'name' => ['name'], 'new' => ['created_at']][$sort] ?? []), ...(isset($params['has']) ? ['cms_image_id'] : []), ...(isset($params['brand']) ? ['shop_brand_id'] : [])];
    }

    protected function orders(): array
    {
        return [
            'own' => ['t.priority' => SORT_ASC, 't.name' => SORT_ASC, 't.id' => SORT_ASC],
            'popular' => ['t.show_counter' => SORT_DESC, 't.id' => SORT_DESC],
            'new' => ['t.created_at' => SORT_DESC, 't.id' => SORT_DESC],
            'name' => ['t.name' => SORT_ASC, 't.id' => SORT_ASC],
        ];
    }

    protected function filter(Query $query, array $params): void
    {
        if (isset($params['has'])) {
            $query->andWhere(['>', 't.cms_image_id', 0]);
        }
        if (isset($params['brand'])) {
            $query->andWhere(['t.shop_brand_id' => ShownProducts::find(ShopBrand::class, $params['brand'], 'Бренда', 'брендов', 'brand')]);
        }
    }

    protected function products(ProductCounts $counts): array
    {
        return $counts->collections();
    }

    protected function inSection(ProductCounts $counts, int $sectionId): array
    {
        return $counts->collectionsIn($sectionId);
    }

    protected function words(): array
    {
        return ['collection', 'Коллекций', 'Эти коллекции'];
    }

    protected function content(array $ids, SourceContext $context): array
    {
        $rows = self::plain(ShopCollection::tableName(), ['id', 'code', 'name', 'cms_image_id', 'shop_brand_id', ...($context->uses('intro') ? ['description_short'] : [])], $ids);
        $brands = $context->uses('brand') ? self::plain(ShopBrand::tableName(), ['id', 'code', 'name', 'is_active', 'logo_image_id', 'country_alpha2'], array_filter(array_column($rows, 'shop_brand_id'))) : [];

        return [$rows, $brands, $context->uses('brand.country') ? self::countries(array_column($brands, 'country_alpha2')) : [], $context->uses('labels') ? $this->labels($ids) : [],
            $context->uses('images') ? (new Query)->select(['l.shop_collection_id', 'l.storage_file_id', 'f.priority'])->from(['l' => '{{%shop_collection2image}}'])->innerJoin(['f' => '{{%cms_storage_file}}'], 'f.id = l.storage_file_id')
                ->where(['l.shop_collection_id' => $ids])->orderBy(['l.id' => SORT_ASC])->all(\Yii::$app->db) : []];
    }

    public function rows(array $ids, SourceContext $context, string $path = '', ?array $models = null): array
    {
        $uses = fn (string $field) => $context->uses(ContentRecords::join($path, $field));
        $models ??= ShopCollection::find()->andWhere(['id' => $ids])->indexBy('id')->all();
        $more = $uses('images') && $models ? Files::linked('{{%shop_collection2image}}', 'shop_collection_id', $ids, self::IMAGES, $context) : [];
        $files = Files::load([...($uses('image') || $uses('images') ? array_map(fn ($model) => $model->cms_image_id, array_values($models)) : []), ...array_merge(...array_values($more))]);
        $labels = $uses('labels') && $models ? $this->labels($ids) : [];
        $brands = $uses('brand') ? $this->brands(array_map(fn ($model) => (int)$model->shop_brand_id, $models), $context, $path) : [];
        $products = $path === '' || $uses('products_count') ? $this->counts($context)->collections() : [];

        return array_map(function ($model) use ($context, $uses, $files, $more, $labels, $brands, $products) {
            $id = (int)$model->id;
            $image = fn ($file) => $context->image($files[(int)$file] ?? null, (string)$model->name, (string)$model->code);

            return [
                'id' => $id, 'code' => $model->code, 'name' => (string)$model->name, 'url' => (string)$model->getUrl(),
                'image' => $uses('image') ? $image($model->cms_image_id) : null,
                'images' => $uses('images') ? array_slice(array_values(array_filter(array_map($image, array_unique([(int)$model->cms_image_id, ...($more[$id] ?? [])])))), 0, self::IMAGES) : [],
                'intro' => $uses('intro') ? $context->html($model->description_short) : null,
                'labels' => $labels[$id] ?? [],
                'brand' => $brands[(int)$model->shop_brand_id] ?? null,
                'products_count' => $products[$id] ?? 0,
            ];
        }, $models);
    }

    /** Раздел в режиме «Коллекции», страница бренда и главная: в разделе режим включён настройкой, у бренда — если он включён хоть в одном его разделе. */
    public function listPages(SourceContext $context, ?CmsTree $section): array
    {
        $trees = CmsTree::find()->andWhere(['cms_site_id' => (int)$context->site->id, 'active' => 'Y', 'shop_has_collections' => 1])->orderBy(['level' => SORT_ASC, 'priority' => SORT_ASC, 'id' => SORT_ASC]);
        if ($section) {
            $trees->andWhere(['or', ['id' => $section->id], ['like', 'pids', $section->pids.'/%', false]]);
        }
        $pages = [];
        foreach ($trees->limit(20)->all() as $tree) {
            if ($this->inSection($this->counts($context), (int)$tree->id)) {
                $pages[] = SectionLists::page('раздел в режиме «Коллекции»', $tree, '?sx-catalog-view=collection');
                break;
            }
        }
        // У бренда режим есть, если он включён в разделе самого товара: разделы выше тема не смотрит.
        $element = ShopCmsContentElement::tableName();
        $product = $section ? null : ShownProducts::query($context)->andWhere(["$element.tree_id" => (new Query)->select('id')->from(CmsTree::tableName())->where(['cms_site_id' => (int)$context->site->id, 'active' => 'Y', 'shop_has_collections' => 1])])
            ->andWhere(['shopProduct.brand_id' => (new Query)->select('id')->from(ShopBrand::tableName())->where(['is_active' => 1])])->orderBy(["$element.id" => SORT_ASC])->limit(1)->one();
        $brand = $product ? ShopBrand::findOne($product->shopProduct->brand_id) : null;
        $brand && $pages[] = ['why' => 'страница бренда, режим «Коллекции»', 'object' => null, 'id' => null, 'name' => (string)$brand->name, 'url' => $brand->getUrl(true).'?sx-catalog-view=collection'];
        $home = $section ? null : SectionLists::pageOf('home', $context);
        $home && $pages[] = SectionLists::page('главная: популярные и новые коллекции', $home);

        return $pages;
    }

    /** @return array<int, array> коллекция => метки по порядку */
    private function labels(array $ids): array
    {
        $result = [];
        foreach ((new Query)->select(['collection' => 'l.shop_collection_id', 's.id', 'text' => 's.name', 's.color'])->from(['l' => '{{%shop_collection2sticker}}'])
            ->innerJoin(['s' => ShopCollectionSticker::tableName()], 's.id = l.shop_collection_sticker_id')->where(['l.shop_collection_id' => $ids])
            ->orderBy(['s.priority' => SORT_ASC, 's.id' => SORT_ASC])->all(\Yii::$app->db) as $row) {
            $result[(int)$row['collection']][] = ['id' => (int)$row['id'], 'text' => (string)$row['text'], 'color' => (string)$row['color']];
        }

        return $result;
    }

    /**
     * Действующие бренды, у которых на этом сайте есть показанные товары: чужих нет и по связи. Коллекцию, которую автор сам поставил в поле, это правило
     * не касается, и её бренд тоже.
     *
     * @return array<int, array>
     */
    private function brands(array $ids, SourceContext $context, string $path): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        $ids = $path === '' ? array_values(array_intersect($ids, array_keys($this->counts($context)->brands()))) : $ids;
        $models = $ids ? ShopBrand::find()->andWhere(['id' => $ids, 'is_active' => 1])->indexBy('id')->all() : [];
        $countries = $context->uses(ContentRecords::join($path, 'brand.country')) ? self::countries(array_map(fn ($model) => $model->country_alpha2, $models)) : [];
        $links = self::links($models, ContentRecords::join($path, 'brand'), 'logo_image_id', $context, true);
        foreach ($links as $id => $link) {
            $links[$id]['country'] = $countries[$models[$id]->country_alpha2] ?? null;
        }

        return $links;
    }
}
