<?php
/**
 * «Канал заказа» на базе стенда, в транзакции с откатом: значения, проверка, подпись,
 * внешняя система; у старых заказов канала нет. (НДС позиции по ставке товара — ветка
 * ycp-order-item-vat, выйдет позже вместе с подписью «в т.ч. НДС» в теме.)
 *
 * ORDER_CHANNEL_TEST=local php -d bcmath.scale=8 tests/order-channel-stand.php
 */
if (getenv('ORDER_CHANNEL_TEST') !== 'local') {
    throw new RuntimeException('Set ORDER_CHANNEL_TEST=local.');
}
define('ROOT_DIR', getenv('TEST_APP_ROOT') ?: '/app');
define('YII_ENV', 'dev');
define('YII_DEBUG', true);
require ROOT_DIR.'/vendor/skeeks/cms/bootstrap.php';
$config = new Yiisoft\Config\Config(new Yiisoft\Config\ConfigPaths(ROOT_DIR, 'config'), null, [Yiisoft\Config\Modifier\RecursiveMerge::groups('web', 'web-'.ENV, 'params', 'params-web-'.ENV)], 'params-web-'.ENV);
$c = $config->get($config->has('web-'.ENV) ? 'web-'.ENV : 'web');
$c['components']['request']['scriptFile'] = ROOT_DIR.'/frontend/web/index.php';
$c['components']['request']['scriptUrl'] = '/index.php';
$c['components']['request']['hostInfo'] = 'http://localhost:8080';
$c['components']['user']['enableSession'] = false;
new yii\web\Application($c);
Yii::$app->errorHandler->unregister();

use skeeks\cms\shop\models\ShopCmsContentElement;
use skeeks\cms\shop\models\ShopOrder;
use skeeks\cms\shop\models\ShopOrderItem;
use skeeks\cms\shop\models\ShopProduct;

$checks = 0;
function check($ok, $message)
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException('FAIL: '.$message);
    }
    ++$checks;
    echo "ok   {$message}\n";
}

function orderWithLine($product, $amount, $quantity, $vatRate, $created)
{
    $order = new ShopOrder(['is_created' => 0, 'currency_code' => 'RUB', 'status_at' => time(), 'cms_site_id' => Yii::$app->skeeks->site->id, 'code' => Yii::$app->security->generateRandomString(), 'order_type' => 'sale', 'is_order' => 1]);
    if (!$order->save()) { throw new RuntimeException(json_encode($order->errors, JSON_UNESCAPED_UNICODE)); }
    $item = new ShopOrderItem([
        'shop_order_id' => $order->id, 'shop_product_id' => $product->id, 'name' => 'НДС тест',
        'quantity' => $quantity, 'amount' => $amount, 'discount_amount' => 0, 'currency_code' => 'RUB', 'vat_rate' => $vatRate,
    ]);
    $item->save(false);
    $order = ShopOrder::findOne($order->id);
    if ($created) {
        $order->updateAttributes(['is_created' => 1]);
    }
    return ShopOrder::findOne($order->id);
}

$db = Yii::$app->db;
$tx = $db->beginTransaction();
try {
    $element = ShopCmsContentElement::find()->innerJoinWith('shopProduct as shopProduct')
        ->andWhere(['shopProduct.product_type' => ShopProduct::TYPE_SIMPLE])->one();
    check((bool)$element, 'the stand has a simple product');
    $product = $element->shopProduct;

    //Старый заказ: суммы и налог не меняются
    $old = orderWithLine($product, 1000, 2, 0, true);
    check((float)$old->tax_amount === 0.0 && abs((float)$old->amount - 2000) < 0.001, 'old order: no tax, amount 2000');
    $new = orderWithLine($product, 1200, 3, 0, true);

    //«Канал заказа»
    check(array_keys(ShopOrder::channels()) === ['site', 'one_click', 'cashier', 'admin', 'external'], 'channels');
    $new->setChannelIfSupported(ShopOrder::CHANNEL_EXTERNAL, 'ycp');
    check($new->validate(['channel', 'external_system']), 'external channel is valid');
    $new->channel = 'nope';
    check(!$new->validate(['channel']), 'unknown channel is refused');
    $new->channel = ShopOrder::CHANNEL_CASHIER;
    check($new->channelAsText === 'Касса' && $new->getAttributeLabel('channel') === 'Канал заказа', 'channel label');
    check($old->channel === null && $old->channelAsText === '', 'old orders have no channel');

    echo "\norder-channel-stand: {$checks} checks passed\n";
} catch (\Throwable $e) {
    echo "\n".get_class($e).': '.$e->getMessage()."\n".$e->getFile().':'.$e->getLine()."\n";
    $tx->rollBack();
    exit(1);
}
$tx->rollBack();
