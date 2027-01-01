<?php
/**
 * Данные карточек одного списка загружаются разом (helpers\ProductCardRelations, CheapestOffers, TopProductsDataProvider).
 *
 * - число запросов не зависит от числа товаров: простые, с предложениями, сами предложения, привязанные к главному;
 * - цена, название, фото, единица и метки те же, что при чтении у каждого товара отдельно;
 * - предложение, выбранное для одного покупателя, не используется для другого, после смены складов и режима наличия;
 * - самое дешёвое предложение при нескольких типах цен, валютах и складах — против отдельного расчёта, для товара и списка;
 * - связи не отфильтрованы, загруженное раньше не перечитывается, у списка без предложений не больше трёх новых запросов;
 * - слайдер: товары и порядок как у полного запроса, что бы шаблон ни сделал с запросом, порядком, пределом и страницами;
 *   при равных значениях, нехватке товаров, непривычном запросе и сбое выполняется полный запрос.
 *
 * База стенда, всё в транзакции с откатом, свой сайт.
 * PRODUCT_CARD_TEST=local php -d short_open_tag=1 tests/product-card-relations.php
 * (TEST_APP_ROOT — корень приложения, по умолчанию /app; TEST_SHOP_SRC — другая папка src пакета)
 */
if (getenv('PRODUCT_CARD_TEST') !== 'local') {
    throw new RuntimeException('Set PRODUCT_CARD_TEST=local.');
}
define('ROOT_DIR', getenv('TEST_APP_ROOT') ?: '/app');
defined('YII_ENV') or define('YII_ENV', 'dev');
defined('YII_DEBUG') or define('YII_DEBUG', true);
$_SERVER = ['HTTP_HOST' => 'localhost', 'SERVER_NAME' => 'localhost', 'REQUEST_URI' => '/', 'REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/140'] + $_SERVER;
require ROOT_DIR.'/vendor/skeeks/cms/bootstrap.php';
$src = getenv('TEST_SHOP_SRC') ?: dirname(__DIR__).'/src';
spl_autoload_register(static function ($class) use ($src) {
    if (strpos($class, 'skeeks\\cms\\shop\\') === 0 && is_file($file = $src.'/'.str_replace('\\', '/', substr($class, 16)).'.php')) {
        require $file;
    }
}, true, true);
$config = new Yiisoft\Config\Config(new Yiisoft\Config\ConfigPaths(ROOT_DIR, 'config'), null, [Yiisoft\Config\Modifier\RecursiveMerge::groups('web', 'web-'.ENV, 'params', 'params-web-'.ENV)], 'params-web-'.ENV);
$c = $config->get($config->has('web-'.ENV) ? 'web-'.ENV : 'web');
$c['components']['request']['scriptFile'] = ROOT_DIR.'/frontend/web/index.php';
$c['components']['request']['scriptUrl'] = '/index.php';
$c['components']['user']['enableSession'] = false;
$c['components']['cache'] = ['class' => yii\caching\ArrayCache::class];
new yii\web\Application($c);
Yii::$app->errorHandler->unregister();
error_reporting(E_ALL & ~E_DEPRECATED);

use skeeks\cms\cmsWidgets\contentElements\ContentElementsCmsWidget;
use skeeks\cms\shop\helpers\CheapestOffers;
use skeeks\cms\shop\helpers\ProductCardData;
use skeeks\cms\shop\helpers\ProductWidgetCache;
use skeeks\cms\shop\helpers\TopProductsDataProvider;
use skeeks\cms\shop\models\ShopCmsContentElement;
use skeeks\cms\shop\models\ShopProduct;
use skeeks\cms\shop\models\ShopUser;

$checks = 0;
function check($ok, $message)
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException('FAIL: '.$message);
    }
    ++$checks;
}

$app = Yii::$app;
$db = $app->db;
$shop = $app->shop;
$tx = $db->beginTransaction();
try {
    $add = static function ($table, array $row) use ($db) {
        $db->createCommand()->insert('{{%'.$table.'}}', $row)->execute();

        return (int)$db->lastInsertID;
    };
    $contentId = (int)$shop->contentProducts->id;
    $siteId = $add('cms_site', ['name' => 'Карточки', 'is_active' => 1]);
    $add('shop_site', ['id' => $siteId, 'is_show_product_only_quantity' => 0]);
    $siteClass = $app->skeeks->siteClass;
    $app->skeeks->site = $siteClass::findOne($siteId);
    $app->cms->cmsSite = $app->skeeks->site;
    $shopSite = $app->skeeks->site->shopSite;
    $tree = $add('cms_tree', ['cms_site_id' => $siteId, 'name' => 'Раздел', 'level' => 0, 'active' => 'Y', 'seo_h1' => '', 'priority' => 1]);
    $store = $add('shop_store', ['cms_site_id' => $siteId, 'name' => 'Склад']);
    $empty = $add('shop_store', ['cms_site_id' => $siteId, 'name' => 'Другой склад']);
    $retail = $add('shop_type_price', ['cms_site_id' => $siteId, 'name' => 'Розничная', 'is_default' => 1]);
    $opt = $add('shop_type_price', ['cms_site_id' => $siteId, 'name' => 'Оптовая']);
    $purchase = $add('shop_type_price', ['cms_site_id' => $siteId, 'name' => 'Закупочная', 'is_purchase' => 1]);
    $add('auth_item', ['name' => $role = 'card-test-'.$siteId, 'type' => 1]);
    $app->authManager->invalidateCache();
    $add('shop_type_price2auth_item', ['shop_type_price_id' => $opt, 'auth_item_name' => $role]);
    $measure = (string)$db->createCommand('SELECT code FROM {{%cms_measure}} LIMIT 1')->queryScalar();

    // Больше двадцати полей: ядро таких описаний не запоминает
    $db->createCommand()->update('{{%cms_content_property}}', ['is_sticker' => null])->execute();
    $list = 'skeeks\cms\relatedProperties\propertyTypes\PropertyTypeList';
    $property = static function ($code, array $more) use ($add, $siteId, $contentId, $list) {
        $id = $add('cms_content_property', $more + ['cms_site_id' => $siteId, 'name' => $code, 'code' => $code, 'property_type' => 'L', 'component' => $list]);
        $add('cms_content_property2content', ['cms_content_property_id' => $id, 'cms_content_id' => $contentId]);

        return $id;
    };
    $sticker = $property('cardLabel', ['is_sticker' => 1, 'is_multiple' => 1, 'component_settings' => serialize(['fieldElement' => 'selectMulti'])]);
    $size = $property('cardSize', ['is_offer_property' => 1, 'component_settings' => serialize(['fieldElement' => 'select'])]);
    for ($i = 0; $i < 22; $i++) {
        $property("cardExtra$i", []);
    }
    $enum = ['hit' => $add('cms_content_property_enum', ['property_id' => $sticker, 'code' => 'hit', 'value' => 'Хит']), 'xl' => $add('cms_content_property_enum', ['property_id' => $size, 'code' => 'xl', 'value' => 'XL'])];

    $n = 0;
    $make = static function (array $x = []) use (&$n, $add, $contentId, $siteId, $tree, $store, $retail, $measure) {
        $n++;
        $x += ['active' => 'Y', 'type' => 'simple', 'parent' => null, 'main' => null, 'prices' => [$retail => 1000 + $n], 'stock' => [$store => 5], 'photo' => true, 'enum' => [], 'counter' => $n];
        $image = null;
        $files = [];
        for ($k = 0; $k < ($x['photo'] ? 2 : 0); $k++) {
            $files[] = $add('cms_storage_file', ['cms_site_id' => $siteId, 'cluster_id' => 'local', 'cluster_file' => "card-test/$siteId-$n-$k.jpg", 'size' => 1, 'mime_type' => 'image/jpeg', 'extension' => 'jpg', 'original_name' => 'x.jpg', 'image_height' => 9, 'image_width' => 9]);
        }
        $id = $add('cms_content_element', ['content_id' => $contentId, 'cms_site_id' => $siteId, 'tree_id' => $tree, 'image_id' => $files[0] ?? null, 'code' => "card-test-$siteId-$n", 'name' => "Товар $n", 'active' => $x['active'], 'priority' => 500,
            'published_at' => 2000000000 + $x['counter'], 'show_counter' => 1000000000 + $x['counter'], 'meta_title' => '', 'seo_h1' => '', 'main_cce_id' => $x['main']]);
        $files and $add('cms_content_element_image', ['content_element_id' => $id, 'storage_file_id' => $files[1], 'priority' => 1]);
        $add('shop_product', ['id' => $id, 'quantity' => 5, 'measure_code' => $measure, 'product_type' => $x['type'], 'offers_pid' => $x['parent']]);
        foreach ($x['prices'] as $type => $price) {
            [$price, $currency] = (array)$price + [1 => 'RUB'];
            $add('shop_product_price', ['product_id' => $id, 'type_price_id' => $type, 'price' => $price, 'currency_code' => $currency]);
        }
        foreach ($x['stock'] as $where => $quantity) {
            $add('shop_store_product', ['shop_store_id' => $where, 'shop_product_id' => $id, 'quantity' => $quantity, 'name' => 'x', 'external_id' => "card-test-$id-$where"]);
        }
        foreach ($x['enum'] as $propertyId => $value) {
            $add('cms_content_element_property', ['element_id' => $id, 'property_id' => $propertyId, 'value' => (string)$value, 'value_enum' => $value, 'value_enum_id' => $value, 'value_string' => (string)$value]);
        }

        return $id;
    };
    $group = static function (array $x = []) use ($make, $retail, $opt, $store, $empty, $size, $enum) {
        $parent = $make($x + ['type' => 'offers', 'prices' => [], 'stock' => []]);
        $base = ['type' => 'offer', 'parent' => $parent, 'photo' => false];

        return [$parent, // дешевле: в розницу — первое, оптом — второе, в наличии на складе — третье
            $make($base + ['prices' => [$retail => 500, $opt => 450], 'stock' => [$empty => 5]]),
            $make($base + ['prices' => [$retail => 600, $opt => 100], 'stock' => [], 'enum' => [$size => $enum['xl']]]),
            $make($base + ['prices' => [$retail => 700], 'stock' => [$store => 5]]),
        ];
    };
    $kinds = [];
    for ($i = 0; $i < 12; $i++) {
        $kinds['простые'][] = $make(['prices' => [$retail => 1000 + $i, $opt => 800, $purchase => 1], 'enum' => $i % 2 ? [$sticker => $enum['hit']] : []]);
        $set = $group();
        $kinds['с предложениями'][] = $set[0];
        $kinds['сами предложения'][] = $set[2];
        $kinds['привязанные к главному'][] = $make(['photo' => false, 'main' => $make(['enum' => [$sticker => $enum['hit']]])]);
        $kinds['привязанные к предложению'][] = $make(['photo' => false, 'main' => $group()[2]]);
    }

    $visitor = static function ($user = null) use ($add, $siteId) {
        $order = $add('shop_order', ['cms_site_id' => $siteId, 'cms_user_id' => $user, 'currency_code' => 'RUB', 'status_at' => 1, 'delivery_floor' => '', 'delivery_apartment_number' => '', 'delivery_comment' => '', 'code' => uniqid('card', true)]);

        return ShopUser::findOne($add('shop_user', ['cms_site_id' => $siteId, 'cms_user_id' => $user, 'shop_order_id' => $order]));
    };
    $guest = $visitor();
    $userId = $add('cms_user', ['cms_site_id' => $siteId, 'username' => 'card-test-'.$siteId, 'auth_key' => str_repeat('0', 32), 'is_active' => 1]);
    $add('auth_assignment', ['item_name' => $role, 'cms_user_id' => $userId]);
    $wholesale = $visitor($userId);
    $shop->setCart($guest);

    $find = static function (array $ids) {
        return ShopCmsContentElement::find()->where([ShopCmsContentElement::tableName().'.id' => $ids])->with(['image', 'images', 'shopProduct.baseProductPrice', 'shopProduct.shopProductPrices'])->indexBy('id')->all();
    };
    /** Всё, что читает карточка. */
    $read = static function (ShopCmsContentElement $model) use ($shop) {
        $info = $model;
        if ($model->main_cce_id) {
            $main = $model->mainCmsContentElement;
            $info = $main->shopProduct->isOfferProduct ? $main->shopProduct->shopProductWhithOffers->cmsContentElement : $main;
        }
        $price = $shop->shopUser->getProductPriceHelper($model);

        return [$model->productName, $info->productName, $info->mainProductImage ? $info->mainProductImage->id : null, array_map(static function ($file) { return $file->id; }, $info->images), $model->shopProduct->measure->symbol,
            array_keys((array)$info->relatedPropertiesModel->getEnumByAttribute($shop->cmsContentPropertyStiker->code)), (float)$price->minMoney->amount, (float)$price->basePrice->money->amount, (int)$price->shopCmsContentElement->id];
    };
    $logger = Yii::getLogger();
    $logger->flushInterval = PHP_INT_MAX;
    $queries = static function (callable $call) use ($logger) {
        $logger->messages = [];
        $call();

        return count(array_filter($logger->messages, static function ($m) {
            return $m[1] === yii\log\Logger::LEVEL_PROFILE_BEGIN && $m[2] === 'yii\db\Command::query' && !preg_match('~^\s*SHOW|information_schema~i', $m[0]);
        }));
    };

    foreach ($kinds as $kind => $ids) {
        $count = [];
        foreach ([3, 12] as $size) {
            $run = static function () use ($find, $read, $shop, $ids, $size, &$batch) {
                $models = $find(array_slice($ids, 0, $size));
                ProductCardData::load($models, $shop);
                $batch = array_map($read, $models);
            };
            $run(); // схема и справочники прочитаны
            $count[$size] = $queries($run);
        }
        check($count[3] === $count[12], "$kind: запросов на 3 и 12 товаров — $count[3] и $count[12]");
        check($batch === array_map($read, $find($ids)), "$kind: то же, что при чтении у каждого товара");
    }
    check($batch !== [] && count($batch) === 12, 'сравнивалось 12 товаров');

    // Цена и предложение — своему покупателю: одни и те же модели, один процесс
    $price = static function (ShopCmsContentElement $model) use ($shop) {
        return (float)$shop->shopUser->getProductPriceHelper($model)->minMoney->amount;
    };
    $models = $find($kinds['с предложениями']);
    $first = reset($models);
    ProductCardData::load($models, $shop);
    check($queries(static function () use ($price, $first) { $price($first); }) === 0, 'готовое предложение: без запросов');
    check($price($first) === 500.0, 'гость: розничная цена');
    $shop->setCart($wholesale);
    check($price($first) === 100.0, 'оптовик после гостя: своя цена');
    ProductCardData::load($models, $shop);
    check($price($first) === 100.0, 'оптовик: своя цена из списка');
    $shop->setCart($guest);
    check($price($first) === 500.0, 'гость после оптовика: своя цена');
    // Самое дешёвое не в наличии, второе — у поставщика, третье — на своём складе
    $supplier = $add('shop_store', ['cms_site_id' => $siteId, 'name' => 'Поставщик', 'is_supplier' => 1]);
    $shop->setSupplierStores(null);
    $parent = $make(['type' => 'offers', 'prices' => [], 'stock' => []]);
    foreach ([[10, []], [20, [$supplier => 5]], [30, [$store => 5]]] as [$sum, $stock]) {
        $make(['type' => 'offer', 'parent' => $parent, 'prices' => [$retail => $sum], 'stock' => $stock]);
    }
    foreach ([0, 1, 2] as $loaded) {
        $shopSite->is_show_product_only_quantity = $loaded;
        $set = $find([$parent]);
        ProductCardData::load($set, $shop);
        foreach ([0 => 10.0, 1 => 30.0, 2 => 20.0] as $mode => $expected) {
            $shopSite->is_show_product_only_quantity = $mode;
            check($price(reset($set)) === $expected, "загружено при наличии $loaded, показ при $mode");
        }
    }
    $shopSite->is_show_product_only_quantity = 1;
    ProductCardData::load($models, $shop);
    $shop->setStores([skeeks\cms\shop\models\ShopStore::findOne($store)]);
    check($price($first) === 700.0, 'другие склады: предложение выбрано заново');
    $shop->setStores(null);
    $shopSite->is_show_product_only_quantity = 0;
    $db->createCommand()->update('{{%shop_product_price}}', ['price' => 5], ['product_id' => $kinds['сами предложения'][0], 'type_price_id' => $retail])->execute();
    $again = $find($kinds['с предложениями']);
    ProductCardData::load($again, $shop);
    check($price(reset($again)) === 5.0, 'следующий показ видит новую цену');

    // Купон введён между двумя списками одного показа
    $discount = $add('shop_discount', ['cms_site_id' => $siteId, 'name' => 'Купон', 'value_type' => 'P', 'value' => 10, 'currency_code' => 'RUB', 'is_active' => 1]);
    $coupon = $add('shop_discount_coupon', ['shop_discount_id' => $discount, 'coupon' => 'card'.$siteId, 'is_active' => 1]);
    $models = $find($kinds['с предложениями']);
    ProductCardData::load($models, $shop);
    $last = end($models);
    check($price($last) === 500.0, 'до купона');
    $add('shop_order2discount_coupon', ['order_id' => $guest->shop_order_id, 'discount_coupon_id' => $coupon]);
    $shop->setCart(ShopUser::findOne($guest->id));
    $second = $find($kinds['с предложениями']);
    ProductCardData::load($second, $shop);
    $after = [$price(end($second)), $price($last)];
    check($after === [450.0, 450.0], 'после купона — в обоих списках: '.json_encode($after));

    // Связи целые, чужая карточка не платит лишнего
    $models = $find($kinds['простые']);
    $one = reset($models);
    $kept = $one->shopProduct->baseProductPrice;
    $shop->cmsContentPropertyStiker;
    $count = $queries(static function () use ($models, $shop) { ProductCardData::load($models, $shop); });
    check($count <= 6, "простые: было 3 запроса, стало $count, лишних не больше трёх");
    check(!$one->shopProduct->isRelationPopulated('shopStoreProducts'), 'остатки в связь не кладутся');
    check(count($one->shopProduct->shopProductPrices) === 3, 'цены в связи — все, без отбора');
    check($one->shopProduct->baseProductPrice === $kept, 'загруженное раньше не перечитано');

    // Слайдер
    $widget = static function ($order = 'show_counter', $way = SORT_DESC, $limit = 5, $more = []) use ($contentId, $shop) {
        return new ContentElementsCmsWidget($more + ['namespace' => 'card-test', 'enabledPaging' => 'N', 'enabledCurrentTree' => 'N', 'orderBy' => $order, 'order' => $way, 'content_ids' => [$contentId], 'limit' => $limit, 'contentElementClass' => ShopCmsContentElement::class,
            'dataProviderCallback' => static function ($provider) use ($shop) { $shop->filterBaseContentElementQuery($provider->query)->filterByQuantityQuery($provider->query); }]);
    };
    for ($i = 0; $i < 1100; $i++) { // записей больше окна
        $db->createCommand()->insert('{{%cms_content_element}}', ['content_id' => $contentId, 'cms_site_id' => $siteId, 'code' => "card-fill-$siteId-$i", 'name' => 'x', 'active' => 'N', 'published_at' => 1, 'show_counter' => 1, 'meta_title' => '', 'seo_h1' => ''])->execute();
    }
    /** Показ блока: то, что делает обработчик перед показом, затем действия шаблона. */
    $shown = static function ($w, $isTop, $template = null) {
        if ($isTop) {
            ProductWidgetCache::disable(new yii\base\Event(['sender' => $w]));
        }
        $template and $template($w);
        try {
            return array_map(static function ($m) { return $m->id; }, array_values($w->dataProvider->getModels()));
        } catch (Throwable $e) {
            return get_class($e);
        }
    };
    /** Блок с сокращением и без него: одни товары в одном порядке. $top — должно ли сокращение сработать. */
    $same = static function ($title, $top, $make, $template = null) use ($shown) {
        [$a, $b] = [$make(), $make()];
        [$x, $y] = [$shown($a, false, $template), $shown($b, true, $template)];
        check($x === $y, "слайдер, $title: ".json_encode([$x, $y]));
        check(is_array($x) && $x, "слайдер, $title: не пуст");
        check($b->dataProvider->getIsTop() === $top, "слайдер, $title: сокращение ".($top ? 'сработало' : 'не должно работать'));
        check($b->dataProvider->query->where === $a->dataProvider->query->where, "слайдер, $title: условия запроса не тронуты");

        return $y;
    };
    $simple = static function () use ($widget) { return $widget(); };
    foreach ([0, 1, 2] as $mode) {
        $shopSite->is_show_product_only_quantity = $mode;
        foreach (['show_counter', 'published_at'] as $order) {
            $same("$order, наличие $mode", true, static function () use ($widget, $order) { return $widget($order); });
        }
    }
    $top = $same('как есть', true, $simple);

    // Шаблон меняет запрос перед самой загрузкой
    $db->createCommand()->update('{{%shop_product_price}}', ['price' => 0], ['product_id' => array_slice($top, 0, 3)])->execute();
    $rest = $same('условие по цене из шаблона', true, $simple, static function ($w) {
        $query = $w->dataProvider->query;
        $query->joinWith('shopProduct.shopProductPrices as pricesFilter');
        $query->andWhere(['>', '`pricesFilter`.price', 0]);
    });
    check(count($rest) === 5 && !array_intersect($rest, array_slice($top, 0, 3)), 'условие по цене из шаблона: набор добран другими товарами');
    check(count($same('предел из шаблона', true, $simple, static function ($w) { $w->dataProvider->query->limit(3); })) === 3, 'предел из шаблона учтён');
    foreach (['count', 'exists'] as $ask) {
        $same("шаблон сначала спросил $ask()", true, $simple, static function ($w) use ($ask) { $w->dataProvider->query->$ask(); });
    }
    $same('предел-выражение', false, $simple, static function ($w) { $w->dataProvider->query->limit(new yii\db\Expression('4')); });
    $same('без предела', false, $simple, static function ($w) { $w->dataProvider->query->limit(null); });
    $same('сдвиг', false, $simple, static function ($w) { $w->dataProvider->query->offset(2); });
    $same('порядок из шаблона', false, $simple, static function ($w) { $w->dataProvider->getSort()->defaultOrder = ['show_counter' => SORT_ASC]; });
    $same('порядок в запросе', false, $simple, static function ($w) { $w->dataProvider->query->orderBy(['cms_content_element.id' => SORT_ASC]); });
    $same('два порядка', false, $simple, static function ($w) { $w->dataProvider->setSort(['enableMultiSort' => true, 'defaultOrder' => ['priority' => SORT_ASC, 'show_counter' => SORT_DESC]]); });
    $same('второй порядок после счётчика', false, $simple, static function ($w) { $w->dataProvider->setSort(['enableMultiSort' => true, 'defaultOrder' => ['show_counter' => SORT_DESC, 'priority' => SORT_ASC]]); });
    $db->createCommand('UPDATE {{%cms_content_element}} SET created_at=IF(show_counter>1, show_counter+1000000000, 1) WHERE cms_site_id='.$siteId)->execute();
    $same('порядок по другому числовому столбцу', false, $simple, static function ($w) { $w->dataProvider->getSort()->defaultOrder = ['created_at' => SORT_DESC]; });
    $same('порядок выключен', false, $simple, static function ($w) { $w->dataProvider->setSort(false); $w->dataProvider->query->orderBy(['show_counter' => SORT_DESC]); });
    $same('порядок по названию', false, $simple, static function ($w) { $w->dataProvider->getSort()->defaultOrder = ['name' => SORT_DESC]; });
    $same('страницы включены шаблоном', false, $simple, static function ($w) { $w->dataProvider->setPagination(['pageSize' => 2, 'page' => 1]); });
    check(count($same('страница больше предела', false, $simple, static function ($w) { $w->dataProvider->setPagination(['pageSize' => 100]); })) > 5, 'страницы важнее предела, как у обычного поставщика');
    $same('страницы включены блоком', false, static function () use ($widget) { return $widget('show_counter', SORT_DESC, 5, ['enabledPaging' => 'Y', 'pageSize' => 3]); });
    $same('порядок вверх', false, static function () use ($widget) { return $widget('show_counter', SORT_ASC); });
    $same('товаров меньше, чем нужно', false, static function () use ($widget) { return $widget('show_counter', SORT_DESC, 100); });

    // Непривычные запросы
    $sum = ['cms_content_element.*', 'low' => 'MIN(IF(own.price > 0, own.price, 9))'];
    $same('своя колонка и having', false, $simple, static function ($w) use ($sum) {
        $w->dataProvider->query->leftJoin(['own' => 'shop_product_price'], 'own.product_id = cms_content_element.id')->select($sum)->having(['>', 'low', 9]);
    });
    $same('having без своей колонки', false, $simple, static function ($w) { $w->dataProvider->query->having('COUNT(*) > 0'); });
    $same('свои столбцы', false, $simple, static function ($w) { $w->dataProvider->query->select(['cms_content_element.id']); });
    $same('distinct', false, $simple, static function ($w) { $w->dataProvider->query->distinct(); });
    $same('своя группировка', false, $simple, static function ($w) { $w->dataProvider->query->groupBy(['cms_content_element.id', 'cms_content_element.name']); });
    $same('from', false, $simple, static function ($w) { $w->dataProvider->query->from(['cms_content_element' => '(SELECT * FROM cms_content_element WHERE id > 0)']); });
    $same('union', false, $simple, static function ($w) use ($top) { $w->dataProvider->query->union(ShopCmsContentElement::find()->where(['id' => $top[0]])); });
    $same('ключи по номеру', false, $simple, static function ($w) { $w->dataProvider->query->indexBy('id'); });
    // Остальное непривычное: сравнивать модели нечего, важно, что сокращения нет
    foreach (['selectOption' => 'SQL_NO_CACHE', 'asArray' => true, 'emulateExecution' => true, 'on' => '1=1', 'sql' => 'SELECT * FROM cms_content_element WHERE id='.(int)$top[0], 'modelClass' => skeeks\cms\models\CmsContentElement::class] as $property => $value) {
        $w = $simple();
        $w->dataProvider->query->{$property} = $value;
        $shown($w, true);
        check(!$w->dataProvider->getIsTop(), "слайдер, $property: полный запрос");
    }
    $w = $simple();
    $w->dataProvider->query->withQuery('SELECT 1', 'own');
    $shown($w, true);
    check(!$w->dataProvider->getIsTop(), 'слайдер, withQuery: полный запрос');
    // Сбой проверочного запроса
    $w = $simple();
    ProductWidgetCache::disable(new yii\base\Event(['sender' => $w]));
    $w->dataProvider->db = new class(['dsn' => 'sqlite::memory:']) extends yii\db\Connection {
        public $calls = 0;
        public function createCommand($sql = null, $params = []) {
            // первые обращения — проверочные, они падают; дальше отвечает настоящая база
            if (!$this->calls++) { throw new yii\db\Exception('сбой проверочного запроса'); }
            return Yii::$app->db->createCommand($sql, $params);
        }
        public function getQueryBuilder() { return Yii::$app->db->getQueryBuilder(); }
        public function getSchema() { return Yii::$app->db->getSchema(); }
        public function getDriverName() { return Yii::$app->db->getDriverName(); }
    };
    check($shown($w, false) === $top, 'сбой проверочного запроса: список показан полным запросом');
    check(!$w->dataProvider->getIsTop(), 'сбой проверочного запроса: без сокращения');

    // Товар пропал между проверочным и основным запросом: второй раз список читается полностью
    $w = $simple();
    ProductWidgetCache::disable(new yii\base\Event(['sender' => $w]));
    $w->dataProvider->db = $db;
    $gone = 0;
    $w->dataProvider->query->on(yii\db\ActiveQuery::EVENT_INIT, static function () {});
    $handler = static function () use ($db, $top, &$gone) { if (!$gone++) { $db->createCommand()->update('{{%cms_content_element}}', ['active' => 'N'], ['id' => $top[1]])->execute(); } };
    $w->dataProvider->query->andWhere(new class($handler) extends yii\db\Expression {
        public $call; public $count = 0;
        public function __construct($call) { $this->call = $call; parent::__construct('1=1'); }
        public function __toString() { if (++$this->count === 2) { ($this->call)(); } return '1=1'; }
    });
    $left = $shown($w, false);
    if ($gone) { // условие собирается перед каждым запросом: второй раз — перед основным
        check(count($left) === 5 && !in_array($top[1], $left), 'товар пропал между запросами: набор полный');
        $db->createCommand()->update('{{%cms_content_element}}', ['active' => 'Y'], ['id' => $top[1]])->execute();
    }
    check($gone > 0, 'пропажа товара разыграна');

    // Шаблоны, которые работают с запросом сами
    $read = [
        'query->all()' => static function ($p) { return array_column($p->query->orderBy(['show_counter' => SORT_DESC])->all(), 'id'); },
        'query->count()' => static function ($p) { return $p->query->count(); },
        'query->exists()' => static function ($p) { return $p->query->exists(); },
        'getTotalCount()' => static function ($p) { return $p->getTotalCount(); },
        'setTotalCount()' => static function ($p) { $p->setTotalCount(1); return [$p->getTotalCount(), $p->getCount()]; },
        'загрузка, потом count()' => static function ($p) { $p->getModels(); return [$p->query->count(), $p->getTotalCount(), $p->getKeys()]; },
        'refresh()' => static function ($p) { $p->getModels(); $p->refresh(); $p->query->limit(2); return $p->getKeys(); },
    ];
    foreach ($read as $title => $call) {
        [$a, $b] = [$simple(), $simple()];
        ProductWidgetCache::disable(new yii\base\Event(['sender' => $b]));
        $x = json_encode($call($a->dataProvider));
        check($x === json_encode($call($b->dataProvider)), "шаблон сам зовёт $title");
    }
    $plain = TopProductsDataProvider::from(new yii\data\ActiveDataProvider([
        'query' => skeeks\cms\models\CmsContentElement::find()->andWhere(['cms_content_element.cms_site_id' => $siteId])->groupBy([ShopCmsContentElement::tableName().'.id'])->limit(5),
        'pagination' => false, 'sort' => ['defaultOrder' => ['show_counter' => SORT_DESC]]]));
    check(count($plain->getModels()) === 5 && !$plain->getIsTop(), 'записи без товара: полный запрос');
    // Что не подменяется
    $w = $simple();
    $w->dataProvider->getModels();
    check(TopProductsDataProvider::from($w->dataProvider) === $w->dataProvider, 'загруженный список не подменяется');
    $w = $simple();
    $w->dataProvider->on('own', static function () {});
    check(TopProductsDataProvider::from($w->dataProvider) === $w->dataProvider, 'поставщик с обработчиками не подменяется');
    $own = new class(['query' => $w->dataProvider->query]) extends yii\data\ActiveDataProvider {};
    check(TopProductsDataProvider::from($own) === $own && TopProductsDataProvider::from(null) === null, 'свой поставщик проекта не подменяется');

    // Равные значения на границе набора: пятый и шестой
    $top = $shown($widget('show_counter', SORT_DESC, 6), false);
    $db->createCommand('UPDATE {{%cms_content_element}} a JOIN {{%cms_content_element}} b ON b.id='.(int)$top[5].' SET a.show_counter=b.show_counter WHERE a.id='.(int)$top[4])->execute();
    $same('равные значения на границе', true, $simple);
    // Каталог загружен разом: популярности нет ни у кого, время у всех одно. Порядок равных у полного запроса — по возрастанию номера
    $was = $db->createCommand('SELECT id, show_counter, published_at FROM {{%cms_content_element}}')->queryAll();
    $few = (int)$top[1].','.(int)$top[4]; // популярность есть только у двух: они первые, остальные — по номеру
    foreach (['show_counter' => ['NULL', '0', "IF(id IN ($few), 5, NULL)", 'IF(id % 7 = 0, 5, NULL)', 'IF(id % 400 = 0, id % 3, 1)'], 'published_at' => ['1700000000', '1700000000 + id % 2']] as $order => $values) {
        foreach ($values as $value) {
            $db->createCommand("UPDATE {{%cms_content_element}} SET $order=$value")->execute();
            $same("$order=$value", true, static function () use ($widget, $order) { return $widget($order); });
        }
    }
    // Товаров с самим значением границы не хватает: нужен полный запрос
    $db->createCommand("UPDATE {{%cms_content_element}} SET show_counter=IF(active='Y' AND cms_site_id=$siteId, 1, 9)")->execute();
    $same('все товары ниже границы', false, $simple);
    foreach (array_chunk($was, 500) as $rows) {
        $sql = ['show_counter' => '', 'published_at' => ''];
        foreach ($rows as $row) { foreach ($sql as $name => $x) { $sql[$name] .= ' WHEN '.(int)$row['id'].' THEN '.($row[$name] === null ? 'NULL' : (int)$row[$name]); } }
        $db->createCommand("UPDATE {{%cms_content_element}} SET show_counter=CASE id{$sql['show_counter']} END, published_at=CASE id{$sql['published_at']} END WHERE id IN (".implode(',', array_column($rows, 'id')).')')->execute();
    }
    $same('выше границы значения разные', true, static function () use ($widget) { return $widget('show_counter', SORT_DESC, 3); });

    // Самое дешёвое предложение: ожидание считается по тем же данным в PHP, без запросов пакета
    $db->createCommand()->upsert('{{%money_currency}}', ['code' => 'USD', 'is_active' => 1, 'course' => 80, 'name' => 'Доллар', 'priority' => 200], ['course' => 80])->execute();
    $course = ['USD' => 80.0, 'RUB' => (float)$db->createCommand("SELECT course FROM {{%money_currency}} WHERE code='RUB'")->queryScalar()];
    mt_srand(20261229);
    $pick = static function (array $x) { return $x[mt_rand(0, count($x) - 1)]; };
    $sets = [ // у каждого предложения: цены по типам, остатки
        'дешёвая цена — второго типа' => [[[$retail => 1000, $opt => 950], [$store => 5]], [[$retail => 1100, $opt => 500], [$store => 5]], [[$retail => 1050, $opt => 700], [$store => 5]]],
        'доллары дешевле рублей' => [[[$retail => 900], [$store => 5]], [[$retail => [20, 'USD'], $opt => [10, 'USD']], [$store => 5]]],
        'число в долларах меньше, цена больше' => [[[$retail => 900, $opt => 850], [$store => 5]], [[$retail => [20, 'USD'], $opt => [15, 'USD']], [$store => 5]]],
        'дешёвое не в наличии' => [[[$retail => 900, $opt => 100], [$store => 0]], [[$retail => 800, $opt => 700], [$store => 1]]],
        'дешёвое у поставщика' => [[[$retail => 900, $opt => 100], [$supplier => 3]], [[$retail => 800, $opt => 700], [$store => 1]]],
        'на двух складах' => [[[$retail => 900, $opt => 600], [$store => 5, $empty => 5]], [[$retail => 700, $opt => 650], [$store => 1, $supplier => 1]]],
        'ноль — не цена' => [[[$retail => 900, $opt => 0], [$store => 5]], [[$retail => 800, $opt => 750], [$store => 5]]],
        'дешёвое выключено' => [[[$retail => 900, $opt => 100], [$store => 5], 'N'], [[$retail => 800, $opt => 750], [$store => 5]]],
        'цены равны' => [[[$retail => 900, $opt => 500], [$store => 5]], [[$retail => 500], [$store => 5]], [[$retail => 700, $opt => 500], [$store => 5]]],
        'цен нет' => [[[], [$store => 5]], [[$retail => 0], [$store => 5]]],
    ];
    for ($i = 0; $i < 40; $i++) {
        for ($k = mt_rand(2, 5); $k > 0; $k--) {
            $prices = $stock = [];
            foreach ([$retail, $opt, $purchase] as $type) {
                mt_rand(0, 3) and $prices[$type] = $pick([[mt_rand(1, 900)], [mt_rand(1, 900)], [mt_rand(1, 12), 'USD'], [0]]);
            }
            foreach ([$store, $empty, $supplier] as $where) {
                mt_rand(0, 1) and $stock[$where] = $pick([-1, 0, 1, 5]);
            }
            $sets["случайный $i"][] = [$prices, $stock, mt_rand(0, 9) ? 'Y' : 'N'];
        }
    }
    $made = [];
    foreach ($sets as $title => $offers) {
        $id = $make(['type' => 'offers', 'prices' => [], 'stock' => [], 'photo' => false]);
        foreach ($offers as $offer) {
            $offer += [2 => 'Y'];
            $made[$title][$make(['type' => 'offer', 'parent' => $id, 'prices' => $offer[0], 'stock' => $offer[1], 'active' => $offer[2], 'photo' => false])] = $offer;
        }
        $parents[$title] = $id;
    }
    $shop->setStores(null);
    $shop->setSupplierStores(null);
    $choices = 0;
    foreach ([0 => null, 1 => [$store, $empty], 2 => [$store, $empty, $supplier]] as $mode => $visible) {
        $shopSite->is_show_product_only_quantity = $mode;
        foreach ([[$retail], [$retail, $opt]] as $types) {
            $types = array_combine($types, $types);
            $listed = ShopProduct::find()->where(['id' => $parents])->indexBy('id')->all();
            CheapestOffers::load($listed, $types);
            foreach ($made as $title => $offers) {
                $cost = [];
                foreach ($offers as $offerId => [$prices, $stock, $active]) {
                    $inStock = $visible === null || array_filter($stock, static function ($q, $where) use ($visible) { return $q > 0 && in_array($where, $visible, true); }, ARRAY_FILTER_USE_BOTH);
                    foreach ($active === 'Y' && $inStock ? array_intersect_key($prices, $types) : [] as $money) {
                        [$sum, $currency] = (array)$money + [1 => 'RUB'];
                        $sum > 0 and $cost[$offerId] = min($cost[$offerId] ?? INF, $sum * $course[$currency]);
                    }
                }
                $right = $cost ? array_keys($cost, min($cost), true) : [null];
                $visible === null or $right = [min($right)]; // равные цены: первое по номеру
                foreach (['товар' => ShopProduct::findOne($parents[$title]), 'список' => $listed[$parents[$title]]] as $how => $product) {
                    $chosen = CheapestOffers::find($product, $types);
                    check(in_array($chosen ? (int)$chosen->id : null, $right, true), "$title, $how, наличие $mode, типов цен ".count($types).': выбрано '.($chosen ? ($cost[$chosen->id] ?? 'лишнее') : 'ничего').', дешевле всего '.($cost ? min($cost) : 'нет'));
                }
                count($cost) > 1 and $choices++;
            }
        }
    }
    check($choices > 100, "было из чего выбирать: $choices");

    echo "OK: проверок $checks\n";
} catch (Throwable $e) {
    echo $e->getMessage(), ' ', basename($e->getFile()), ':', $e->getLine(), "\n";
    exit(1);
} finally {
    $tx->rollBack();
}
