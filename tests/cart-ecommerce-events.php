<?php
/**
 * События корзины для Яндекс Метрики (add/remove): положительное количество, тип по знаку
 * фактической разницы после сохранения, без события при неизменном количестве, дробное
 * количество (м², кг) одной строкой на сумму — как в purchase.
 *
 * Запуск: php tests/cart-ecommerce-events.php /path/to/vendor/autoload.php
 */

$root = dirname(__DIR__);

if (empty($argv[1]) || !is_file($argv[1])) {
    fwrite(STDERR, "usage: php tests/cart-ecommerce-events.php /path/to/vendor/autoload.php\n");
    exit(2);
}
require $argv[1];
//Проверяется ShopComponent этой рабочей копии, а не установленный в проекте
require_once $root.'/src/components/ShopComponent.php';

use skeeks\cms\shop\components\ShopComponent;

function cartEcommerceExpect($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$base = ['id' => 7, 'name' => 'Керамогранит', 'price' => 999.0, 'category' => 'Керамогранит'];

//Целое количество — как есть, цена за единицу
$line = ShopComponent::ecommerceProductLine($base, 2, 1125);
cartEcommerceExpect($line['quantity'] === 2 && $line['price'] === 1125.0 && !isset($line['variant']),
    'An integer quantity must keep the unit price.');

$line = ShopComponent::ecommerceProductLine($base, 3.0000, 10.5, 'шт');
cartEcommerceExpect($line['quantity'] === 3 && $line['price'] === 10.5 && !isset($line['variant']),
    'A decimal value equal to an integer must be sent as an integer quantity.');

//Дробное количество — одна строка на сумму, фактическое количество в variant
$line = ShopComponent::ecommerceProductLine($base, 1.8, 1650, 'м2');
cartEcommerceExpect($line['quantity'] === 1 && abs($line['price'] - 2970.0) < 0.001 && $line['variant'] === '1,8 м2',
    'A fractional quantity must be one line with the line total and the quantity in variant.');

$line = ShopComponent::ecommerceProductLine($base, 7.184, 1000, 'м2');
cartEcommerceExpect($line['quantity'] === 1 && abs($line['price'] - 7184.0) < 0.001 && $line['variant'] === '7,184 м2',
    'Four decimal places of a quantity must be kept.');

$line = ShopComponent::ecommerceProductLine($base, 1234.5, 2, 'кг');
cartEcommerceExpect($line['variant'] === '1 234,5 кг' && abs($line['price'] - 2469.0) < 0.001,
    'Thousands in variant must be separated.');

$line = ShopComponent::ecommerceProductLine($base, 0.5, 100);
cartEcommerceExpect($line['variant'] === '0,5' && $line['quantity'] === 1,
    'Variant without a measure must have no trailing space.');

cartEcommerceExpect($line['id'] === 7 && $line['name'] === 'Керамогранит' && $line['category'] === 'Керамогранит',
    'Product fields must be kept.');

//Договор контроллера и JS — по исходникам
$controller = file_get_contents($root.'/src/controllers/CartController.php');
$shopJs = file_get_contents($root.'/src/assets/classes/Shop.js');

//Запрошенное количество остаётся только в «Купить в 1 клик» (событие buyOneClick, не add)
cartEcommerceExpect(substr_count($controller, "\$productData['quantity'] = (float)\$quantity;") === 1,
    'add-product and add-products must not send the requested quantity instead of the saved difference.');
cartEcommerceExpect(substr_count($controller, 'ShopComponent::cartEventProductData(') === 5,
    'add-product, add-products, remove-basket and both update-basket branches must build events through cartEventProductData.');
cartEcommerceExpect(substr_count($controller, '$oldQuantity = (float)$shopBasket->quantity;') === 3,
    'add-product, add-products and update-basket must remember the quantity before the change.');
cartEcommerceExpect(strpos($controller, "\$eventData['event'] = \$delta > 0 ? 'add' : 'remove';") !== false,
    'update-basket must choose add/remove by the sign of the saved difference.');
cartEcommerceExpect(strpos($controller, "\$shopBasket->quantity < \$quantity") === false,
    'update-basket must not compare with the requested quantity before saving.');
cartEcommerceExpect(strpos($shopJs, 'if (data.response.data.eventData && data.response.data.eventData.product) {') !== false,
    'update-basket JS must not trigger add/remove without a product.');
cartEcommerceExpect(strpos($shopJs, 'if (eventData && eventData.product)') !== false,
    'remove-basket JS must trigger remove only with a product.');

echo "Shop cart ecommerce events: OK\n";
