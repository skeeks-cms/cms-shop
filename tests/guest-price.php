<?php
/**
 * Цена гостя без сессии (GuestPriceHelper): порядок скидок как в ProductPriceHelper —
 * проценты от текущей суммы, фиксированные суммы, max_discount, остановка на is_last;
 * неподходящие скидки пропускаются; без применённых скидок — null; округление как на витрине.
 *
 * Запуск: php -d bcmath.scale=8 tests/guest-price.php /path/to/vendor/autoload.php
 */

$root = dirname(__DIR__);

if (empty($argv[1]) || !is_file($argv[1])) {
    fwrite(STDERR, "usage: php tests/guest-price.php /path/to/vendor/autoload.php\n");
    exit(2);
}
require $argv[1];
require_once dirname($argv[1]).'/yiisoft/yii2/Yii.php';
//Money читает справочник валют из компонента money
new \yii\console\Application([
    'id'         => 'guest-price-test',
    'basePath'   => sys_get_temp_dir(),
    'components' => [
        'money' => ['class' => \skeeks\cms\money\MoneyComponent::class],
        'i18n'  => ['translations' => ['*' => ['class' => \yii\i18n\PhpMessageSource::class]]],
    ],
]);
//Проверяется хелпер этой рабочей копии, а не установленный в проекте
require_once $root.'/src/helpers/GuestPriceHelper.php';

use skeeks\cms\money\Money;
use skeeks\cms\shop\helpers\GuestPriceHelper;
use skeeks\cms\shop\models\ShopDiscount;

function guestPriceExpect($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function guestPriceDiscount($type, $value, $maxDiscount = 0, $isLast = 0, $id = 0)
{
    return (object)['id' => $id, 'value_type' => $type, 'value' => $value, 'max_discount' => $maxDiscount, 'is_last' => $isLast];
}

$all = function () { return true; };
$P = ShopDiscount::VALUE_TYPE_P;
$F = ShopDiscount::VALUE_TYPE_F;

//Без скидок и без подходящих скидок — null (цена без изменений)
guestPriceExpect(GuestPriceHelper::applyDiscountList(new Money('1000', 'RUB'), [], $all) === null, 'No discounts must return null.');
guestPriceExpect(GuestPriceHelper::applyDiscountList(new Money('1000', 'RUB'), [guestPriceDiscount($P, 10)], function () { return false; }) === null,
    'A discount whose conditions do not match must not apply.');

//Процент, затем фиксированная сумма
$money = GuestPriceHelper::applyDiscountList(new Money('1000', 'RUB'), [guestPriceDiscount($P, 10), guestPriceDiscount($F, 50)], $all);
guestPriceExpect(abs($money->amount - 850) < 0.0001, 'Percent then fixed: 1000 - 10% - 50 = 850, got '.$money->amount);

//Второй процент считается от уже уменьшенной суммы
$money = GuestPriceHelper::applyDiscountList(new Money('1000', 'RUB'), [guestPriceDiscount($P, 10), guestPriceDiscount($P, 10)], $all);
guestPriceExpect(abs($money->amount - 810) < 0.0001, 'Two percents compound: 810, got '.$money->amount);

//Ограничение max_discount
$money = GuestPriceHelper::applyDiscountList(new Money('1000', 'RUB'), [guestPriceDiscount($P, 50, 100)], $all);
guestPriceExpect(abs($money->amount - 900) < 0.0001, 'max_discount must cap the discount: 900, got '.$money->amount);

//is_last останавливает следующие скидки
$money = GuestPriceHelper::applyDiscountList(new Money('1000', 'RUB'), [guestPriceDiscount($P, 10, 0, 1), guestPriceDiscount($F, 50)], $all);
guestPriceExpect(abs($money->amount - 900) < 0.0001, 'is_last must stop: 900, got '.$money->amount);

//Неподходящая скидка пропускается, следующая применяется
$money = GuestPriceHelper::applyDiscountList(new Money('1000', 'RUB'), [guestPriceDiscount($P, 10, 0, 0, 1), guestPriceDiscount($F, 50, 0, 0, 2)],
    function ($d) { return $d->id == 2; });
guestPriceExpect(abs($money->amount - 950) < 0.0001, 'Only matching discounts apply: 950, got '.$money->amount);

//Неизвестный тип не считается применённым
guestPriceExpect(GuestPriceHelper::applyDiscountList(new Money('1000', 'RUB'), [guestPriceDiscount('X', 10)], $all) === null,
    'An unknown discount type must not apply.');

//Округление как на витрине
guestPriceExpect(GuestPriceHelper::roundShown('6064.325') === 6064.32, 'Banker rounding: 6064.325 → 6064.32');
guestPriceExpect(GuestPriceHelper::roundShown(6064.335) === 6064.34, 'Banker rounding: 6064.335 → 6064.34');

//Договор: без веб-сессии (basePrice передаёт false вместо ShopUser), кеш скидок по сайту
$source = file_get_contents($root.'/src/helpers/GuestPriceHelper.php');
guestPriceExpect(strpos($source, 'getMinProductPrice(false)') !== false, 'basePrice must not open the visitor session.');
guestPriceExpect(strpos($source, 'Yii::$app->user') === false && strpos($source, 'shopUser') === false, 'The helper must not read the web user or the cart.');

echo "guest-price: ok\n";
