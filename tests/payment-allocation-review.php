<?php
/**
 * Регрессия по независимому ревью П4б (01.12.2026): сценарии, где один платёж
 * закрывал два счёта, списание закрывало счёт клиента, событие уходило после
 * отката и т.п. Всё в транзакции с откатом: данные стенда не меняются.
 *
 * PAYMENT_ALLOCATION_TEST=local php tests/payment-allocation-review.php
 * (TEST_APP_ROOT, TEST_COMPANY_ID — как в payment-allocation.php)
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
use skeeks\cms\models\CmsUser;
use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\shop\models\ShopBill2payment;
use skeeks\cms\shop\models\ShopPayment;
use skeeks\cms\shop\payment\AllocationEvent;
use skeeks\cms\shop\payment\PayerCheck;
use skeeks\cms\shop\payment\PaymentAllocator;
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
function la($billId, $paymentId)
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
    Yii::$app->user->setIdentity(CmsUser::findOne((int)(getenv('TEST_ADMIN_ID') ?: 1)));
    $company = CmsCompany::findOne((int)(getenv('TEST_COMPANY_ID') ?: 0)) ?: CmsCompany::find()->orderBy(['id' => SORT_DESC])->one();
    $paySystemId = (int)$db->createCommand('SELECT shop_pay_system_id FROM shop_bill ORDER BY id DESC LIMIT 1')->queryScalar();
    $now = time();
    $seq = 0;
    $db->createCommand()->update('shop_bill', ['closed_at' => $now], ['cms_company_id' => $company->id, 'paid_at' => null, 'closed_at' => null])->execute();
    $db->createCommand('UPDATE shop_payment SET allocated_amount = amount WHERE cms_company_id = :c AND allocated_amount IS NOT NULL', [':c' => $company->id])->execute();

    $bill = function ($amount, array $attrs = []) use ($db, $paySystemId, $company, $now, &$seq) {
        ++$seq;
        $db->createCommand()->insert('shop_bill', array_merge(['created_at' => $now - 86400 * 30 + $seq, 'shop_pay_system_id' => $paySystemId, 'cms_company_id' => $company->id,
            'amount' => $amount, 'currency_code' => 'RUB', 'code' => 'p4b-r-'.uniqid('', true), 'description' => 'p4b review'], $attrs))->execute();
        return ShopBill::findOne((int)$db->getLastInsertID());
    };
    $payment = function ($amount, array $billIds = [], array $attrs = []) use ($company) {
        $p = new ShopPayment();
        $p->setAttributes(array_merge(['is_debit' => 1, 'amount' => $amount, 'currency_code' => 'RUB', 'comment' => 'p4b review', 'cms_company_id' => $company->id], $attrs), false);
        $p->cms_site_id = Yii::$app->skeeks->site->id;
        if ($billIds) {
            $p->bills = $billIds;
        }
        $p->save(false);
        return ShopPayment::findOne($p->id);
    };
    $alloc = new PaymentAllocator();

    echo "--- 1. перенос суммы шлюзового платежа на другой счёт\n";
    $a = $bill(100);
    $b = $bill(100);
    $p = $payment(100);
    $a->paid_at = time();
    $a->shop_payment_id = $p->id;
    $a->update(false, ['paid_at', 'shop_payment_id']);
    $alloc->manual(ShopPayment::findOne($p->id), [$b->id => 100], 'r1-'.$p->id);
    $a->refresh(); $b->refresh();
    check(!$a->paid_at && !$a->shop_payment_id && $b->paid_at, 'А снят с оплаты и без ссылки шлюза, Б оплачен — один платёж закрывает один счёт');

    echo "--- 2. авторазноска по выбранным счетам не тратит уже разнесённое\n";
    $a = $bill(100);
    $b = $bill(100);
    $p = $payment(100, [$a->id]);
    $alloc->auto(ShopPayment::findOne($p->id), 'r2-'.$p->id, [$b->id]);
    $a->refresh(); $b->refresh(); $p->refresh();
    check($a->paid_at && !$b->paid_at && round((float)$p->allocated_amount, 2) === 100.0, 'А оплачен, Б нет, разнесено ровно 100');
    $refused = false;
    try {
        $alloc->manual(ShopPayment::findOne($p->id), [$a->id => 100, $b->id => 100], 'r2b-'.$p->id);
    } catch (\yii\base\Exception $e) {
        $refused = true;
    }
    check($refused, 'ручная разноска больше суммы платежа — отказ');

    echo "--- 5. списание не оплачивает счёт клиента\n";
    $a = $bill(100);
    $out = $payment(100, [], ['is_debit' => 0]);
    $refused = false;
    try {
        $alloc->manual($out, [$a->id => 100], 'r5-'.$out->id);
    } catch (\yii\base\Exception $e) {
        $refused = strpos($e->getMessage(), 'списание') !== false;
    }
    $a->refresh();
    check($refused && !$a->paid_at, 'ручная разноска списания на счёт клиента — отказ');
    $out2 = $payment(100, [$a->id], ['is_debit' => 0]);
    $a->refresh();
    check(!$a->paid_at && la($a->id, $out2->id) === 0.0, 'через форму списание привязывается с суммой 0, счёт не оплачен');

    echo "--- 6. изменение суммы счёта и валюты платежа\n";
    $a = $bill(100);
    $p = $payment(100, [$a->id]);
    $a->refresh();
    check((bool)$a->paid_at, 'счёт 100 оплачен');
    $a->amount = 200;
    $a->save(false);
    $a->refresh();
    check(!$a->paid_at && round((float)$a->paid_amount, 2) === 100.0 && $a->remainingAmount === 100.0, 'счёт увеличен до 200 — «оплачен» снят, остаток 100');
    $p = ShopPayment::findOne($p->id);
    $p->currency_code = 'USD';
    check(!$p->validate(['currency_code']) && $p->hasErrors('currency_code'), 'валюту разнесённого платежа менять нельзя');
    $p2 = ShopPayment::findOne($p->id);
    $p2->is_debit = 0;
    check(!$p2->validate(['is_debit']), 'направление разнесённого платежа менять нельзя');

    echo "--- 7. событие после отката точки сохранения не уходит\n";
    PaymentAllocator::flushPending();
    $events = [];
    $inner = $db->beginTransaction();
    $x = $bill(100);
    $payment(100, [$x->id]);
    $inner->rollBack();
    PaymentAllocator::flushPending();
    check($events === [], 'счёт и оплата откатились — billPaid не доставлен');
    $y = $bill(100);
    $payment(100, [$y->id]);
    PaymentAllocator::flushPending();
    check($events === ['billPaid:'.$y->id], 'без отката — billPaid доставлен один раз');

    echo "--- 12. доли услуг целыми копейками\n";
    $parts = PaymentAllocator::splitKopecks(0.01, [1 => 1, 2 => 1]);
    check(round(array_sum($parts), 2) === 0.01, '1 копейка на две равные услуги — в сумме 1 копейка');
    $parts = PaymentAllocator::splitKopecks(100, [1 => 1, 2 => 1, 3 => 1]);
    check(round(array_sum($parts), 2) === 100.0, '100 на три услуги — в сумме ровно 100');

    echo "--- 11. форма счёта не теряет услугу строки\n";
    $deals = $db->createCommand('SELECT id FROM cms_deal WHERE cms_company_id = :c LIMIT 1', [':c' => $company->id])->queryColumn();
    if ($deals) {
        $s = $bill(500);
        $s->billItemsData = [['name' => 'Хостинг', 'quantity' => 1, 'price' => 500, 'amount' => 500, 'cms_deal_id' => (int)$deals[0]]];
        $s->saveBillItems();
        $s = ShopBill::findOne($s->id);
        $s->billItemsData = $s->normalizeBillItemsData([['name' => 'Хостинг', 'quantity' => 1, 'price' => 500]]);
        $s->saveBillItems();
        $item = ShopBill::findOne($s->id)->billItems[0];
        check((int)$item->cms_deal_id === (int)$deals[0], 'пересохранение строк без id сохранило услугу строки');
    } else {
        echo "skip нет услуги у компании\n";
    }

    echo "--- 10. плательщик: шлюз без строки связи и наше юрлицо\n";
    $siteId = (int)Yii::$app->skeeks->site->id;
    $db->createCommand()->insert('cms_contractor', ['cms_site_id' => $siteId, 'contractor_type' => 'legal', 'name' => 'ООО «Ревью-А»', 'inn' => '7700000201', 'created_at' => time()])->execute();
    $ca = (int)$db->getLastInsertID();
    $db->createCommand()->insert('cms_contractor', ['cms_site_id' => $siteId, 'contractor_type' => 'legal', 'name' => 'ООО «Ревью-Б»', 'inn' => '7700000202', 'created_at' => time()])->execute();
    $cb = (int)$db->getLastInsertID();
    $db->createCommand()->insert('cms_contractor', ['cms_site_id' => $siteId, 'contractor_type' => 'legal', 'name' => 'Наше ООО', 'inn' => '7700000203', 'is_our' => 1, 'created_at' => time()])->execute();
    $co = (int)$db->getLastInsertID();
    $g = $bill(100, ['sender_contractor_id' => $ca]);
    $gp = $payment(100, [], ['sender_contractor_id' => $cb]);
    $db->createCommand()->update('shop_bill', ['paid_at' => time(), 'shop_payment_id' => $gp->id], ['id' => $g->id])->execute();
    $g = ShopBill::findOne($g->id);
    check(count(PayerCheck::billMismatches($g)) === 1 && ShopBill::find()->andWhere(['id' => $g->id])->andWhere(PayerCheck::mismatchCondition(ShopBill::tableName()))->exists(), 'старая онлайн-оплата без строки связи — расхождение видно в карточке и фильтре');
    $o = $bill(100, ['sender_contractor_id' => $ca]);
    $op = $payment(100, [$o->id], ['sender_contractor_id' => $co]);
    check(PayerCheck::paymentPayer($op) === null && !ShopBill::find()->andWhere(['id' => $o->id])->andWhere(PayerCheck::mismatchCondition(ShopBill::tableName()))->exists(), 'наше юрлицо в платеже — не плательщик клиента, правило молчит');
} catch (Throwable $e) {
    $tx->rollBack();
    echo "\n".$e->getMessage()."\n".$e->getFile().':'.$e->getLine()."\n";
    exit(1);
}
$tx->rollBack();
PaymentAllocator::dropPending();

echo "\nall {$checks} checks passed\n";
