<?php
/**
 * Расчёт карточки товара (helpers\ProductCard): методы штатной карточки и набор для посетителя.
 *
 * - показ цены, «от», старая цена, процент, кнопка и наличие при всех сочетаниях настроек;
 * - при скрытой цене в наборе нет ни цены, ни старой цены, ни скидки, ни одного числа, по которому их узнать;
 * - в наборе только описанные поля: закупочной цены, типа цен, количества и складов нет;
 * - набор не меняет саму цену и не зависит от того, напечатана ли карточка раньше;
 * - с данными списка и без них ответ один; другой покупатель, купон и сайт получают своё.
 *
 * База стенда, всё в транзакции с откатом, свой сайт.
 * PRODUCT_CARD_TEST=local php -d short_open_tag=1 tests/product-card.php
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

use skeeks\cms\shop\helpers\ProductCard;
use skeeks\cms\shop\helpers\ProductCardData;
use skeeks\cms\shop\helpers\ProductPriceHelper;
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
function same($expected, $actual, $message)
{
    check($expected === $actual, $message.': ждали '.json_encode($expected, JSON_UNESCAPED_UNICODE).', получили '.json_encode($actual, JSON_UNESCAPED_UNICODE));
}

$app = Yii::$app;
$app->language = 'ru';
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
    $makeSite = static function ($name) use ($add) {
        $id = $add('cms_site', ['name' => $name, 'is_active' => 1]);
        $add('shop_site', ['id' => $id, 'is_show_product_only_quantity' => 0]);

        return $id;
    };
    $siteId = $makeSite('Карточка');
    $otherSite = $makeSite('Другой');
    $store = $add('shop_store', ['cms_site_id' => $siteId, 'name' => 'Склад']);
    $second = $add('shop_store', ['cms_site_id' => $siteId, 'name' => 'Второй']);
    $supplier = $add('shop_store', ['cms_site_id' => $siteId, 'name' => 'Поставщик', 'is_supplier' => 1]);
    $foreign = $add('shop_store', ['cms_site_id' => $otherSite, 'name' => 'Чужой']);
    $retail = $add('shop_type_price', ['cms_site_id' => $siteId, 'name' => 'Розничная', 'is_default' => 1]);
    $opt = $add('shop_type_price', ['cms_site_id' => $siteId, 'name' => 'Оптовая']);
    $purchase = $add('shop_type_price', ['cms_site_id' => $siteId, 'name' => 'Закупочная', 'is_purchase' => 1]);
    $add('shop_type_price', ['cms_site_id' => $otherSite, 'name' => 'Розничная', 'is_default' => 1]);
    $add('auth_item', ['name' => $role = 'card-test-'.$siteId, 'type' => 1]);
    $add('shop_type_price2auth_item', ['shop_type_price_id' => $opt, 'auth_item_name' => $role]);
    $db->createCommand()->upsert('{{%money_currency}}', ['code' => 'USD', 'is_active' => 1, 'course' => 80, 'name' => 'Доллар', 'priority' => 200])->execute();
    $db->createCommand()->delete('{{%cms_measure}}', ['code' => 'card'])->execute();
    $add('cms_measure', ['code' => 'card', 'name' => 'Квадратный метр', 'symbol' => 'м²']);
    $db->createCommand()->update('{{%cms_content_property}}', ['is_sticker' => null])->execute();
    $list = 'skeeks\cms\relatedProperties\propertyTypes\PropertyTypeList';
    $label = [];
    foreach (['many' => 'selectMulti', 'one' => 'select'] as $code => $element) {
        $label[$code] = $add('cms_content_property', ['cms_site_id' => $siteId, 'name' => $code, 'code' => "cardLabel$code", 'property_type' => 'L', 'component' => $list, 'is_multiple' => $code === 'many' ? 1 : 0, 'component_settings' => serialize(['fieldElement' => $element])]);
        $add('cms_content_property2content', ['cms_content_property_id' => $label[$code], 'cms_content_id' => $contentId]);
    }
    $enum = [
        'hit' => $add('cms_content_property_enum', ['property_id' => $label['many'], 'code' => 'hit', 'value' => 'Хит <1>', 'color' => '#f00', 'priority' => 1]),
        'new' => $add('cms_content_property_enum', ['property_id' => $label['many'], 'code' => 'new', 'value' => 'Новинка', 'priority' => 2]),
        'one' => $add('cms_content_property_enum', ['property_id' => $label['one'], 'code' => 'one', 'value' => 'Одна']),
    ];

    $n = 0;
    $make = static function (array $x = []) use (&$n, $add, $contentId, $siteId, $store, $retail) {
        $n++;
        $x += ['name' => "Товар $n", 'type' => 'simple', 'parent' => null, 'main' => null, 'prices' => [$retail => 1000], 'stock' => [$store => 5], 'measure' => 'card', 'labels' => []];
        $id = $add('cms_content_element', ['content_id' => $contentId, 'cms_site_id' => $siteId, 'code' => "card-$siteId-$n", 'name' => $x['name'], 'active' => 'Y', 'priority' => 500, 'published_at' => 1, 'meta_title' => '', 'seo_h1' => '', 'main_cce_id' => $x['main']]);
        $add('shop_product', ['id' => $id, 'quantity' => 0, 'measure_code' => $x['measure'], 'product_type' => $x['type'], 'offers_pid' => $x['parent']]);
        foreach ($x['prices'] as $type => $price) {
            [$price, $currency] = (array)$price + [1 => 'RUB'];
            $add('shop_product_price', ['product_id' => $id, 'type_price_id' => $type, 'price' => $price, 'currency_code' => $currency]);
        }
        foreach ($x['stock'] as $where => $quantity) {
            $add('shop_store_product', ['shop_store_id' => $where, 'shop_product_id' => $id, 'quantity' => $quantity, 'name' => 'x', 'external_id' => "card-$id-$where"]);
        }
        foreach ($x['labels'] as $propertyId => $values) {
            foreach ((array)$values as $value) {
                $add('cms_content_element_property', ['element_id' => $id, 'property_id' => $propertyId, 'value' => (string)$value, 'value_enum' => $value, 'value_enum_id' => $value, 'value_string' => (string)$value]);
            }
        }

        return $id;
    };
    $id = [];
    $id['простой'] = $make(['name' => 'Плитка "А" <20>', 'prices' => [$retail => 1000, $opt => 700, $purchase => 333], 'labels' => [$label['many'] => [$enum['hit'], $enum['new']], $label['one'] => $enum['one']]]);
    $id['со скидкой'] = $make();
    $id['доля процента'] = $make();
    $id['ноль'] = $make(['prices' => [$retail => 0]]);
    $id['без цены'] = $make(['prices' => []]);
    $id['в долларах'] = $make(['prices' => [$retail => [12.5, 'USD']]]);
    $id['остаток ноль'] = $make(['stock' => [$store => 0]]);
    $id['ноль без остатка'] = $make(['prices' => [$retail => 0], 'stock' => [$store => 0]]);
    $id['остаток меньше нуля'] = $make(['stock' => [$store => 5, $second => -7]]);
    $id['сумма по складам'] = $make(['stock' => [$store => 5, $second => 0]]);
    $id['без строк остатка'] = $make(['stock' => []]);
    $id['у поставщика'] = $make(['stock' => [$supplier => 3]]);
    $id['на чужом складе'] = $make(['stock' => [$foreign => 3]]);
    $id['без единицы'] = $make(['measure' => null]);
    $id['с предложениями'] = $make(['name' => 'Общий', 'type' => 'offers', 'prices' => [], 'stock' => []]);
    $offer = $make(['type' => 'offer', 'parent' => $id['с предложениями'], 'prices' => [$retail => 1500]]);
    $make(['type' => 'offer', 'parent' => $id['с предложениями'], 'prices' => [$retail => 1200, $opt => 900]]);
    $id['с предложениями и своим остатком'] = $make(['type' => 'offers', 'prices' => [$retail => 500]]);
    $main = $make(['name' => 'Главный', 'labels' => [$label['many'] => $enum['new']]]);
    $id['привязан'] = $make(['name' => 'Свой', 'main' => $main, 'prices' => [$retail => 640]]);
    $id['привязан к предложению'] = $make(['name' => 'Свой', 'main' => $offer]);

    $discount = static function (array $row, $elementId, array $roles = ['guest']) use ($add, $siteId) {
        $rules = $elementId ? json_encode(['type' => 'group', 'condition' => 'equal', 'rules_type' => 'and', 'rules' => [['type' => 'rule', 'condition' => 'equal', 'field' => 'element.id', 'value' => [$elementId]]]]) : null;
        $discountId = $add('shop_discount', $row + ['cms_site_id' => $siteId, 'name' => 'x', 'value_type' => 'P', 'currency_code' => 'RUB', 'is_active' => 1, 'is_last' => 0, 'conditions' => $rules]);
        foreach ($roles as $name) {
            $add('shop_discount2auth_item', ['shop_discount_id' => $discountId, 'auth_item_name' => $name]);
        }

        return $discountId;
    };
    $tenPercent = $discount(['value' => 10], $id['со скидкой']);
    $discount(['value' => 0.3], $id['доля процента']);
    $coupon = $add('shop_discount_coupon', ['shop_discount_id' => $discount(['value' => 50], null, []), 'coupon' => "CARD$siteId", 'is_active' => 1, 'max_use' => 9]);

    $user = $add('cms_user', ['cms_site_id' => $siteId, 'username' => "card-$siteId", 'auth_key' => 'x', 'password_hash' => '-', 'is_active' => 1]);
    $add('auth_assignment', ['item_name' => $role, 'cms_user_id' => $user]);
    $app->authManager->invalidateCache();
    $visitor = static function ($userId) use ($add, $siteId) {
        $orderId = $add('shop_order', ['cms_site_id' => $siteId, 'cms_user_id' => $userId, 'currency_code' => 'RUB', 'status_at' => 1, 'delivery_floor' => '', 'delivery_apartment_number' => '', 'delivery_comment' => '', 'code' => uniqid('card')]);

        return $add('shop_user', ['cms_site_id' => $siteId, 'cms_user_id' => $userId, 'shop_order_id' => $orderId]);
    };
    [$guest, $marked, $withCoupon, $buyer] = [$visitor(null), $visitor(null), $visitor(null), $visitor($user)];
    $add('shop_order2discount_coupon', ['order_id' => ShopUser::findOne($withCoupon)->shop_order_id, 'discount_coupon_id' => $coupon]);
    $add('shop_favorite_product', ['shop_user_id' => $marked, 'shop_product_id' => $id['простой']]);
    $add('cms_compare_element', ['shop_user_id' => $marked, 'cms_content_element_id' => $id['со скидкой']]);

    // Окружение одного показа: сайт, покупатель, настройки
    $stores = new ReflectionProperty($shop, '_stores');
    $suppliers = new ReflectionProperty($shop, '_supplierStores');
    $prices = new ReflectionProperty($shop, '_shopTypePrices');
    $sticker = new ReflectionProperty($shop, '_cms_content_sticker_property');
    $discounts = new ReflectionProperty(ProductPriceHelper::class, '_shopDiscounts');
    foreach ([$stores, $suppliers, $prices, $sticker, $discounts] as $property) {
        $property->setAccessible(true);
    }
    $enter = static function ($site, $shopUserId) use ($app, $shop, $siteClass, $stores, $suppliers, $prices, $discounts) {
        $app->skeeks->site = $app->cms->cmsSite = $siteClass::findOne($site);
        $shopUser = $shopUserId ? ShopUser::findOne($shopUserId) : new ShopUser();
        $shop->setCart($shopUser);
        $app->user->setIdentity($shopUser->cms_user_id ? $app->user->identityClass::findOne($shopUser->cms_user_id) : null);
        foreach ([$stores, $suppliers, $prices] as $property) {
            $property->setValue($shop, null);
        }
        $discounts->setValue(null, false); // на сайте список скидок живёт один запрос
    };
    $settings = static function (array $on) use ($app) {
        foreach (['is_show_prices', 'is_show_prices_only_quantity', 'is_show_product_no_quantity', 'is_show_cart', 'is_show_button_no_price'] as $flag) {
            foreach ([$app->skeeks->site->shopSite, $app->cms->cmsSite->shopSite] as $shopSite) {
                $shopSite->$flag = (int)in_array(substr($flag, 8), $on, true);
            }
        }
    };
    $models = static function (array $ids) {
        return ShopCmsContentElement::find()->where([ShopCmsContentElement::tableName().'.id' => $ids])->indexBy('id')->all();
    };
    $card = static function ($kind, $withData = false) use ($models, $id, $shop) {
        $model = $models([$id[$kind]])[$id[$kind]];

        return new ProductCard($model, $withData ? ProductCardData::load([$model], $shop) : null);
    };
    $text = static function ($value) {
        return is_string($value) ? str_replace(["\u{a0}", "\u{202f}"], ' ', $value) : $value;
    };
    $set = static function ($kind) use ($card, $text) {
        return array_map($text, $card($kind)->getVisitorData());
    };
    $part = static function ($kind, array $fields) use ($set) {
        $data = $set($kind);

        return array_map(static function ($field) use ($data) {
            return $data[$field];
        }, $fields);
    };
    $sticker->setValue($shop, skeeks\cms\models\CmsContentProperty::findOne($label['many']));
    $enter($siteId, $guest);
    $settings(['prices', 'cart']);

    // Набор целиком: и поля, и значения. Новое поле обязано пройти через этот список.
    same([
        'id' => $id['простой'], 'name' => 'Плитка "А" <20>', 'url' => ShopCmsContentElement::findOne($id['простой'])->url,
        'price' => '1 000 ₽', 'old_price' => null, 'discount' => null, 'price_from' => false, 'unit' => 'м²',
        'availability' => 'В наличии', 'availability_code' => 'in_stock', 'action' => 'cart', 'action_text' => 'В корзину',
        'labels' => [['text' => 'Хит <1>', 'code' => 'hit', 'color' => '#f00'], ['text' => 'Новинка', 'code' => 'new', 'color' => null]],
    ], $set('простой'), 'набор простого товара');

    // Цена
    $money = ['price', 'old_price', 'discount', 'price_from'];
    same(['900 ₽', '1 000 ₽', '-10%', false], $part('со скидкой', $money), 'скидка');
    same(['997 ₽', '1 000 ₽', null, false], $part('доля процента', $money), 'скидка меньше процента');
    check($card('доля процента')->hasDiscount() && $card('доля процента')->getDiscountPercent() === null, 'карточка знает о скидке меньше процента');
    same([null, null, null, false], $part('ноль', $money), 'цена ноль');
    same([null, null, null, false], $part('без цены', $money), 'цены нет');
    same(['1 000 ₽', null, null, false], $part('в долларах', $money), 'цена в другой валюте');
    same(['от 1 200 ₽', null, null, true], $part('с предложениями', $money), 'самое дешёвое предложение');
    same(null, $set('без единицы')['unit'], 'товар без единицы');

    // Наличие и кнопка
    $state = ['availability_code', 'action'];
    foreach (['остаток ноль' => ['out_of_stock', 'more'], 'ноль без остатка' => ['out_of_stock', 'more'], 'остаток меньше нуля' => ['out_of_stock', 'more'], 'сумма по складам' => ['in_stock', 'cart'], 'без строк остатка' => [null, 'cart'], 'на чужом складе' => [null, 'cart'],
        'у поставщика' => ['in_stock', 'cart'], 'с предложениями' => [null, 'more'], 'с предложениями и своим остатком' => [null, 'more'], 'ноль' => ['in_stock', 'more'], 'без цены' => ['in_stock', 'more']] as $kind => $expected) {
        same($expected, $part($kind, $state), "$kind: наличие и кнопка");
    }
    same(['Нет в наличии', 'Подробнее'], $part('остаток ноль', ['availability', 'action_text']), 'подписи');
    $settings(['prices', 'cart', 'product_no_quantity']);
    same(['Под заказ', 'cart'], $part('остаток ноль', ['availability', 'action']), 'заказ без остатка разрешён');
    same('more', $set('ноль')['action'], 'заказ без остатка не открывает корзину товару без цены');
    $settings(['prices', 'cart', 'button_no_price']);
    same('cart', $set('ноль')['action'], 'корзина для товара без цены');
    same(['Под заказ', 'on_order', 'cart'], $part('ноль без остатка', ['availability', 'availability_code', 'action']), 'без цены и остатка, но в корзину можно — под заказ');
    same(['in_stock', 'cart'], $part('ноль', $state), 'без цены, остаток есть');
    same(['out_of_stock', 'more'], $part('остаток ноль', $state), 'правило товара без цены не делает доступным товар с ценой');
    same('more', $set('с предложениями')['action'], 'товар с предложениями — только «подробнее»');
    check($card('ноль')->isFreeCartAction() && !$card('простой')->isFreeCartAction(), 'правило товара без цены');
    $settings(['prices', 'button_no_price', 'product_no_quantity']);
    same(['on_order', 'more'], $part('остаток ноль', $state), 'корзина выключена, но заказ без остатка разрешён');
    foreach (['простой', 'ноль'] as $kind) {
        same('more', $set($kind)['action'], "$kind: корзина выключена");
        check(!$card($kind)->isFreeCartAction(), "$kind: корзина выключена, правило товара без цены не действует");
    }

    // Скрытая цена
    $hidden = [null, null, null, false];
    $settings(['cart']);
    foreach (array_keys($id) as $kind) {
        same($hidden, $part($kind, $money), "$kind: цены выключены");
        $data = $set($kind);
        unset($data['id'], $data['name'], $data['url'], $data['labels']);
        check(!preg_match('~\d~', json_encode($data, JSON_UNESCAPED_UNICODE)), "$kind: при скрытой цене в наборе нет чисел");
    }
    check($card('со скидкой')->getDiscountPercent() == 10 && !$card('со скидкой')->isPriceVisible(), 'штатная карточка показывает процент и при скрытой цене');
    $settings(['prices', 'prices_only_quantity']);
    foreach (['остаток ноль' => false, 'остаток меньше нуля' => false, 'простой' => true, 'без строк остатка' => true, 'на чужом складе' => true, 'у поставщика' => true] as $kind => $visible) {
        same($visible, $card($kind)->isPriceVisible(), "$kind: цены только в наличии");
        same($visible, $set($kind)['price'] !== null, "$kind: цены только в наличии, набор");
    }
    $settings(['prices', 'prices_only_quantity', 'product_no_quantity']);
    check($card('остаток ноль')->isPriceVisible(), 'заказ без остатка разрешён — цена видна');

    // Чьи название и метки
    $settings(['prices', 'cart']);
    same(['Главный', '640 ₽'], $part('привязан', ['name', 'price']), 'название главного, цена своя');
    same(['new'], array_column($set('привязан')['labels'], 'code'), 'метки главного');
    same(['Свой', 'Общий'], [$card('привязан')->getOwnName(), $card('привязан к предложению')->getName()], 'своё название; главный — предложение');
    $sticker->setValue($shop, skeeks\cms\models\CmsContentProperty::findOne($label['one']));
    same([['text' => 'Одна', 'code' => 'one', 'color' => null]], $set('простой')['labels'], 'метка из поля с одним значением');
    same([], $set('ноль')['labels'], 'метки нет');
    $sticker->setValue($shop, null);
    same([], $set('простой')['labels'], 'поле метки не выбрано');

    // Набор не трогает цену: карточка печатает data-amount до перевода в валюту сайта
    $usd = $card('в долларах');
    $before = $usd->getVisitorData();
    check((float)$usd->getPriceMoney()->getAmount() === 12.5, 'набор оставил цену в её валюте');
    $printed = (string)$usd->getPriceMoney();
    check((float)$usd->getPriceMoney()->getAmount() === 1000.0, 'печать переводит цену: от этого зависит вторая data-amount карточки');
    same($before, $usd->getVisitorData(), 'набор после печати карточки тот же');
    same($before['price'], $printed, 'цена набора и карточки одна');

    // Срок действия скидки сейчас на цену не влияет: проверяется только её включённость (важно для будущего кеша)
    $db->createCommand()->update('{{%shop_discount}}', ['active_to' => 1], ['id' => $tenPercent])->execute();
    $enter($siteId, $guest);
    $settings(['prices', 'cart']);
    same('900 ₽', $set('со скидкой')['price'], 'скидка с прошедшим сроком действует, пока включена');

    // Один ответ с данными списка и без них; карточка простого товара у списка не делает запросов
    $all = $models(array_values($id));
    $data = ProductCardData::load($all, $shop);
    foreach ($id as $kind => $one) {
        $listed = new ProductCard($all[$one], $data);
        same($card($kind)->getVisitorData() + $card($kind)->getVisitorMarks(), $listed->getVisitorData() + $listed->getVisitorMarks(), "$kind: с данными списка и без них");
    }
    // Набор по частям: те же значения, а чего не просили — ни в ответе, ни в запросах к базе
    $sticker->setValue($shop, skeeks\cms\models\CmsContentProperty::findOne($label['many']));
    foreach ($id as $kind => $one) {
        $full = $card($kind)->getVisitorData();
        foreach ([['price', 'old_price'], ['availability_code', 'action'], ['unit'], ['labels'], ['name']] as $fields) {
            same(array_intersect_key($full, array_flip($fields)), $card($kind)->getVisitorData($fields), "$kind: ".implode(', ', $fields));
        }
        $fresh = $models([$one]);
        $light = ProductCardData::load($fresh, $shop, [ProductCardData::LABELS]);
        same(array_intersect_key($full, array_flip(['id', 'name', 'url', 'labels'])), (new ProductCard($fresh[$one], $light, false))->getVisitorData(['id', 'name', 'url', 'labels']), "$kind: карточка без цены");
    }
    $sql = static function ($call) {
        Yii::getLogger()->flushInterval = PHP_INT_MAX;
        $from = count(Yii::getLogger()->messages);
        $call();

        return implode("\n", array_map(static function ($m) { return is_string($m[0]) ? $m[0] : ''; }, array_slice(Yii::getLogger()->messages, $from)));
    };
    foreach ([[[], ['shop_product_price', 'shop_store_product', 'shop_favorite', 'cms_compare', 'cms_measure', 'cms_storage_file']], [[ProductCardData::PRICE], ['shop_favorite', 'cms_compare', 'cms_storage_file']], [[ProductCardData::MARKS], ['shop_product_price', 'shop_store_product']]] as [$need, $tables]) {
        $fresh = $models(array_values($id));
        $got = $sql(static function () use ($fresh, $shop, $need) { ProductCardData::load($fresh, $shop, $need); });
        foreach ($tables as $table) {
            check(strpos($got, "FROM `$table") === false, 'загружено лишнее для '.json_encode($need).": $table");
        }
    }
    $sticker->setValue($shop, null);

    new ProductCard($all[$id['простой']], $data);
    $queries = static function () {
        return count(array_filter(Yii::getLogger()->messages, static function ($m) {
            return $m[1] === yii\log\Logger::LEVEL_PROFILE_BEGIN && strpos($m[2], 'yii\db\Command::') === 0;
        }));
    };
    Yii::getLogger()->flushInterval = PHP_INT_MAX;
    $was = $queries();
    foreach (['простой', 'ноль', 'остаток ноль', 'в долларах'] as $kind) {
        $listed = new ProductCard($all[$id[$kind]], $data);
        $listed->getAction();
        $listed->getAvailability();
        $listed->getVisitorMarks();
    }
    same($was, $queries(), 'расчёт карточки списка не делает запросов');
    $card('простой');
    check($queries() > $was, 'счётчик запросов работает');
    $foreignData = ProductCardData::load([$all[$id['ноль']]], $shop);
    same($set('простой'), array_map($text, (new ProductCard($models([$id['простой']])[$id['простой']], $foreignData))->getVisitorData()), 'данные другого списка не используются');

    // Посетители по очереди
    $marks = static function ($kind) use ($card) {
        return array_values($card($kind)->getVisitorMarks());
    };
    $enter($siteId, $marked);
    $settings(['prices', 'cart']);
    same([[true, false], [false, true]], [$marks('простой'), $marks('со скидкой')], 'отметки');
    check(array_intersect_key($set('простой'), ['is_favorite' => 1, 'is_compared' => 1]) === [], 'отметки отдельно от набора');
    $enter($siteId, $withCoupon);
    $settings(['prices', 'cart']);
    same(['500 ₽', '1 000 ₽', '-50%', false], $part('простой', $money), 'купон');
    same([false, false], $marks('простой'), 'отметки другого гостя не видны');
    $enter($siteId, $buyer);
    $settings(['prices', 'cart']);
    same(['700 ₽', '1 000 ₽', '-30%', false], $part('простой', $money), 'цена оптовика');
    same('от 900 ₽', $set('с предложениями')['price'], 'предложение оптовика');
    $settings(['cart']);
    same($hidden, $part('простой', $money), 'оптовику цены тоже скрыты');
    $enter($siteId, null);
    $settings(['prices', 'cart']);
    same(['1 000 ₽', null, null, false], $part('простой', $money), 'после оптовика и купона новый гость видит свою цену');

    // Другой сайт: склады и типы цен свои
    $enter($otherSite, null);
    $settings(['prices', 'cart']);
    same([null, null, null, false], $part('простой', $money), 'цены другого сайта не видны');
    same('in_stock', $set('на чужом складе')['availability_code'], 'остаток склада этого сайта');
    same(null, $set('простой')['availability_code'], 'остатка на складах этого сайта нет');

    check((new ReflectionClass(ProductCard::class))->getStaticProperties() === [], 'между показами ничего не хранится');
} finally {
    $tx->rollBack();
}
echo "OK: проверок $checks\n";
