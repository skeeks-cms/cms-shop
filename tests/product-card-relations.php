<?php
/**
 * Данные карточек одного списка загружаются разом (helpers\ProductCardRelations, CheapestOffers, ProductWidgetTop).
 *
 * - число запросов не зависит от числа товаров: простые, с предложениями, сами предложения, привязанные к главному;
 * - цена, название, фото, единица и метки те же, что при чтении у каждого товара отдельно;
 * - предложение, выбранное для одного покупателя, не используется для другого, после смены складов и режима наличия;
 * - связи не отфильтрованы, загруженное раньше не перечитывается, у списка без предложений не больше трёх новых запросов;
 * - слайдер: товары и порядок как у полного запроса; при равных значениях и нехватке товаров запрос прежний.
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
use skeeks\cms\shop\helpers\ProductCardData;
use skeeks\cms\shop\helpers\ProductWidgetTop;
use skeeks\cms\shop\models\ShopCmsContentElement;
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
        $x += ['type' => 'simple', 'parent' => null, 'main' => null, 'prices' => [$retail => 1000 + $n], 'stock' => [$store => 5], 'photo' => true, 'enum' => [], 'counter' => $n];
        $image = null;
        $files = [];
        for ($k = 0; $k < ($x['photo'] ? 2 : 0); $k++) {
            $files[] = $add('cms_storage_file', ['cms_site_id' => $siteId, 'cluster_id' => 'local', 'cluster_file' => "card-test/$siteId-$n-$k.jpg", 'size' => 1, 'mime_type' => 'image/jpeg', 'extension' => 'jpg', 'original_name' => 'x.jpg', 'image_height' => 9, 'image_width' => 9]);
        }
        $id = $add('cms_content_element', ['content_id' => $contentId, 'cms_site_id' => $siteId, 'tree_id' => $tree, 'image_id' => $files[0] ?? null, 'code' => "card-test-$siteId-$n", 'name' => "Товар $n", 'active' => 'Y', 'priority' => 500,
            'published_at' => 2000000000 + $x['counter'], 'show_counter' => 1000000000 + $x['counter'], 'meta_title' => '', 'seo_h1' => '', 'main_cce_id' => $x['main']]);
        $files and $add('cms_content_element_image', ['content_element_id' => $id, 'storage_file_id' => $files[1], 'priority' => 1]);
        $add('shop_product', ['id' => $id, 'quantity' => 5, 'measure_code' => $measure, 'product_type' => $x['type'], 'offers_pid' => $x['parent']]);
        foreach ($x['prices'] as $type => $price) {
            $add('shop_product_price', ['product_id' => $id, 'type_price_id' => $type, 'price' => $price, 'currency_code' => 'RUB']);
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
    $widget = static function ($order = 'show_counter', $way = SORT_DESC, $limit = 5) use ($contentId, $shop) {
        return new ContentElementsCmsWidget(['namespace' => 'card-test', 'enabledPaging' => 'N', 'enabledCurrentTree' => 'N', 'orderBy' => $order, 'order' => $way, 'content_ids' => [$contentId], 'limit' => $limit, 'contentElementClass' => ShopCmsContentElement::class,
            'dataProviderCallback' => static function ($provider) use ($shop) { $shop->filterBaseContentElementQuery($provider->query)->filterByQuantityQuery($provider->query); }]);
    };
    for ($i = 0; $i < 1100; $i++) { // записей больше окна
        $db->createCommand()->insert('{{%cms_content_element}}', ['content_id' => $contentId, 'cms_site_id' => $siteId, 'code' => "card-fill-$siteId-$i", 'name' => 'x', 'active' => 'N', 'published_at' => 1, 'show_counter' => 1, 'meta_title' => '', 'seo_h1' => ''])->execute();
    }
    $shown = static function ($w) { return array_map(static function ($m) { return $m->id; }, $w->dataProvider->getModels()); };
    $narrowed = static function ($w) { $before = json_encode($w->dataProvider->query->where); ProductWidgetTop::narrow($w); return json_encode($w->dataProvider->query->where) !== $before; };
    foreach ([0, 1, 2] as $mode) {
        $shopSite->is_show_product_only_quantity = $mode;
        foreach (['show_counter', 'published_at'] as $order) {
            $w = $widget($order);
            check($narrowed($w) && $shown($w) === $shown($widget($order)), "слайдер $order, наличие $mode: те же товары");
        }
    }
    check(count($shown($widget())) === 5, 'слайдер не пуст');
    check(!$narrowed($widget('show_counter', SORT_ASC)), 'порядок вверх: запрос прежний');
    check(!$narrowed($widget('show_counter', SORT_DESC, 100)), 'товаров меньше, чем нужно: запрос прежний');
    // Равные значения на границе набора: пятый и шестой
    $top = $shown($widget('show_counter', SORT_DESC, 6));
    $db->createCommand('UPDATE {{%cms_content_element}} a JOIN {{%cms_content_element}} b ON b.id='.(int)$top[5].' SET a.show_counter=b.show_counter WHERE a.id='.(int)$top[4])->execute();
    check(!$narrowed($widget()), 'равные значения на границе: запрос прежний');
    check($narrowed($widget('show_counter', SORT_DESC, 3)), 'выше границы значения разные');

    echo "OK: проверок $checks\n";
} catch (Throwable $e) {
    echo $e->getMessage(), ' ', basename($e->getFile()), ':', $e->getLine(), "\n";
    exit(1);
} finally {
    $tx->rollBack();
}
