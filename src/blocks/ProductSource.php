<?php

namespace skeeks\cms\shop\blocks;

use skeeks\cms\models\CmsTree;
use skeeks\cms\shop\helpers\ProductCard;
use skeeks\cms\shop\helpers\ProductCardData;
use skeeks\cms\shop\helpers\ListCards;
use skeeks\cms\shop\helpers\TopProductsDataProvider;
use skeeks\cms\shop\models\ShopBrand;
use skeeks\cms\shop\models\ShopCmsContentElement;
use skeeks\cms\shop\models\ShopCollection;
use skeeks\cms\shop\models\ShopProduct;
use skeeks\siteblocks\BlockError;
use skeeks\siteblocks\cache\DataTags;
use skeeks\siteblocks\source\CacheRule;
use skeeks\siteblocks\source\CheckedParams;
use skeeks\siteblocks\source\ContentRecords;
use skeeks\siteblocks\source\CountedSource;
use skeeks\siteblocks\source\ElementSource;
use skeeks\siteblocks\source\ItemList;
use skeeks\siteblocks\source\ListTrait;
use skeeks\siteblocks\source\Param;
use skeeks\siteblocks\source\Properties;
use skeeks\siteblocks\source\RecordSource;
use skeeks\siteblocks\source\Sections;
use skeeks\siteblocks\source\SignedSource;
use skeeks\siteblocks\source\SourceContext;
use skeeks\siteblocks\source\SourceInterface;
use skeeks\siteblocks\template\Type;
use yii\base\Theme;
use yii\db\ActiveQuery;
use yii\db\Expression;
use yii\db\Query;
use yii\helpers\Url;
use yii\web\View;

/**
 * Товары в блоке сайта: <sx-block type="product" sort="popular" limit="8" view="product-card"></sx-block>.
 *
 * Класс загружает только пакет skeeks/cms-site-blocks (params['siteBlocks']['sources']), без него он никому не нужен.
 * Правил цены, скидки, наличия и кнопки здесь нет: они в ProductCard, а какие товары магазин показывает — в ShopComponent.
 */
final class ProductSource implements SourceInterface, CountedSource, CheckedParams, ElementSource, SignedSource, RecordSource
{
    use ListTrait;

    /** @var array|null отметки посетителя: читаются один раз на страницу, источник живёт столько же */
    private $marks;
    /** @var array<string, array{0: PriceSet|null, 1: string|null, 2: ProductSignature|null}> набор цен и общая часть подписи: одни на страницу, просмотр «как гость» — отдельно */
    private $sets = [];
    private $isRefreshed = false;
    /** @var array<int, string[]> */
    private $tags = [];

    private const IMAGES = 20;
    /** Поля, которые отвечает сама карточка: ProductCard::getVisitorData(). */
    private const CARD = ['id', 'name', 'url', 'price', 'old_price', 'discount', 'price_from', 'unit', 'availability', 'availability_code', 'action', 'action_text', 'labels'];
    /** Из них без расчёта цены и остатка обходятся только эти. */
    private const PLAIN = ['id', 'name', 'url', 'labels'];
    /** Порядки, у которых первые товары видны по индексу таблицы, без перебора каталога. */
    private const TOP = ['popular' => 'show_counter', 'new' => 'published_at'];
    private const COUNTED = 'Цена и скидка уже посчитаны для этого посетителя, считать их в шаблоне не нужно: цена — item.price, старая цена — item.old_price, скидка — item.discount. Пусто — показывать нечего';

    public function title(): string
    {
        return 'Товары магазина: цена, скидка, наличие и кнопка — те же, что в каталоге. Выгружать товары и цены для этого не нужно: блок с данными сайта показывает cms_view_preview';
    }

    public function params(): array
    {
        return [
            'section' => Param::section('Раздел каталога: код, путь, номер или current — открытый. Не указан — весь магазин'),
            'subsections' => Param::bool('Вместе с подразделами', true),
            'brand' => Param::code('Бренд: код, номер или current — открытый, а на странице коллекции — её бренд', ['brand', 'collection']),
            'collection' => Param::code('Коллекция: код, номер или current — открытая', ['collection']),
            'sort' => Param::enum('Порядок: popular — популярные, new — новые, name — по алфавиту, own — как в каталоге. Не указан — own, а у ids — как перечислены', ['own', 'popular', 'new', 'name']),
            'limit' => Param::int('Сколько вывести, до 60', 12, 60),
        ] + $this->listParams([]);
    }

    public function type(?array $params, SourceContext $context): Type
    {
        $contentId = ShownProducts::contentId($context);
        $code = 'Наличие — item.availability (текст) и item.availability_code: in_stock, on_order, out_of_stock. Количество не выводится';
        $price = 'Цена для этого посетителя — item.price, цена до скидки — item.old_price';
        $percent = 'Скидка — item.discount, готовая строка вида -10%';
        $button = 'Готовая кнопка — {% cart_button item %}';
        // Без этого автор идёт выяснять остатки каждого варианта: почему поле пустое, по карточке не понять.
        $onlyStock = (int)\Yii::$app->skeeks->site->shopSite->is_show_product_only_quantity === 1 ? '. Сейчас магазин показывает только товары в наличии, закончившихся в блоке нет' : '';

        return Type::object('product', fn () => [
            'id' => Type::int()->about('Номер', '90'),
            'name' => Type::string()->about('Название', 'Кресло «Осло»'),
            'url' => Type::url()->about('Адрес страницы товара', '/catalog/90-kreslo-oslo'),
            'price' => Type::string()->about('Цена для этого посетителя, со знаком валюты и «от»; пусто — цены нет или она скрыта', 'от 12 900 ₽')->hints(['' => self::COUNTED]),
            'old_price' => Type::string()->about('Цена до скидки; пусто — скидки нет. Только товары со скидкой — образец products-sale', '14 900 ₽')->hints(['' => self::COUNTED]),
            'discount' => Type::string()->about('Скидка', '-13%')->hints(['' => self::COUNTED]),
            'price_from' => Type::bool()->about('Цена — самого дешёвого варианта. Слово «от» в price уже есть'),
            'unit' => Type::string()->about('Единица, за которую цена', 'шт'),
            'availability' => Type::string()->about('Наличие словами; пусто — магазин его не ведёт или у товара варианты (размеры, цвета): остаток у каждого свой, его показывает страница товара'.$onlyStock, 'В наличии'),
            'availability_code' => Type::string()->about('Наличие кодом: in_stock, on_order, out_of_stock', 'in_stock'),
            'action' => Type::string()->about('Что делает кнопка: cart — можно положить в корзину, more — открыть страницу товара; у товара с вариантами всегда more, их выбирают там', 'cart'),
            'action_text' => Type::string()->about('Подпись кнопки', 'В корзину'),
            'labels' => Type::list(Type::object('label', ['text' => Type::string()->about('Подпись', 'Хит'), 'code' => Type::string()->about('Код, для класса CSS', 'hit'), 'color' => Type::string()->about('Цвет из настроек метки', '#ff0000')]))->about('Метки: хит, новинка'),
            'image' => Type::image()->about('Главное фото'),
            'images' => Type::list(Type::image())->about('Все фото, главное — первым'),
            'brand' => Type::link('brand', ReferenceSource::linkFields('Логотип'))->about('Бренд'),
            'collection' => Type::link('collection', ReferenceSource::linkFields('Фото'))->about('Коллекция; если их несколько — первая по порядку'),
            'props' => Properties::content((int)$context->site->id, $contentId, $context)->type($context),
        ])->about('Товар')->hints(array_fill_keys(['sale_price', 'new_price', 'min_price', 'base_price', 'price_old', 'oldprice', 'money', 'currency'], $price)
            + array_fill_keys(['percent', 'discount_percent', 'sale', 'has_discount'], $percent)
            + array_fill_keys(['quantity', 'stock', 'in_stock', 'available', 'is_available'], $code)
            + array_fill_keys(['button', 'cart', 'buy', 'add_to_cart'], $button)
            + array_fill_keys(['photo', 'picture', 'img'], 'Фото — item.image, все — item.images')
            + array_fill_keys(['stickers', 'badges', 'tags'], 'Метки — item.labels')
            + ['title' => 'Название — item.name', 'link' => 'Адрес — item.url']);
    }

    public function check(array $params, SourceContext $context): array
    {
        // Открытой страницы ещё нет: отбор по ней сверяется при показе.
        $params = array_filter($params, fn ($value, $name) => $name === 'exclude' || !in_array('current', (array)$value, true), ARRAY_FILTER_USE_BOTH);
        $this->select($params, $context);
        if (!isset($params['ids'])) {
            return [];
        }
        $known = (new Query)->select('e.id')->from(['e' => ShopCmsContentElement::tableName()])->innerJoin(['p' => ShopProduct::tableName()], 'p.id = e.id')
            ->andWhere(['e.id' => $params['ids'], 'e.cms_site_id' => $context->site->id, 'e.content_id' => ShownProducts::contentId($context)])->column(\Yii::$app->db);
        if ($unknown = array_diff($params['ids'], $known)) {
            throw new BlockError('product.unknown', 'Товаров с такими номерами на этом сайте нет: '.implode(', ', $unknown));
        }
        $hidden = array_diff($params['ids'], self::column($this->select(['ids' => $params['ids']], $context)));

        return $hidden ? [['product.hidden', 'Эти товары сейчас не выводятся: '.implode(', ', $hidden).'. Товар выключен, без цены или не в наличии при настройке магазина «только в наличии» — или это вариант: называют сам товар']] : [];
    }

    /** Сколько товаров подходит под параметры блока, без пределов limit и skip. */
    public function total(array $params, SourceContext $context): int
    {
        return (int)$this->select($params, $context)->orderBy([])->select(ShopCmsContentElement::tableName().'.id')->count();
    }

    public function load(array $params, SourceContext $context): ItemList
    {
        return $this->loadIds($this->ids($params, $context), $params, $context);
    }

    public function loadIds(array $ids, array $params, SourceContext $context): ItemList
    {
        $models = $ids ? ShopCmsContentElement::find()->andWhere([ShopCmsContentElement::tableName().'.id' => $ids])
            ->with(['shopProduct', ...($context->uses('image') || $context->uses('images') ? ['image'] : []), ...($context->uses('images') ? ['images'] : [])])->indexBy('id')->all() : [];

        return $this->loadRecords(array_values(array_filter(array_map(fn ($id) => $models[$id] ?? null, $ids), fn ($model) => $model && $model->shopProduct)), $context);
    }

    /** @param ShopCmsContentElement[] $models товары списка вместе с shopProduct */
    public function loadRecords(array $models, SourceContext $context): ItemList
    {
        $uses = array_values(array_filter([...self::CARD, 'image', 'images', 'brand', 'collection', 'props'], fn ($field) => $context->uses($field)));
        $isImage = array_intersect(['image', 'images'], $uses);
        // В «Связанных» темы бывают товары другого вида содержимого: их свойств источник не знает, а карточка с пустыми местами хуже штатной.
        if (in_array('props', $uses, true) && array_diff(array_map(fn ($model) => (int)$model->content_id, $models), [ShownProducts::contentId($context)])) {
            throw new BlockError('list.content', 'Карточка выводит свойства, а в списке есть товар другого вида содержимого');
        }

        return new ItemList($this->rows($models, $uses, (bool)$isImage, $context), array_map(fn ($model) => "content_element:{$model->id}", $models), null, [], $this->covers($models));
    }

    public function listWarnings(?Theme $theme): array
    {
        return ListCards::warnings(ListCards::PRODUCT, $theme);
    }

    /** Раздел с товарами, поиск, страница бренда и страница товара: у списков разное окружение и разная подгрузка. */
    public function listPages(SourceContext $context, ?CmsTree $section): array
    {
        $table = ShopCmsContentElement::tableName();
        $query = ShownProducts::query($context);
        if ($section) {
            $this->inSection($query, $table, $section, true);
        }
        $first = (clone $query)->orderBy(["$table.show_counter" => SORT_DESC, "$table.id" => SORT_DESC])->limit(1)->one();
        if (!$first) {
            return [];
        }
        $pages = [];
        $add = function (string $why, ?string $object, $record, ?string $url = null) use (&$pages) {
            $record && $pages[] = ['why' => $why, 'object' => $object, 'id' => $object === null ? null : (int)$record->id, 'name' => (string)$record->name, 'url' => $url ?? (string)$record->getUrl(true)];
        };
        $add('раздел с товарами', 'cms_tree', $first->cmsTree);
        if (!$section) {
            $word = preg_match('~[\pL\pN]{3,}~u', (string)$first->name, $found) ? $found[0] : '';
            $word !== '' && \Yii::$app->has('cmsSearch') && $pages[] = ['why' => 'поиск: список приходит отдельным запросом', 'object' => null, 'id' => null, 'name' => null,
                'url' => Url::to(['/cmsSearch/result/index', \Yii::$app->cmsSearch->searchQueryParamName => $word], true)];
            $brand = (clone $query)->andWhere(['>', 'shopProduct.brand_id', 0])->orderBy(["$table.show_counter" => SORT_DESC, "$table.id" => SORT_DESC])->limit(1)->one();
            $add('страница бренда', null, $brand ? ShopBrand::find()->andWhere(['id' => $brand->shopProduct->brand_id, 'is_active' => 1])->one() : null);
        }
        $add('страница товара: похожие и просмотренные', 'cms_content_element', $first);

        return $pages;
    }

    /** Штатное закрытие товара 18+: поверх карточки, что бы ни выводил шаблон. @return array<int, string> */
    private function covers(array $models): array
    {
        $covers = [];
        foreach ($models as $i => $model) {
            if ($html = \Yii::$app->adult->renderBlocked($model)) {
                $covers[$i] = '<div class="sx-adult-cover '.\Yii::$app->adult->renderCssClass($model)."\">$html</div>";
            }
        }
        $covers && ($view = \Yii::$app->get('view', false)) instanceof View && ProductButtons::register($view);

        return $covers;
    }

    public static function elements(): array
    {
        return [CartButtonTag::class, FavoriteButtonTag::class, CompareButtonTag::class];
    }

    public function fill(array $places, SourceContext $context, ?string $preview): array
    {
        if ($preview === null && ($view = \Yii::$app->get('view', false)) instanceof View) {
            ProductButtons::register($view);
        }
        $kinds = [FavoriteButtonTag::tagName() => 'favorite', CompareButtonTag::tagName() => 'compare'];
        $isMark = (bool)array_filter($places, fn ($place) => isset($kinds[$place->name]));
        $marks = $isMark && $preview === null ? $this->marks ??= ProductCardData::visitorMarks(\Yii::$app->shop) : [];

        return array_map(fn ($place) => isset($kinds[$place->name])
            ? ProductButtons::mark($kinds[$place->name], $place->record, $place->args, isset($marks[$kinds[$place->name]][$place->record['id']]), $preview !== null)
            : ProductButtons::cart($place->record, $place->args, $preview !== null), $places);
    }

    /**
     * @param ShopCmsContentElement[] $models
     * @param string[] $uses поля, которые назвал шаблон
     */
    private function rows(array $models, array $uses, bool $isImage, SourceContext $context): array
    {
        $fields = array_values(array_intersect(self::CARD, $uses));
        $isPrice = (bool)array_diff($fields, self::PLAIN);
        $data = ProductCardData::load($models, \Yii::$app->shop, array_keys(array_filter([
            ProductCardData::PRICE => $isPrice, ProductCardData::LABELS => in_array('labels', $uses, true), ProductCardData::IMAGES => $isImage,
        ])));
        $cards = array_map(fn ($model) => new ProductCard($model, $data, $isPrice), $models);
        $brands = in_array('brand', $uses, true) ? $this->brands($models, $context) : [];
        $collections = in_array('collection', $uses, true) ? $this->collections($models, $context) : [];
        // Свойства — у того, чьи название, фото и метки показывает карточка.
        $props = in_array('props', $uses, true) ? Properties::content((int)$context->site->id, ShownProducts::contentId($context), $context)
            ->values(array_values(array_unique(array_map(fn ($card) => (int)$card->infoModel->id, $cards))), $context) : [];

        $rows = [];
        foreach ($cards as $card) {
            $row = $card->getVisitorData($fields);
            // До подтверждения возраста — без фото и свойств, в которых тоже бывают картинки: штатного закрытия у своего шаблона нет.
            $isClosed = array_intersect(['image', 'images', 'props'], $uses) && \Yii::$app->adult->isBlocked($card->model);
            $image = fn ($file) => $context->image($file, (string)$card->getName(), (string)$card->model->code);
            $row['image'] = $isClosed || !in_array('image', $uses, true) ? null : $image($card->getImage());
            $row['images'] = $isClosed || !in_array('images', $uses, true) ? [] : array_values(array_filter(array_map($image, array_slice($card->getImages(), 0, self::IMAGES))));
            $row['brand'] = $brands[(int)$card->shopProduct->brand_id] ?? null;
            $row['collection'] = $collections[(int)$card->model->id] ?? null;
            $row['props'] = $isClosed ? [] : $props[(int)$card->infoModel->id] ?? [];
            $rows[] = $row;
        }

        return $rows;
    }

    /** Цена и наличие меняются мимо моделей — их сверяет signature(). У посетителей они разные — в ключе их набор цен. */
    public function cache(array $params, SourceContext $context): ?CacheRule
    {
        // Раз на страницу: остальные блоки берут настройки из той же памяти.
        $this->isRefreshed = $this->isRefreshed || ProductSignature::refreshSettings();
        $tags = $this->tags($context);
        if ($tags === null) {
            return $context->live('доступ к записям выдаётся отдельно');
        }
        [$set, $why] = $this->set($context);
        if (!$set) {
            return $context->live((string)$why);
        }

        return new CacheRule([...$tags, DataTags::tree((int)$context->site->id), DataTags::files(), (new ShopBrand)->getTableCacheTag(), (new ShopCollection)->getTableCacheTag()], $set->key);
    }

    /** @return string[]|null метки данных; null — доступ к товарам выдаётся отдельно */
    private function tags(SourceContext $context): ?array
    {
        $find = fn () => ContentRecords::tags(ShownProducts::contentId($context), $context, '');
        if ($context->uses('props') || $context->uses('section')) {
            return $find();
        }

        // Без свойств метки у всех блоков одни. Ради них незачем читать описания всех видов содержимого сайта.
        return $this->tags[(int)$context->site->id] ??= $context->cache->remember(['shop-tags', (int)$context->site->id], [DataTags::schema()], $find);
    }

    public function prepare(array $params, SourceContext $context): void
    {
        // У вошедшего без корзины расчёт заведёт её сам: пусть это случится до снимка базы.
        \Yii::$app->shop->shopUser->shopOrder;
        $this->sets = [];
        // Описания полей и значения списков ядро помнит до конца запроса: на снимке их читают заново, иначе метка могла бы разойтись с подписью.
        ShopCmsContentElement::$_relatedProperties = [];
    }

    public function visible(array $ids, array $params, SourceContext $context): array
    {
        // Названные номерами — перечень короткий: он собирается целиком, и вернувшийся в продажу товар виден сразу.
        return isset($params['ids']) ? $this->ids($params, $context)
            : array_values(array_intersect($ids, self::column($this->select(['ids' => array_map('strval', $ids)] + $params, $context))));
    }

    public function signature(array $ids, array $params, SourceContext $context): ?string
    {
        [, , $signature] = $this->set($context);

        return $signature->of($ids, $context->uses('labels'), $context->uses('brand'), array_map('intval', $params['ids'] ?? []), $why) ?? $context->live((string)$why);
    }

    /** @return array{0: PriceSet|null, 1: string|null, 2: ProductSignature|null} */
    private function set(SourceContext $context): array
    {
        $shop = \Yii::$app->shop;
        $user = $shop->findShopUser();
        $key = implode('-', [(int)$context->site->id, (int)\Yii::$app->user->id, $user ? (int)$user->id : 0]);
        if (!isset($this->sets[$key])) {
            $set = PriceSet::find($shop, $why);
            $this->sets[$key] = [$set, $why, $set ? new ProductSignature($shop, $set) : null];
        }

        return $this->sets[$key];
    }

    public function placeScopes(array $params, SourceContext $context): array
    {
        $scopes = isset($params['section']) ? [['tree', (int)Sections::find($params['section'], (int)$context->site->id)->id]] : [];

        return [...$scopes, ['content', ShownProducts::contentId($context)]];
    }

    private function select(array $params, SourceContext $context): ActiveQuery
    {
        $contentId = ShownProducts::contentId($context);
        $table = ShopCmsContentElement::tableName();
        $query = ShownProducts::query($context);
        if (isset($params['section'])) {
            $this->inSection($query, $table, Sections::find($params['section'], (int)$context->site->id), $params['subsections'] ?? true);
        }
        if (isset($params['collection'])) {
            $collection = ShownProducts::find(ShopCollection::class, $params['collection'], 'Коллекции', 'коллекций', 'collection');
            $query->andWhere(["$table.id" => (new Query)->select('shop_product_id')->from('{{%shop_product2collection}}')->andWhere(['shop_collection_id' => $collection])]);
        }
        if (isset($params['has'])) {
            $query->andWhere(['or', ['and', ["$table.main_cce_id" => null], ['>', "$table.image_id", 0]], ['exists', self::mainImage($table)]]);
        }
        $this->filterList($query, array_diff_key($params, ['has' => 1]), $table, Properties::content((int)$context->site->id, $contentId, $context), $context, $context->page->element?->id);
        if (isset($params['brand'])) {
            $query->andWhere(['shopProduct.brand_id' => ShownProducts::find(ShopBrand::class, $params['brand'], 'Бренда', 'брендов', 'brand')]);
        }
        $this->sortList($query, $params, $table, [
            'own' => ["$table.priority" => SORT_ASC, "$table.show_counter" => SORT_DESC, "$table.id" => SORT_DESC],
            'popular' => ["$table.show_counter" => SORT_DESC, "$table.id" => SORT_DESC],
            'new' => ["$table.published_at" => SORT_DESC, "$table.id" => SORT_DESC],
            'name' => ["$table.name" => SORT_ASC, "$table.id" => SORT_ASC],
        ]);

        return $query;
    }

    /** Привязанный к главному показывает его фото, а главный вариант — фото своего товара: ProductCard::infoModel(). */
    private static function mainImage(string $table): Query
    {
        return (new Query)->select(new Expression('1'))->from(['m' => $table])
            ->leftJoin(['mp' => ShopProduct::tableName()], 'mp.id = m.id')->leftJoin(['parent' => $table], 'parent.id = mp.offers_pid')
            ->andWhere("m.id = $table.main_cce_id")->andWhere(['>', new Expression('IF(mp.product_type = :offer, parent.image_id, m.image_id)', [':offer' => ShopProduct::TYPE_OFFER]), 0]);
    }

    public function ids(array $params, SourceContext $context): array
    {
        $query = $this->select($params, $context);
        $skip = $params['skip'] ?? 0;
        $column = self::TOP[$params['sort'] ?? ''] ?? null;
        // Блоку «популярные» или «новые» без отбора хватает верхних записей. Порядок однозначен, и все, кто выше границы, в выборке есть:
        // набралось нужное число — это и есть ответ полного запроса.
        $narrow = array_filter(array_keys($params), fn ($name) => in_array($name, ['ids', 'section', 'brand', 'collection', 'has'], true) || str_starts_with($name, 'filter-'));
        $border = $column && !$narrow ? TopProductsDataProvider::border($column, \Yii::$app->db) : null;
        if ($border !== null) {
            $top = self::column((clone $query)->andWhere(['>', ShopCmsContentElement::tableName().".$column", $border])->limit($skip + $params['limit']));
            if (count($top) === $skip + $params['limit']) {
                return array_slice($top, $skip);
            }
        }

        return self::column($this->cut($query, $params));
    }

    /** @return int[] */
    private static function column(ActiveQuery $query): array
    {
        return array_map('intval', $query->select(ShopCmsContentElement::tableName().'.id')->createCommand(\Yii::$app->db)->queryColumn());
    }

    /** @return array<int, array> номер бренда => поля */
    private function brands(array $models, SourceContext $context): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($model) => (int)$model->shopProduct->brand_id, $models))));

        return $ids ? ReferenceSource::links(ShopBrand::find()->andWhere(['id' => $ids, 'is_active' => 1])->indexBy('id')->all(), 'brand', 'logo_image_id', $context) : [];
    }

    /** @return array<int, array> номер товара => поля первой коллекции */
    private function collections(array $models, SourceContext $context): array
    {
        $rows = $models ? (new Query)->select(['product' => 'l.shop_product_id', 'collection' => 'c.id'])->from(['l' => '{{%shop_product2collection}}'])
            ->innerJoin(['c' => ShopCollection::tableName()], 'c.id = l.shop_collection_id')->andWhere(['c.is_active' => 1, 'l.shop_product_id' => array_map(fn ($model) => (int)$model->id, $models)])
            ->orderBy(['c.priority' => SORT_ASC, 'c.id' => SORT_ASC])->all(\Yii::$app->db) : [];
        $first = [];
        foreach ($rows as $row) {
            $first[(int)$row['product']] ??= (int)$row['collection'];
        }
        $links = $first ? ReferenceSource::links(ShopCollection::find()->andWhere(['id' => array_values(array_unique($first))])->indexBy('id')->all(), 'collection', 'cms_image_id', $context) : [];

        return array_map(fn ($id) => $links[$id] ?? null, $first);
    }
}
