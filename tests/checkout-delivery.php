<?php
// Integration test against a LOCAL site only. Every database change is rolled back.
// Checkout delivery: the shop alone owns the delivery price, a saved address belongs to the customer of the order.
// CHECKOUT_DELIVERY_TEST=local [TEST_APP_ROOT=/app] php tests/checkout-delivery.php
if (getenv('CHECKOUT_DELIVERY_TEST') !== 'local') { throw new RuntimeException('Set CHECKOUT_DELIVERY_TEST=local on a disposable local site.'); }
require (getenv('TEST_APP_ROOT') ?: '/app').'/vendor/skeeks/cms/tests/support/web-app.php';
use skeeks\cms\models\CmsUser;
use skeeks\cms\models\CmsUserAddress;
use skeeks\cms\shop\delivery\pickup\PickupDeliveryHandler;
use skeeks\cms\shop\delivery\simple\SimpleDeliveryHandler;
use skeeks\cms\shop\models\ShopDelivery;
use skeeks\cms\shop\models\ShopOrder;
use skeeks\cms\shop\models\ShopStore;

$checks = 0;
function check($value, $message) { global $checks; if (!$value) { throw new RuntimeException('FAIL: '.$message); } ++$checks; }
$db = Yii::$app->db; $site = Yii::$app->skeeks->site->id;
$tx = $db->beginTransaction();
try {
    $customer = static function ($name) use ($site) { $user = new CmsUser(); $user->cms_site_id = $site; $user->first_name = $name; $user->generateAuthKey(); check($user->save(false), 'a customer'); return $user; };
    $address = static function ($user, array $data) { $row = new CmsUserAddress(); $row->cms_user_id = $user->id; $row->latitude = 0; $row->longitude = 0; $row->setAttributes($data); check($row->save(), 'an address '.json_encode($row->errors)); return $row; };
    $delivery = static function ($component, $price) use ($site) { $row = new ShopDelivery(); $row->setAttributes(['cms_site_id' => $site, 'name' => 'Test '.$component, 'component' => $component, 'price' => $price, 'is_active' => 1]); check($row->save(), 'a delivery '.json_encode($row->errors)); return $row; };
    $order = static function ($delivery, $user = null, array $data = [], $placed = 0) use ($site) {
        $order = new ShopOrder(); $order->cms_site_id = $site; $order->shop_delivery_id = $delivery->id; $order->cms_user_id = $user ? $user->id : null;
        $order->delivery_handler_data_jsoned = $data ? json_encode($data) : null; $order->is_created = $placed; $order->validate(); check($order->save(false), 'an order');
        return ShopOrder::findOne($order->id);
    };
    $anna = $customer('Anna'); $boris = $customer('Boris');
    foreach (['simple' => SimpleDeliveryHandler::class, 'pickup' => PickupDeliveryHandler::class] as $component => $class) {
        Yii::$app->shop->deliveryHandlers[$component] = ['class' => $class]; $method = $delivery($component, 300);
        $model = $order($method)->deliveryHandlerCheckoutModel; $model->load([$model->formName() => ['price' => '1', 'address' => 'Street, 1']]);
        check($model->price === null && (float)$model->money->amount === 300.0, "$component: a price from the request is ignored"); check(!array_key_exists('price', $model->getStoredDeliveryData()), "$component: no price is stored");
        $draft = $order($method, null, ['price' => '1', 'address' => 'Street, 1']); check((float)$method->getMoneyForOrder($draft)->amount === 300.0, "$component: a price stored in a cart is not used");
        $draft->recalculate(); check((float)$draft->delivery_amount === 300.0 && !array_key_exists('price', $draft->deliveryHandlerData), "$component: a cart is cleaned"); check($component !== 'simple' || $draft->deliveryHandlerData['address'] === 'Street, 1', 'the rest of the data stays');
        $draft = $order($method, null, ['price' => '1']); $draft->is_created = 1; $draft->isNotifyEmailCreated = false; check($draft->save(false), 'placed'); $draft = ShopOrder::findOne($draft->id);
        check((float)$draft->delivery_amount === 300.0 && !array_key_exists('price', $draft->deliveryHandlerData), "$component: it does not leave with the order"); $draft->recalculate(); check((float)$draft->delivery_amount === 300.0, "$component: nor comes back later");
        $placed = $order($method, null, ['price' => '500'], 1); $placed->recalculate(); check((float)$placed->delivery_amount === 500.0 && $placed->deliveryHandlerData['price'] === '500', "$component: a placed order keeps its price");
        check($placed->deliveryHandlerCheckoutModel->getStoredDeliveryData()['price'] === '500', "$component: nor loses it when stored again"); $placed->deliveryHandlerCheckoutModel->load([$model->formName() => ['price' => '1']]); check((string)$placed->deliveryHandlerCheckoutModel->price === '500', "$component: and does not take another one from a request");
    }
    $method = $delivery('simple', 300);
    $own = $address($anna, ['value' => 'Garden, 7', 'entrance' => '2', 'floor' => '3', 'apartment_number' => '14', 'comment' => 'ring', 'latitude' => 55.75, 'longitude' => 37.61]); $foreign = $address($boris, ['value' => 'Foreign, 1']);
    $prepare = static function ($user, array $data) use ($order, $method) { $model = $order($method, $user)->deliveryHandlerCheckoutModel; $model->load(['SimpleCheckoutModel' => $data]); return [$model->prepareBuyerData(), $model]; };
    $refusals = [];
    foreach (['foreign' => [$anna, $foreign->id], 'missing' => [$anna, 2147483000], 'negative' => [$anna, -1], 'a guest' => [null, $own->id]] as $what => $case) {
        list($ok, $model) = $prepare($case[0], ['cms_user_address_id' => $case[1], 'address' => 'Street, 1']); check(!$ok && !$model->validate(), $what.': refused'); $refusals[] = $model->getFirstError('cms_user_address_id');
        $target = new ShopOrder(); $target->cms_user_id = $case[0] ? $case[0]->id : null; $model->modifyOrder($target); check($target->cms_user_address_id === null && $target->delivery_address === 'Street, 1', $what.': never reaches an order');
    }
    check(count(array_unique($refusals)) === 1 && $refusals[0], 'every refusal reads the same');
    foreach (['', null, '0'] as $empty) { check($prepare(null, ['cms_user_address_id' => $empty, 'address' => 'Street, 1'])[0], 'no saved address is fine'); }
    list($ok, $model) = $prepare($anna, ['cms_user_address_id' => $own->id]); check($ok && [$model->address, $model->entrance, $model->floor, $model->apartment_number, $model->comment, (float)$model->latitude] === ['Garden, 7', '2', '3', '14', 'ring', 55.75] && (int)$model->cms_user_address_id === $own->id, 'an empty address is filled from the saved one');
    $same = ['cms_user_address_id' => $own->id, 'address' => ' Garden, 7', 'entrance' => '2', 'floor' => '3', 'apartment_number' => '14'];
    list($ok, $model) = $prepare($anna, $same + ['comment' => 'do not ring']); check($ok && (int)$model->cms_user_address_id === $own->id && $model->comment === 'do not ring', 'a comment is not another address');
    list(, $model) = $prepare($anna, ['address' => '<b>1</b>', 'comment' => '"&']); $visible = $model->getVisibleAttributes(); check($visible['address']['value'] === '&lt;b&gt;1&lt;/b&gt;' && $visible['comment']['value'] === '&quot;&amp;', 'the typed text is shown as text');
    foreach (['address' => 'Field, 3', 'entrance' => '1', 'floor' => '9', 'apartment_number' => '15'] as $field => $value) { list($ok, $model) = $prepare($anna, [$field => $value] + $same); check($ok && !$model->cms_user_address_id && $model->$field === $value, $field.': the typed value wins'); }
    $pickup = $delivery('pickup', 0); $store = new ShopStore(); $store->setAttributes(['name' => 'Test store', 'address' => 'Store, '.uniqid(), 'cms_site_id' => $site, 'is_active' => 1]); check($store->save(false), 'a store');
    $pick = static function ($id) use ($order, $pickup) { $model = $order($pickup)->deliveryHandlerCheckoutModel; $model->load(['PickupCheckoutModel' => ['shop_store_id' => $id]]); return $model->prepareBuyerData(); };
    check($pick($store->id) && $pick(''), 'a store of the site, or none yet'); check(!$pick(2147483000), 'a missing store'); $store->updateAttributes(['is_active' => 0]); check(!$pick($store->id), 'a closed store');
} finally { $tx->rollBack(); }
echo "OK: $checks checks\n";
