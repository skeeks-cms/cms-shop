<?php

namespace skeeks\cms\shop\blocks;

use skeeks\cms\controllers\SavedFilterController;
use skeeks\cms\models\CmsTree;
use skeeks\cms\shop\helpers\PageInserts;
use skeeks\cms\shop\helpers\ProductCard;
use skeeks\cms\shop\models\ShopBrand;
use skeeks\cms\shop\models\ShopCmsContentElement;
use skeeks\cms\shop\models\ShopCollection;
use skeeks\siteblocks\BlockError;
use skeeks\siteblocks\source\InsertPlaces;
use skeeks\siteblocks\source\Properties;
use skeeks\siteblocks\source\Sections;
use skeeks\siteblocks\source\SourceContext;
use yii\base\Theme;
use yii\db\ActiveRecord;
use yii\db\Expression;
use yii\helpers\Url;

/** Места вставок на страницах магазина и условия их показа: params['siteBlocks']['insertPlaces'] пакета skeeks/cms-site-blocks. Точки вывода — у темы, PageInserts. */
final class ShopInserts implements InsertPlaces
{
    private const STOCK = [ProductCard::IN_STOCK, ProductCard::ON_ORDER, ProductCard::OUT_OF_STOCK];

    /** @var array<int, string|null> товар => наличие: за показ страницы его спрашивают не раз */
    private $stock = [];

    public function insertPlaces(): array
    {
        $product = ['source' => 'product', 'when' => ['section', 'brand', 'stock', 'filter-*']];
        $catalog = ['source' => '', 'when' => ['section', 'brand']];

        return [
            PageInserts::PRODUCT_PRICE  => ['title' => 'товар: в колонке с ценой, под кнопкой корзины, кодом и ссылками на бренд', 'isReloaded' => true] + $product,
            PageInserts::PRODUCT_TEXT   => ['title' => 'товар: под характеристиками и описанием', 'isReloaded' => true] + $product, // у вида minimal оно в той же колонке
            PageInserts::PRODUCT_END    => ['title' => 'товар: в конце страницы'] + $product,
            PageInserts::CATALOG_TOP    => ['title' => 'раздел, подборка, бренд, коллекция: над списком; список пуст — вставки нет'] + $catalog,
            PageInserts::CATALOG_BOTTOM => ['title' => 'раздел, подборка, бренд, коллекция: под списком; список пуст — вставки нет'] + $catalog,
            PageInserts::CATALOG_AD     => ['title' => 'рекламная карточка внутри списка товаров или коллекций; список пуст — карточки нет', 'isGrid' => true] + $catalog,
            PageInserts::SEARCH_EMPTY   => ['title' => 'поиск, где товаров не нашлось', 'source' => '', 'when' => []],
            PageInserts::NOT_FOUND      => ['title' => 'страница 404', 'source' => '', 'when' => []],
        ];
    }

    public function storedWhen(array $when, SourceContext $context): array
    {
        $result = [];
        foreach ($when as $name => $values) {
            if ($name === 'section') {
                $result[$name] = array_map(fn ($ref) => (int)Sections::find($ref, (int)$context->site->id)->id, $values);
            } elseif ($name === 'brand') {
                $result[$name] = array_map(fn ($ref) => ShownProducts::find(ShopBrand::class, (string)$ref, 'Бренда', 'брендов', 'brand'), $values);
            } elseif ($name === 'stock') {
                if ($unknown = array_diff($values, self::STOCK)) {
                    throw new BlockError('param.value', 'Условие stock: '.implode(', ', $unknown).' — такого наличия нет, есть: '.implode(', ', self::STOCK));
                }
                $result[$name] = $values;
            } else {
                $this->assertFilter(substr($name, 7), $values, $context);
                $result[$name] = $values;
            }
            $result[$name] = array_values(array_unique($result[$name]));
        }

        return $result;
    }

    /** Поле есть, по нему отбирают, и такое значение у списка бывает: опечатка молча спрятала бы вставку навсегда. */
    private function assertFilter(string $name, array $values, SourceContext $context): void
    {
        $this->matches([0], $name, $values, $context);
        $properties = $this->properties($context);
        $code = current(array_filter(array_keys($properties->ofKinds(['enum'])), fn ($code) => strcasecmp((string)$code, $name) === 0));
        if ($code !== false && ($unknown = array_udiff($values, $options = $properties->options((string)$code), $this->enumCodes((string)$code, $context), fn ($a, $b) => strcasecmp(mb_strtolower((string)$a), mb_strtolower((string)$b))))) {
            throw new BlockError('param.value', "Условие filter-$name: значения «".implode('», «', $unknown).'» у поля нет, есть: '.implode(', ', array_slice($options, 0, 30)));
        }
    }

    private function enumCodes(string $code, SourceContext $context): array
    {
        return \skeeks\cms\models\CmsContentPropertyEnum::find()->select('code')->andWhere(['property_id' => $this->properties($context)->about($code)['ids']])->andWhere(['not', ['code' => null]])->column();
    }

    private function properties(SourceContext $context): Properties
    {
        return Properties::content((int)$context->site->id, ShownProducts::contentId($context), $context);
    }

    /** @param int[] $ids товар и тот, чьим вариантом он продаётся */
    private function matches(array $ids, string $name, array $values, SourceContext $context): bool
    {
        $table = ShopCmsContentElement::tableName();
        $query = ShopCmsContentElement::find()->andWhere(["$table.id" => $ids]);
        $this->properties($context)->filter($query, "$table.id", $name, $values, $context);

        return $query->exists();
    }

    public function writtenWhen(array $when, SourceContext $context): array
    {
        $written = [];
        $problem = null;
        foreach ($when as $name => $values) {
            if ($name === 'section') {
                $found = CmsTree::find()->select(['id', 'dir', 'code', 'active'])->andWhere(['id' => $values, 'cms_site_id' => $context->site->id])->indexBy('id')->all();
                $written[$name] = implode('|', array_map(fn ($id) => isset($found[$id]) ? (string)($found[$id]->dir ?: $id) : (string)$id, $values));
                $problem ??= $found ? null : 'раздела '.$this->numbers($values).' на сайте уже нет';
            } elseif ($name === 'brand') {
                $found = ShopBrand::find()->andWhere(['id' => $values])->indexBy('id')->all();
                // Код у брендов бывает и одинаковым: тогда его место занимает номер.
                $codes = array_count_values(array_map(fn ($brand) => mb_strtolower((string)$brand->code), $found));
                $written[$name] = implode('|', array_map(fn ($id) => isset($found[$id]) && (string)$found[$id]->code !== '' && $codes[mb_strtolower((string)$found[$id]->code)] === 1 ? (string)$found[$id]->code : (string)$id, $values));
                $problem ??= array_filter($found, fn ($brand) => $brand->is_active) ? null : ($found ? 'бренд выключен' : 'бренда '.$this->numbers($values).' в магазине уже нет');
            } else {
                $written[$name] = implode('|', $values);
                if ($name !== 'stock') {
                    try {
                        $this->matches([0], substr($name, 7), $values, $context);
                    } catch (BlockError $error) {
                        $problem ??= $error->getMessage();
                    }
                }
            }
        }

        return [$written, $problem];
    }

    private function numbers(array $ids): string
    {
        return '#'.implode(', #', $ids);
    }

    public function isInsertOpen(array $when, ?ActiveRecord $record, SourceContext $context): bool
    {
        $product = $record instanceof ShopCmsContentElement && $record->shopProduct ? $record : null;
        // Раздел, бренд и характеристики — у товара, вариант которого выбран.
        $main = $product && $product->shopProduct->isOfferProduct && $product->shopProduct->shopProductWhithOffers ? $product->shopProduct->shopProductWhithOffers->cmsContentElement : $product;
        foreach ($when as $name => $values) {
            try {
                $isMet = match (true) {
                    $name === 'section' => (bool)array_intersect($values, $this->sections($main, $context)),
                    $name === 'brand' => in_array($this->brand($product, $main, $context), $values, true),
                    $name === 'stock' => $product && in_array($this->stock[(int)$product->id] ??= (new ProductCard($product))->getAvailability(), $values, true),
                    default => $product && $this->matches(array_values(array_unique([(int)$product->id, (int)$main->id])), substr($name, 7), $values, $context),
                };
            } catch (BlockError $error) {
                $isMet = false; // поля больше нет: вставка молчит, причину называет cms_view_place_list
            }
            if (!$isMet) {
                return false;
            }
        }

        return true;
    }

    /** @return int[] раздел страницы и все над ним */
    private function sections(?ShopCmsContentElement $main, SourceContext $context): array
    {
        $tree = $main ? $main->cmsTree : $context->page->section;

        return $tree ? array_map('intval', explode('/', (string)$tree->pids)) : [];
    }

    private function brand(?ShopCmsContentElement $product, ?ShopCmsContentElement $main, SourceContext $context): int
    {
        if ($product) {
            return (int)($product->shopProduct->brand_id ?: $main->shopProduct->brand_id);
        }
        $controller = \Yii::$app->controller;
        if ($controller instanceof SavedFilterController && $controller->model) {
            return (int)$controller->model->shop_brand_id;
        }

        return (int)$context->page->idOf('brand');
    }

    public function insertRecord(string $source, int $id): ?ActiveRecord
    {
        $model = ShopCmsContentElement::findOne($id);

        return $model && $model->shopProduct ? $model : null;
    }

    public function insertWarnings(string $place, ?Theme $theme): array
    {
        return PageInserts::warnings($place, $theme);
    }

    public function insertPages(string $place, array $when, SourceContext $context): array
    {
        $pages = [];
        $add = function (string $why, ?string $object, $record) use (&$pages) {
            $record && $pages[] = ['why' => $why, 'object' => $object, 'id' => (int)$record->id, 'name' => (string)$record->name, 'url' => (string)$record->getUrl(true)];
        };
        if ($place === PageInserts::SEARCH_EMPTY) {
            return \Yii::$app->has('cmsSearch') ? [['why' => 'поиск, где ничего не нашлось', 'object' => null, 'id' => null, 'name' => null, 'url' => Url::to(['/cmsSearch/result/index', \Yii::$app->cmsSearch->searchQueryParamName => 'ъъъъъ'], true)]] : [];
        }
        if ($place === PageInserts::NOT_FOUND) {
            return [['why' => 'страница, которой нет', 'object' => null, 'id' => null, 'name' => null, 'url' => Url::home(true).'takoj-stranitsy-net']];
        }
        $table = ShopCmsContentElement::tableName();
        $query = ShownProducts::query($context);
        if (isset($when['section'])) {
            $trees = CmsTree::find()->andWhere(['id' => $when['section'], 'cms_site_id' => $context->site->id])->all();
            $query->andWhere(["$table.tree_id" => array_merge([0], ...array_map(fn ($tree) => [(int)$tree->id, ...array_keys(Sections::below($tree))], $trees))]);
        }
        isset($when['brand']) && $query->andWhere(['shopProduct.brand_id' => $when['brand']]);
        foreach ($when as $name => $values) {
            if (strpos($name, 'filter-') === 0) {
                try {
                    $this->properties($context)->filter($query, "$table.id", substr($name, 7), $values, $context);
                } catch (BlockError $error) {
                    return [];
                }
            }
        }
        $query->orderBy(["$table.show_counter" => SORT_DESC, "$table.id" => SORT_DESC]);
        if (strpos($place, 'product-') === 0) {
            foreach ((clone $query)->limit(isset($when['stock']) ? 50 : 1)->all() as $product) {
                if (!isset($when['stock']) || in_array((new ProductCard($product))->getAvailability(), $when['stock'], true)) {
                    $add('страница товара', 'cms_content_element', $product);
                    break;
                }
            }

            return $pages;
        }
        $first = (clone $query)->limit(1)->one();
        $brand = $first && $first->shopProduct->brand_id ? ShopBrand::findOne(['id' => $first->shopProduct->brand_id, 'is_active' => 1]) : null;
        if (!isset($when['brand'])) {
            $add('раздел с товарами', 'cms_tree', $first ? $first->cmsTree : null);
        }
        if (!isset($when['section'])) {
            $add('страница бренда', null, $brand);
            $collection = ShopCollection::find()->andWhere(['is_active' => 1])->andFilterWhere(['shop_brand_id' => $when['brand'] ?? null])
                ->andWhere(['exists', (new \yii\db\Query)->select(new Expression('1'))->from('{{%shop_product2collection}} l')->innerJoin(['e' => $table], 'e.id = l.shop_product_id')->andWhere('l.shop_collection_id = '.ShopCollection::tableName().'.id')->andWhere(['e.cms_site_id' => $context->site->id, 'e.active' => 'Y'])])
                ->orderBy(['id' => SORT_ASC])->limit(1)->one();
            $add('страница коллекции', null, $collection);
        }

        return $pages;
    }
}
