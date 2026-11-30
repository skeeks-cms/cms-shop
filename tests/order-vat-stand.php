<?php
/**
 * НДС позиции заказа по ставке товара и «Канал заказа» на базе стенда, в транзакции с откатом.
 *
 * - старая позиция (vat_rate пуст/0) — налог 0, суммы заказа не меняются, в том числе после
 *   повторного пересчёта оформленного заказа;
 * - позиция со ставкой 18 % — прежний расчёт (цена × 18 / 118);
 * - новая позиция товара со ставкой 20 % (НДС в цене) — vat_rate = 20, налог цена × 20 / 120;
 * - товар с НДС сверх цены — ставка не ставится (как раньше);
 * - оформленный заказ ставку позиции при пересчёте не меняет;
 * - канал заказа: значения, подпись, внешняя система.
 *
 * ORDER_VAT_TEST=local php -d bcmath.scale=8 tests/order-vat-stand.php
 */
if (getenv('ORDER_VAT_TEST') !== 'local') {
    throw new RuntimeException('Set ORDER_VAT_TEST=local.');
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
use skeeks\cms\shop\models\ShopVat;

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
    $product->updateAttributes(['vat_id' => null, 'vat_included' => 'Y']);

    //Старый заказ: ставка не задана — налог 0, суммы как были
    $old = orderWithLine($product, 1000, 2, 0, true);
    check((float)$old->tax_amount === 0.0 && abs((float)$old->amount - 2000) < 0.001, 'old order: no VAT, amount 2000');
    $old->recalculate();
    $old->save(false);
    $old = ShopOrder::findOne($old->id);
    check((float)$old->tax_amount === 0.0 && abs((float)$old->amount - 2000) < 0.001, 'old order recalculated: VAT and amount unchanged');
    $line = $old->shopOrderItems[0];
    $line->recalculate();
    check((float)$line->vat_rate === 0.0, 'recalculating a line of a placed order keeps its VAT rate');

    //Позиция со ставкой 18 % — прежняя формула
    $order18 = orderWithLine($product, 1180, 1, 18, true);
    check(abs((float)$order18->tax_amount - 180) < 0.01, '18 %: 1180 × 18 / 118 = 180, as before');

    //Новый заказ: товар со ставкой 20 % (в цене)
    $vat20 = new ShopVat(['name' => 'НДС 20% тест', 'rate' => 20]);
    $vat20->save(false);
    $product->updateAttributes(['vat_id' => $vat20->id, 'vat_included' => 'Y']);
    check(ShopOrderItem::productVatRate(ShopProduct::findOne($product->id)) === 20.0, 'product VAT rate 20 for the line');
    $cart = new ShopOrder(['is_created' => 0, 'currency_code' => 'RUB', 'status_at' => time(), 'cms_site_id' => Yii::$app->skeeks->site->id, 'code' => Yii::$app->security->generateRandomString(), 'order_type' => 'sale', 'is_order' => 1]);
    if (!$cart->save()) { throw new RuntimeException(json_encode($cart->errors, JSON_UNESCAPED_UNICODE)); }
    $item = new ShopOrderItem(['shop_order_id' => $cart->id, 'shop_product_id' => $product->id, 'quantity' => 1]);
    $item->populateRelation('shopProduct', ShopProduct::findOne($product->id));
    $item->recalculate();
    check((float)$item->vat_rate === 20.0, 'a cart line takes the product VAT rate');
    $new = orderWithLine($product, 1200, 3, 20, true);
    check(abs((float)$new->tax_amount - 600) < 0.01 && abs((float)$new->amount - 3600) < 0.001, 'new order: 3 × 1200 × 20 / 120 = 600, amount unchanged');

    $product->updateAttributes(['vat_included' => 'N']);
    check(ShopOrderItem::productVatRate(ShopProduct::findOne($product->id)) === 0.0, 'VAT on top of the price is not set (as before)');

    //«Канал заказа»
    check(array_keys(ShopOrder::channels()) === ['site', 'one_click', 'cashier', 'admin', 'external'], 'channels');
    $new->setChannelIfSupported(ShopOrder::CHANNEL_EXTERNAL, 'ycp');
    check($new->validate(['channel', 'external_system']), 'external channel is valid');
    $new->channel = 'nope';
    check(!$new->validate(['channel']), 'unknown channel is refused');
    $new->channel = ShopOrder::CHANNEL_CASHIER;
    check($new->channelAsText === 'Касса' && $new->getAttributeLabel('channel') === 'Канал заказа', 'channel label');
    check($old->channel === null && $old->channelAsText === '', 'old orders have no channel');

    echo "\norder-vat-stand: {$checks} checks passed\n";
} catch (\Throwable $e) {
    echo "\n".get_class($e).': '.$e->getMessage()."\n".$e->getFile().':'.$e->getLine()."\n";
    $tx->rollBack();
    exit(1);
}
$tx->rollBack();
