<?php
/**
 * Одно правило покупки (helpers\ProductPurchase): кнопка карточки, «в корзину», набор, «1 клик» и оформление решают одинаково.
 *
 * - все сочетания настроек корзины, товара без цены, заказа без остатка и отбора «только в наличии»;
 * - выключенный, чужой, не опубликованный товар и вариант выключенного товара не продаются;
 * - набор ложится целиком или никак; лежащее в корзине отказ не трогает;
 * - товар без строки цены ложится с нулём, отрицательная цена оформление не проходит.
 *
 * База стенда, всё в транзакции с откатом, свой сайт.
 * PRODUCT_PURCHASE_TEST=local php -d short_open_tag=1 tests/product-purchase.php
 * (TEST_APP_ROOT — корень приложения, по умолчанию /app; TEST_SHOP_SRC — другая папка src пакета)
 */
if (getenv('PRODUCT_PURCHASE_TEST') !== 'local') {
    throw new RuntimeException('Set PRODUCT_PURCHASE_TEST=local.');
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
// Предупреждение PHP на сайте — это ошибка 500: здесь оно обязано уронить испытание.
set_error_handler(static function ($code, $text, $file, $line) {
    if (error_reporting() & $code) {
        throw new ErrorException($text, 0, $code, $file, $line);
    }
    return false;
});

use skeeks\cms\shop\controllers\CartController;
use skeeks\cms\shop\helpers\ProductCard;
use skeeks\cms\shop\helpers\ProductPriceHelper;
use skeeks\cms\shop\helpers\ProductPurchase;
use skeeks\cms\shop\models\ShopCmsContentElement;
use skeeks\cms\shop\models\ShopOrder;
use skeeks\cms\shop\models\ShopOrderItem;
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
$app->language = 'ru';
$app->set('view', new class extends yii\web\View {
    public function render($view, $params = [], $context = null)
    {
        return '';
    }
});
$db = $app->db;
$shop = $app->shop;
$tx = $db->beginTransaction();
try {
    $add = static function ($table, array $row) use ($db) {
        $db->createCommand()->insert('{{%'.$table.'}}', $row)->execute();

        return (int)$db->lastInsertID;
    };
    $contentId = (int)$shop->contentProducts->id;
    $siteClass = $app->skeeks->siteClass;
    $sites = $store = $retail = [];
    foreach (['свой', 'другой'] as $name) {
        $sites[$name] = $add('cms_site', ['name' => $name, 'is_active' => 1]);
        $add('shop_site', ['id' => $sites[$name], 'is_show_product_only_quantity' => 0]);
        $store[$name] = $add('shop_store', ['cms_site_id' => $sites[$name], 'name' => 'Склад']);
        $retail[$name] = $add('shop_type_price', ['cms_site_id' => $sites[$name], 'name' => 'Розничная', 'is_default' => 1]);
    }
    $db->createCommand()->delete('{{%cms_measure}}', ['code' => '9991'])->execute();
    $add('cms_measure', ['code' => '9991', 'name' => 'Штука', 'symbol' => 'шт']);
    $n = 0;
    $make = static function (array $x = []) use (&$n, $add, $contentId, $sites, $store, $retail) {
        $n++;
        $x += ['site' => 'свой', 'active' => 'Y', 'from' => 1, 'type' => 'simple', 'parent' => null, 'price' => 1000, 'stock' => 5];
        $id = $add('cms_content_element', ['content_id' => $contentId, 'cms_site_id' => $sites[$x['site']], 'code' => 'buy-'.$sites['свой']."-$n", 'name' => "Товар <$n>", 'active' => $x['active'], 'priority' => 500, 'published_at' => $x['from'], 'meta_title' => '', 'seo_h1' => '']);
        $add('shop_product', ['id' => $id, 'quantity' => 0, 'measure_code' => '9991', 'product_type' => $x['type'], 'offers_pid' => $x['parent']]);
        if ($x['price'] !== null) {
            // Цена чужого товара подходит и своему сайту: отказать обязана именно проверка сайта.
            $add('shop_product_price', ['product_id' => $id, 'type_price_id' => $retail['свой'], 'price' => $x['price'], 'currency_code' => 'RUB']);
        }
        if ($x['stock'] !== null) {
            $add('shop_store_product', ['shop_store_id' => $store['свой'], 'shop_product_id' => $id, 'quantity' => $x['stock'], 'name' => 'x', 'external_id' => "buy-$id"]);
        }

        return $id;
    };
    $parent = $make(['type' => 'offers', 'price' => null, 'stock' => null]);
    $closed = $make(['type' => 'offers', 'price' => null, 'stock' => null, 'active' => 'N']);
    // вид => [номер, показывается, цена есть, остаток есть или не ведётся]
    $kinds = [
        'простой'                     => [$make(), true, true, true],
        'остаток ноль'                => [$make(['stock' => 0]), true, true, false],
        'строк остатка нет'           => [$make(['stock' => null]), true, true, true],
        'цена ноль'                   => [$make(['price' => 0]), true, false, true],
        'строки цены нет'             => [$make(['price' => null]), true, false, true],
        'ни цены, ни остатка'         => [$make(['price' => 0, 'stock' => 0]), true, false, false],
        'вариант'                     => [$make(['type' => 'offer', 'parent' => $parent]), true, true, true],
        'выключенный'                 => [$make(['active' => 'N']), false, true, true],
        'не опубликован'              => [$make(['from' => time() + 9999]), false, true, true],
        'чужой'                       => [$make(['site' => 'другой']), false, true, true],
        'вариант выключенного товара' => [$make(['type' => 'offer', 'parent' => $closed]), false, true, true],
        'удалённый'                   => [999999999, false, true, true],
    ];
    $minus = $make(['price' => 100]);
    $rules = ['type' => 'group', 'condition' => 'equal', 'rules_type' => 'and', 'rules' => [['type' => 'rule', 'condition' => 'equal', 'field' => 'element.id', 'value' => [$minus]]]];
    $discount = $add('shop_discount', ['cms_site_id' => $sites['свой'], 'name' => 'x', 'value_type' => 'F', 'value' => 500, 'currency_code' => 'RUB', 'is_active' => 1, 'is_last' => 0, 'conditions' => json_encode($rules)]);
    $add('shop_discount2auth_item', ['shop_discount_id' => $discount, 'auth_item_name' => 'guest']);

    $orderId = $add('shop_order', ['cms_site_id' => $sites['свой'], 'currency_code' => 'RUB', 'status_at' => 1, 'delivery_floor' => '', 'delivery_apartment_number' => '', 'delivery_comment' => '', 'code' => uniqid('buy')]);
    $visitor = $add('shop_user', ['cms_site_id' => $sites['свой'], 'shop_order_id' => $orderId]);
    $site = $siteClass::findOne($sites['свой']);
    $app->skeeks->site = $app->cms->cmsSite = $site;
    foreach (['_stores', '_supplierStores', '_shopTypePrices'] as $name) {
        $property = new ReflectionProperty($shop, $name);
        $property->setAccessible(true);
        $property->setValue($shop, null);
    }
    $property = new ReflectionProperty(ProductPriceHelper::class, '_shopDiscounts');
    $property->setAccessible(true);
    $property->setValue(null, false);

    $enter = static function (array $items = []) use ($shop, $visitor, $orderId, $add, $db) {
        $db->createCommand()->delete('{{%shop_order_item}}', ['shop_order_id' => $orderId])->execute();
        foreach ($items as $id) {
            $add('shop_order_item', ['shop_order_id' => $orderId, 'shop_product_id' => $id, 'quantity' => 1, 'amount' => 1, 'currency_code' => 'RUB', 'name' => 'Лежит <давно>']);
        }
        $shop->setCart(ShopUser::findOne($visitor));
    };
    $post = static function ($action, array $data) use ($app) {
        $request = new class extends yii\web\Request {
            public function getIsAjax() { return true; }
            public function getIsPost() { return true; }
        };
        $request->setBodyParams($data);
        $app->set('request', $request);

        return (array)(new CartController('cart', new yii\base\Module('shop')))->$action();
    };
    $basket = static function () use ($orderId) {
        return ShopOrderItem::find()->where(['shop_order_id' => $orderId])->orderBy('id')->all();
    };
    $checkout = static function () use ($orderId) {
        try {
            return ShopOrder::findOne($orderId)->refreshCheckoutItems() === null ?: true;
        } catch (yii\base\UserException $e) {
            return $e->getMessage();
        }
    };

    foreach (range(0, 23) as $bits) {
        $on = ['cart' => $bits & 1, 'free' => $bits >> 1 & 1, 'order' => $bits >> 2 & 1, 'only' => $bits >> 3];
        $site->shopSite->setAttributes(['is_show_cart' => $on['cart'], 'is_show_button_no_price' => $on['free'], 'is_show_product_no_quantity' => $on['order'], 'is_show_product_only_quantity' => $on['only']], false);
        foreach ($kinds as $kind => [$id, $isShown, $isPrice, $isStock]) {
            $about = "$kind, ".json_encode($on);
            $button = $on['cart'] && ($isPrice ? $isStock || $on['order'] : $on['free']);
            $expected = $isShown && $button;
            $elements = ProductPurchase::findElements([$id]);
            check(isset($elements[$id]) === $isShown, "$about: отбор");
            check((ProductPurchase::refusal($elements[$id] ?? null) === null) === $expected, "$about: правило");
            check((ProductPurchase::refusal($elements[$id] ?? null, true) === null) === ($expected || ($isShown && $on['cart'] && !$isPrice)), "$about: 1 клик");
            if ($isShown) {
                check(((new ProductCard($elements[$id]))->getAction() === ProductCard::ACTION_CART) === (bool)$button, "$about: карточка");
            }
            $enter();
            $answer = $post('actionAddProduct', ['product_id' => $id, 'quantity' => 1]);
            $reason = !$isShown ? 'больше не продаётся' : (!$on['cart'] ? 'корзину в этом магазине отключён' : (!$isPrice ? 'по запросу' : 'нет в наличии'));
            check($expected || strpos($answer['message'], $reason) !== false, "$about: причина отказа — ".$answer['message']);
            check((bool)$answer['success'] === $expected && $answer['message'] && count($basket()) === (int)$expected, "$about: в корзину — ".$answer['message']);
            if ($expected) {
                check((float)$basket()[0]->amount === ($isPrice ? 1000.0 : 0.0), "$about: цена позиции");
                check($checkout() === true, "$about: корзина приняла, оформление — нет");
            }
            if ($id !== 999999999) {
                // Лежавшее раньше: оформление не строже прежнего — отбор «только в наличии» и цена больше нуля проходят всегда.
                $enter([$id]);
                $listed = !$on['only'] || in_array($kind, ['простой', 'вариант', 'цена ноль', 'строки цены нет'], true);
                $pass = $isShown && (($listed && $isPrice) || $button);
                check(($checkout() === true) === (bool)$pass, "$about: лежавшее раньше — ".$checkout());
            }
        }
    }
    $site->shopSite->setAttributes(['is_show_cart' => 1, 'is_show_button_no_price' => 1, 'is_show_product_no_quantity' => 0, 'is_show_product_only_quantity' => 0], false);

    // Общий товар
    $enter();
    $answer = $post('actionAddProduct', ['product_id' => $parent, 'quantity' => 1]);
    check(!$answer['success'] && !$basket() && strpos($answer['message'], 'Выберите вариант') === 0, 'товар с вариантами: '.$answer['message']);
    // Отказ не трогает лежащее
    $enter([$kinds['простой'][0], $kinds['выключенный'][0]]);
    check(!$post('actionAddProduct', ['product_id' => $kinds['выключенный'][0], 'quantity' => 1])['success'], 'повторное добавление выключенного');
    check(array_map(static function ($i) { return (float)$i->quantity; }, $basket()) === [1.0, 1.0], 'лежащее осталось');
    check($post('actionUpdateBasket', ['basket_id' => $basket()[1]->id, 'quantity' => 4])['success'] && (float)$basket()[1]->quantity === 4.0, 'количество выключенного меняется');
    check(strpos($checkout(), 'Лежит &lt;давно&gt;') === false && strpos($checkout(), 'больше недоступен') !== false, 'оформление называет товар');
    // Набор
    $set = static function (array $ids) { return ['products' => array_map(static function ($id) { return ['product_id' => $id, 'quantity' => 1]; }, $ids)]; };
    $enter();
    $answer = $post('actionAddProducts', $set([$kinds['простой'][0], $kinds['остаток ноль'][0]]));
    check(!$answer['success'] && !$basket() && strpos($answer['message'], 'Товар «Товар &lt;') === 0, 'набор с недоступным: '.$answer['message']);
    $answer = $post('actionAddProducts', $set([$kinds['простой'][0], $kinds['чужой'][0]]));
    check(!$answer['success'] && !$basket(), 'набор с чужим');
    check($post('actionAddProducts', $set([$kinds['простой'][0], $kinds['вариант'][0]]))['success'] && count($basket()) === 2, 'набор целиком');
    // Скидка больше цены: ноль разрешён, минус — нет
    $enter([$minus]);
    check(strpos((string)$checkout(), 'больше нет цены') !== false, 'отрицательная цена не оформляется');
    // «1 клик» отвечает отказом, а не ошибкой
    $orders = ShopOrder::find()->count();
    foreach (['чужой', 'выключенный', 'остаток ноль'] as $kind) {
        $answer = $post('actionBuyOneClick', ['product_id' => $kinds[$kind][0], 'quantity' => 1, 'phone' => '+7 903 000-00-00']);
        check(!$answer['success'] && preg_match('~не продаётся|нет в наличии~u', $answer['message']), "$kind: 1 клик — ".$answer['message']);
    }
    check(ShopOrder::find()->count() === $orders, 'отказ не создал заказ');
    echo "OK, проверок $checks\n";
} catch (Throwable $e) {
    echo $e->getMessage(), $e instanceof RuntimeException ? '' : ' '.$e->getFile().':'.$e->getLine(), "\n";
    $code = 1;
} finally {
    if ($db->getTransaction()) {
        $tx->rollBack();
    }
}
exit($code ?? 0);
