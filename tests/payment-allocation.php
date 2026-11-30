<?php
/**
 * Разноска платежей по счетам и услугам (П4б) на локальной базе.
 * Всё выполняется в транзакции и откатывается: данные стенда не меняются.
 *
 * PAYMENT_ALLOCATION_TEST=local php tests/payment-allocation.php
 * (TEST_APP_ROOT — корень приложения, по умолчанию /app; TEST_COMPANY_ID — компания
 * для тестовых счетов, по умолчанию последняя)
 */
if (getenv('PAYMENT_ALLOCATION_TEST') !== 'local') {
    throw new RuntimeException('Set PAYMENT_ALLOCATION_TEST=local.');
}
define('ROOT_DIR', getenv('TEST_APP_ROOT') ?: '/app');
define('YII_ENV', 'dev');
define('YII_DEBUG', true);
require ROOT_DIR.'/vendor/skeeks/cms/bootstrap.php';
$config = new Yiisoft\Config\Config(new Yiisoft\Config\ConfigPaths(ROOT_DIR, 'config'), null, [Yiisoft\Config\Modifier\RecursiveMerge::groups('web', 'web-'.ENV, 'params', 'params-web-'.ENV)], 'params-web-'.ENV);
$c = $config->get($config->has('web-'.ENV) ? 'web-'.ENV : 'web');
$c['components']['request']['scriptFile'] = ROOT_DIR.'/frontend/web/index.php';
$c['components']['request']['scriptUrl'] = '/index.php';
$c['components']['user']['enableSession'] = false;
new yii\web\Application($c);
Yii::$app->errorHandler->unregister();

use skeeks\cms\models\CmsCompany;
use skeeks\cms\models\CmsDeal;
use skeeks\cms\models\CmsDeal2payment;
use skeeks\cms\models\CmsUser;
use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\shop\models\ShopBill2payment;
use skeeks\cms\shop\models\ShopPayment;
use skeeks\cms\shop\payment\AllocationEvent;
use skeeks\cms\shop\payment\PaymentAllocator;
use skeeks\cms\shop\payment\PaymentBillSuggestion;
use yii\base\Event;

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

function link_amount($billId, $paymentId)
{
    $v = ShopBill2payment::find()->select('amount')->andWhere(['shop_bill_id' => $billId, 'shop_payment_id' => $paymentId])->scalar();
    return $v === null || $v === false ? $v : round((float)$v, 2);
}

$events = [];
foreach ([PaymentAllocator::EVENT_BILL_PAID, PaymentAllocator::EVENT_BILL_UNPAID] as $name) {
    Event::on(PaymentAllocator::class, $name, function (AllocationEvent $e) use (&$events) {
        $events[] = $e->name.':'.$e->bill->id;
    });
}

$db = Yii::$app->db;
$tx = $db->beginTransaction();
try {
    $admin = CmsUser::findOne((int)(getenv('TEST_ADMIN_ID') ?: 1));
    Yii::$app->user->setIdentity($admin);

    $company = CmsCompany::findOne((int)(getenv('TEST_COMPANY_ID') ?: 0)) ?: CmsCompany::find()->orderBy(['id' => SORT_DESC])->one();
    $paySystemId = (int)$db->createCommand('SELECT shop_pay_system_id FROM shop_bill ORDER BY id DESC LIMIT 1')->queryScalar();
    $dealTypeId = (int)$db->createCommand('SELECT id FROM cms_deal_type ORDER BY id LIMIT 1')->queryScalar();
    $now = time();
    $seq = 0;

    $bill = function ($amount, array $attrs = []) use ($db, $paySystemId, $company, $now, &$seq) {
        ++$seq;
        $db->createCommand()->insert('shop_bill', array_merge([
            'created_at'         => $now - 86400 * 30 + $seq,
            'shop_pay_system_id' => $paySystemId,
            'cms_company_id'     => $company->id,
            'amount'             => $amount,
            'currency_code'      => 'RUB',
            'code'               => 'p4b-'.uniqid('', true),
            'description'        => 'p4b test',
        ], $attrs))->execute();
        return ShopBill::findOne((int)$db->getLastInsertID());
    };
    $payment = function ($amount, array $billIds = [], array $attrs = []) use ($company) {
        $p = new ShopPayment();
        $p->setAttributes(array_merge([
            'is_debit'       => 1,
            'amount'         => $amount,
            'currency_code'  => 'RUB',
            'comment'        => 'p4b test',
            'cms_company_id' => $company->id,
        ], $attrs), false);
        if ($billIds) {
            $p->bills = $billIds;
        }
        if (!$p->save()) {
            throw new RuntimeException('payment: '.print_r($p->errors, true));
        }
        return ShopPayment::findOne($p->id);
    };
    $deal = function ($name, $amount) use ($db, $company, $dealTypeId, $now) {
        $db->createCommand()->insert('cms_deal', [
            'created_at' => $now, 'start_at' => $now, 'cms_deal_type_id' => $dealTypeId, 'cms_company_id' => $company->id,
            'name' => $name, 'description' => '', 'amount' => $amount, 'currency_code' => 'RUB', 'is_periodic' => 0,
            'is_active' => 1, 'is_auto' => 0,
        ])->execute();
        return CmsDeal::findOne((int)$db->getLastInsertID());
    };
    $alloc = new PaymentAllocator();

    // Открытые счета компании мешали бы автоматической разноске — закрываем их в этой транзакции.
    $db->createCommand()->update('shop_bill', ['closed_at' => $now], ['cms_company_id' => $company->id, 'paid_at' => null, 'closed_at' => null])->execute();
    // И чужие авансы компании: зачёт брал бы их первыми.
    $db->createCommand('UPDATE shop_payment SET allocated_amount = amount WHERE cms_company_id = :c AND allocated_amount IS NOT NULL', [':c' => $company->id])->execute();

    echo "--- два счёта, один платёж\n";
    $b1 = $bill(1000);
    $b2 = $bill(500);
    $p = $payment(1500, [$b1->id, $b2->id]);
    check(link_amount($b1->id, $p->id) === 1000.0 && link_amount($b2->id, $p->id) === 500.0, 'каждый счёт получил свою сумму');
    $b1->refresh(); $b2->refresh();
    check($b1->paid_at && $b2->paid_at, 'оба счёта оплачены');
    check(round((float)$p->allocated_amount, 2) === 1500.0 && $p->freeAmount === 0.0, 'платёж разнесён целиком, аванса нет');
    check(round((float)$b1->paid_amount, 2) === 1000.0, 'оплачено по счёту = сумма счёта');

    echo "--- частичная оплата\n";
    $b3 = $bill(1000);
    $b4 = $bill(800);
    $p2 = $payment(1200, [$b4->id, $b3->id]);
    $b3->refresh(); $b4->refresh();
    check(link_amount($b3->id, $p2->id) === 1000.0 && link_amount($b4->id, $p2->id) === 200.0, 'сначала старый счёт, остаток — частично в следующий');
    check($b3->paid_at && !$b4->paid_at, 'старый оплачен, новый нет');
    check($b4->isPartiallyPaid && $b4->remainingAmount === 600.0, 'новый оплачен частично, остаток 600');
    PaymentAllocator::flushPending();
    $events = [];
    $p3 = $payment(600, [$b4->id]);
    $b4->refresh();
    check($b4->paid_at && round((float)$b4->paid_amount, 2) === 800.0, 'второй платёж закрыл остаток');
    check($events === [], 'событие ждёт фиксации внешней транзакции');
    PaymentAllocator::flushPending();
    check($events === ['billPaid:'.$b4->id], 'событие «счёт оплачен» — один раз после фиксации');

    echo "--- переплата → аванс → зачёт\n";
    $advanceBefore = $alloc->balance($company->id)['RUB']['advance'] ?? 0;
    $b5 = $bill(1000);
    $p4 = $payment(1500, [$b5->id]);
    check(link_amount($b5->id, $p4->id) === 1000.0 && $p4->freeAmount === 500.0, 'остаток 500 — аванс');
    $balance = $alloc->balance($company->id);
    check(round(($balance['RUB']['advance'] ?? 0) - $advanceBefore, 2) === 500.0, 'аванс виден в балансе компании');
    $b6 = $bill(300, ['created_at' => $now]);
    $r = $alloc->applyAdvance($b6, 'test-advance-'.$b6->id);
    $b6->refresh(); $p4->refresh();
    check($b6->paid_at && link_amount($b6->id, $p4->id) === 300.0, 'аванс зачтён в новый счёт');
    check($p4->freeAmount === 200.0, 'аванс уменьшился до 200');
    check(ShopBill2payment::find()->select('source')->andWhere(['shop_bill_id' => $b6->id])->scalar() === PaymentAllocator::SOURCE_ADVANCE, 'источник связи — аванс');
    $again = $alloc->applyAdvance($b6, 'test-advance-'.$b6->id);
    $p4->refresh();
    check(!empty($again['repeated']) && $p4->freeAmount === 200.0, 'повтор с тем же ключом ничего не меняет');

    echo "--- счёт на две услуги\n";
    $dA = $deal('p4b Сайт в облаке', 14990);
    $dB = $deal('p4b SSL', 1290);
    $b7 = $bill(16280);
    $b7->deals = [$dA->id, $dB->id];
    $b7->save(false);
    $b7 = ShopBill::findOne($b7->id);
    $shares = PaymentAllocator::dealShares($b7);
    check($shares[$dA->id] === 14990.0 && $shares[$dB->id] === 1290.0, 'без строк — пропорционально тарифу услуг');
    $p5 = $payment(16280, [$b7->id]);
    $dp = CmsDeal2payment::find()->andWhere(['shop_payment_id' => $p5->id])->indexBy('cms_deal_id')->all();
    check(isset($dp[$dA->id], $dp[$dB->id]) && round((float)$dp[$dA->id]->amount, 2) === 14990.0 && round((float)$dp[$dB->id]->amount, 2) === 1290.0, 'платёж записан в услуги с суммами');
    $paidA = $alloc->dealPaid($dA);
    check(($paidA['RUB']['paid'] ?? 0) === 14990.0 && $paidA['RUB']['remaining'] === 0.0, 'в услуге видно «оплачено за услугу»');
    $db->createCommand()->insert('shop_bill_item', ['shop_bill_id' => $b7->id, 'name' => 'Облако', 'quantity' => 1, 'price' => 15000, 'amount' => 15000, 'discount_amount' => 0, 'currency_code' => 'RUB', 'cms_deal_id' => $dA->id])->execute();
    $b7 = ShopBill::findOne($b7->id);
    $shares = PaymentAllocator::dealShares($b7);
    check($shares[$dA->id] === 15000.0 && $shares[$dB->id] === 1280.0, 'строка со ссылкой на услугу — своей суммой, остаток — другой услуге');

    echo "--- ручная правка, валюта, отвязка\n";
    check(PaymentAllocator::parseAmount("5\u{00A0}000,50") === 5000.5 && PaymentAllocator::parseAmount("5\u{202F}000,00") === 5000.0 && PaymentAllocator::parseAmount('1200.4') === 1200.4, 'сумма из формы с неразрывными пробелами и запятой');
    $b8 = $bill(1000);
    $b9 = $bill(1000);
    $p6 = $payment(1000);
    check($p6->allocated_amount === null, 'платёж без счетов не разнесён и не аванс');
    $alloc->manual($p6, [$b8->id => '400', $b9->id => 600], 'test-manual-'.$p6->id);
    $b8->refresh(); $b9->refresh(); $p6->refresh();
    check(link_amount($b8->id, $p6->id) === 400.0 && link_amount($b9->id, $p6->id) === 600.0 && !$b8->paid_at && !$b9->paid_at, 'бухгалтер указал суммы: оба счёта частично');
    $failed = false;
    try {
        $alloc->manual($p6, [$b8->id => 700, $b9->id => 600], 'test-manual-over-'.$p6->id);
    } catch (\yii\base\Exception $e) {
        $failed = true;
    }
    check($failed && link_amount($b8->id, $p6->id) === 400.0, 'сумма больше платежа — отказ, разноска не изменилась');
    $bUsd = $bill(100, ['currency_code' => 'USD']);
    $failed = false;
    try {
        $alloc->manual($p6, [$bUsd->id => 100], 'test-manual-usd-'.$p6->id);
    } catch (\yii\base\Exception $e) {
        $failed = strpos($e->getMessage(), 'валют') !== false;
    }
    check($failed, 'счёт в другой валюте — отказ');
    $alloc->manual($p6, [$b8->id => 1000], 'test-manual-full-'.$p6->id);
    $b8->refresh(); $b9->refresh();
    check($b8->paid_at && !ShopBill2payment::find()->andWhere(['shop_bill_id' => $b9->id, 'shop_payment_id' => $p6->id])->exists(), 'перенос суммы: счёт закрыт, второй отвязан');
    PaymentAllocator::flushPending();
    $events = [];
    $alloc->manual($p6, [$b8->id => 900], 'test-manual-less-'.$p6->id);
    PaymentAllocator::flushPending();
    $b8->refresh();
    check(!$b8->paid_at && $events === ['billUnpaid:'.$b8->id], 'уменьшили сумму оплаченного счёта — «оплачен» снят, событие billUnpaid');
    $p6 = ShopPayment::findOne($p6->id);
    $p6->bills = [];
    $p6->save(false);
    $b8->refresh();
    check(round((float)$b8->paid_amount, 2) === 0.0 && !$b8->paid_at, 'отвязка в форме — счёт без оплаты');

    echo "--- форма сохраняет суммы\n";
    $p7 = ShopPayment::findOne($p2->id);
    $p7->bills = [$b3->id, $b4->id, $b9->id];
    $p7->save(false);
    check(link_amount($b3->id, $p7->id) === 1000.0 && link_amount($b4->id, $p7->id) === 200.0 && link_amount($b9->id, $p7->id) === 0.0, 'добавление счёта в форме не сбрасывает суммы прежних связей');

    echo "--- онлайн-оплата\n";
    $b10 = $bill(700);
    $p8 = $payment(700);
    $b10->paid_at = time();
    $b10->shop_payment_id = $p8->id;
    $b10->update(false, ['paid_at', 'shop_payment_id']);
    $p8->refresh();
    check(link_amount($b10->id, $p8->id) === 700.0 && round((float)$p8->allocated_amount, 2) === 700.0, 'шлюз: связь с суммой записана службой');
    // Повторные сохранения счёта шлюзом (тот же shop_payment_id, заново присвоенный) и прямой повтор.
    $again = ShopBill::findOne($b10->id);
    $again->shop_payment_id = $p8->id;
    $again->description = 'p4b test resave';
    $again->save(false);
    $again = ShopBill::findOne($b10->id);
    $again->paid_at = time();
    $again->update(false, ['paid_at', 'shop_payment_id']);
    $alloc->gateway(ShopBill::findOne($b10->id), ShopPayment::findOne($p8->id));
    $p8->refresh();
    check((int)ShopBill2payment::find()->andWhere(['shop_bill_id' => $b10->id, 'shop_payment_id' => $p8->id])->count() === 1
        && round((float)$p8->allocated_amount, 2) === 700.0, 'повторные сохранения счёта шлюзом — ровно одна связь, сумма не удвоилась');

    echo "--- подсказка привязывает несколько счетов при нехватке денег\n";
    $b11 = $bill(1000, ['created_at' => $now - 86400 * 2]);
    $b12 = $bill(1000, ['created_at' => $now - 86400]);
    $p9 = $payment(1500, [], ['comment' => 'Оплата по счетам №'.$b11->id.', '.$b12->id]);
    $s = new PaymentBillSuggestion(['payment' => $p9]);
    check($s->getCanLinkAll(), 'подсказка разрешает привязать оба счёта');
    $s->apply([$b11->id, $b12->id]);
    check(link_amount($b11->id, $p9->id) === 1000.0 && link_amount($b12->id, $p9->id) === 500.0, 'старый счёт закрыт, второй оплачен на 500');

    echo "--- старые платежи без сумм\n";
    $legacyId = (int)$db->createCommand('SELECT bp.shop_payment_id FROM shop_bill2payment bp JOIN shop_payment p ON p.id = bp.shop_payment_id WHERE bp.amount IS NULL AND p.allocated_amount IS NULL GROUP BY bp.shop_payment_id HAVING COUNT(*) > 1 ORDER BY bp.shop_payment_id DESC LIMIT 1')->queryScalar();
    if ($legacyId) {
        $legacy = ShopPayment::findOne($legacyId);
        $billIds = array_map('intval', array_column($legacy->bills, 'id'));
        $paidBefore = ShopBill::find()->select(['paid_at', 'id'])->andWhere(['id' => $billIds])->indexBy('id')->column();
        check(PaymentAllocator::isLegacyPayment($legacy), 'платёж №'.$legacyId.' — по старым правилам');
        $legacy->comment = $legacy->comment;
        $legacy->bills = $billIds;
        $legacy->save(false);
        $legacy->refresh();
        check($legacy->allocated_amount === null && !ShopBill2payment::find()->andWhere(['shop_payment_id' => $legacyId])->andWhere(['not', ['amount' => null]])->exists(), 'пересохранение не меняет старые связи');
        $paidAfter = ShopBill::find()->select(['paid_at', 'id'])->andWhere(['id' => $billIds])->indexBy('id')->column();
        check($paidBefore == $paidAfter, 'отметки «оплачен» старых счетов не изменились');
        $old = ShopBill::findOne($billIds[0]);
        check($old->paid_amount === null && $old->paidTotal >= 0, 'старый счёт без paid_amount, оплата считается как раньше');
    } else {
        echo "skip нет старого платежа на нескольких счетах\n";
    }
} catch (Throwable $e) {
    $tx->rollBack();
    echo "\n".$e->getMessage()."\n".$e->getFile().':'.$e->getLine()."\n";
    exit(1);
}
$tx->rollBack();

echo "\nall {$checks} checks passed\n";
