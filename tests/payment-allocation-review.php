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

    echo "=== второе ревью\n";
    echo "--- R2. старая онлайн-оплата (только shop_payment_id) не тратится второй раз\n";
    $a = $bill(100);
    $b = $bill(100);
    $p = $payment(100);
    $db->createCommand()->update('shop_bill', ['paid_at' => time(), 'shop_payment_id' => $p->id], ['id' => $a->id])->execute();
    $p = ShopPayment::findOne($p->id);
    $plan = $alloc->plan($p, [$b->id]);
    check(($plan['bills'][$b->id] ?? 0) === 0.0, 'предложение не отдаёт деньги старой онлайн-оплаты другому счёту');
    $alloc->auto($p, 'r2-auto-'.$p->id, [$b->id]);
    $a->refresh(); $b->refresh(); $p->refresh();
    check($a->paid_at && !$b->paid_at && round((float)$p->allocated_amount, 2) === 100.0 && la($a->id, $p->id) === 100.0, 'авторазноска: А остаётся оплаченным связью 100, Б — нет');
    $alloc->manual(ShopPayment::findOne($p->id), [$b->id => 100], 'r2-move-'.$p->id);
    $a->refresh(); $b->refresh();
    check(!($a->paid_at && $b->paid_at) && $b->paid_at && !$a->shop_payment_id, 'ручной перенос: оплачен только Б, ссылка А снята');
    $a2 = $bill(100);
    $b2 = $bill(100);
    $p2 = $payment(100);
    $db->createCommand()->update('shop_bill', ['paid_at' => time(), 'shop_payment_id' => $p2->id], ['id' => $a2->id])->execute();
    $f2 = ShopPayment::findOne($p2->id);
    $f2->bills = [$b2->id];
    $f2->save();
    $a2->refresh(); $b2->refresh();
    check($a2->paid_at && !$b2->paid_at && la($b2->id, $p2->id) === 0.0, 'форма: новый счёт к старой онлайн-оплате получает 0');

    echo "--- R3. старый платёж без сумм: добавить счёт формой нельзя\n";
    $a = $bill(100);
    $b = $bill(100);
    $p = $payment(100);
    $db->createCommand()->insert('shop_bill2payment', ['shop_bill_id' => $a->id, 'shop_payment_id' => $p->id, 'created_at' => time()])->execute();
    $db->createCommand()->update('shop_bill', ['paid_at' => time()], ['id' => $a->id])->execute();
    $old = ShopPayment::findOne($p->id);
    $old->bills = [$a->id, $b->id];
    $saved = $old->save();
    $b->refresh();
    check(!$saved && $old->hasErrors('bills') && !$b->paid_at && !ShopBill2payment::find()->andWhere(['shop_bill_id' => $b->id])->exists(), 'добавление отклонено, Б не оплачен и не привязан');
    $same = ShopPayment::findOne($p->id);
    $same->bills = [$a->id];
    check($same->save(), 'пересохранение прежнего списка проходит');

    echo "--- R5. переход «оплачен», поставленный не службой, записан\n";
    $g = $bill(100);
    $gp = $payment(100);
    $g->isNotifyUpdate = false;
    $g->paid_at = time();
    $g->shop_payment_id = $gp->id;
    $g->save(false);
    $cnt = (int)\skeeks\cms\shop\models\ShopPaymentAllocationOp::find()->andWhere(['action' => 'bill-paid', 'shop_bill_id' => $g->id])->count();
    check($cnt === 1, 'шлюз ставит paid_at сам — переход bill-paid записан один раз');
    $g = ShopBill::findOne($g->id);
    $g->description = 'resave';
    $g->save(false);
    check((int)\skeeks\cms\shop\models\ShopPaymentAllocationOp::find()->andWhere(['action' => 'bill-paid', 'shop_bill_id' => $g->id])->count() === 1, 'пересохранение счёта второго перехода не даёт');

    echo "--- R6. откат предпросмотра не отправляет «платёж разнесён»\n";
    $allocated = [];
    $handler = function ($e) use (&$allocated) { $allocated[] = $e->payment->id; };
    Event::on(PaymentAllocator::class, PaymentAllocator::EVENT_ALLOCATED, $handler);
    PaymentAllocator::flushPending();
    $allocated = [];
    $x = $bill(100);
    $xp = $payment(100);
    $inner = $db->beginTransaction();
    $alloc->manual(ShopPayment::findOne($xp->id), [$x->id => 100], 'r6-'.$xp->id);
    $inner->rollBack();
    PaymentAllocator::flushPending();
    check($allocated === [], 'операция откатилась — allocated не доставлен');
    $alloc->manual(ShopPayment::findOne($xp->id), [$x->id => 100], 'r6b-'.$xp->id);
    PaymentAllocator::flushPending();
    check($allocated === [(int)$xp->id], 'без отката — allocated доставлен');
    Event::off(PaymentAllocator::class, PaymentAllocator::EVENT_ALLOCATED, $handler);

    echo "--- R7. уменьшение счёта освобождает излишек в аванс\n";
    $a = $bill(100);
    $p = $payment(100, [$a->id]);
    $a = ShopBill::findOne($a->id);
    $a->amount = 60;
    $a->save(false);
    $a->refresh(); $p->refresh();
    check($a->paid_at && round((float)$a->paid_amount, 2) === 60.0 && la($a->id, $p->id) === 60.0 && $p->freeAmount === 40.0, 'счёт 60 оплачен, у платежа 40 свободны (аванс)');

    echo "--- R8. оплачено за услугу совпадает с записанным в платежах\n";
    $dealIds = [];
    foreach (['R8-A', 'R8-B'] as $dn) {
        $db->createCommand()->insert('cms_deal', ['created_at' => $now, 'start_at' => $now, 'cms_deal_type_id' => (int)$db->createCommand('SELECT id FROM cms_deal_type LIMIT 1')->queryScalar(),
            'cms_company_id' => $company->id, 'name' => $dn, 'description' => '', 'amount' => 1, 'currency_code' => 'RUB', 'is_periodic' => 0, 'is_active' => 1, 'is_auto' => 0])->execute();
        $dealIds[] = (int)$db->getLastInsertID();
    }
    $s = $bill(2);
    foreach ($dealIds as $d) {
        $db->createCommand()->insert('cms_deal2bill', ['cms_deal_id' => $d, 'shop_bill_id' => $s->id, 'created_at' => time()])->execute();
    }
    $payment(0.01, [$s->id]);
    $payment(0.01, [$s->id]);
    $ok = true;
    foreach ($dealIds as $d) {
        $recorded = round((float)$db->createCommand('SELECT SUM(dp.amount) FROM cms_deal2payment dp JOIN shop_bill2payment bp ON bp.shop_payment_id = dp.shop_payment_id WHERE dp.cms_deal_id = :d AND bp.shop_bill_id = :b', [':d' => $d, ':b' => $s->id])->queryScalar(), 2);
        $card = $alloc->dealPaid(\skeeks\cms\models\CmsDeal::findOne($d))['RUB']['paid'] ?? 0;
        $ok = $ok && $recorded === round((float)$card, 2);
    }
    check($ok, 'карточка услуги показывает ровно записанные доли');

    echo "--- R9. услуга строки — по номеру строки\n";
    if ($deals) {
        $s = $bill(500);
        $s->billItemsData = [['name' => 'Хостинг', 'quantity' => 1, 'price' => 500, 'cms_deal_id' => (int)$deals[0]]];
        $s->saveBillItems();
        $item = ShopBill::findOne($s->id)->billItems[0];
        $s = ShopBill::findOne($s->id);
        $s->billItemsData = $s->normalizeBillItemsData([['id' => $item->id, 'name' => 'Хостинг (переименовано)', 'quantity' => 1, 'price' => 500]]);
        $s->saveBillItems();
        check((int)ShopBill::findOne($s->id)->billItems[0]->cms_deal_id === (int)$deals[0], 'переименованная строка сохранила услугу по номеру');
        $s = ShopBill::findOne($s->id);
        $s->billItemsData = $s->normalizeBillItemsData([['id' => 999999999, 'name' => 'Хостинг (переименовано)', 'quantity' => 1, 'price' => 500]]);
        $s->saveBillItems();
        check(ShopBill::findOne($s->id)->billItems[0]->cms_deal_id === null, 'чужой номер строки — без услуги, по названию не угадываем');
    }

    echo "=== третье ревью\n";
    echo "--- T1. «Разнести автоматически» (без списка) не снимает старую онлайн-оплату\n";
    $older = $bill(100, ['created_at' => $now - 86400 * 400]);
    $a = $bill(100);
    $p = $payment(100);
    $db->createCommand()->update('shop_bill', ['paid_at' => time(), 'shop_payment_id' => $p->id], ['id' => $a->id])->execute();
    $alloc->auto(ShopPayment::findOne($p->id), 't1-'.$p->id);
    $a->refresh(); $older->refresh(); $p->refresh();
    check($a->paid_at && !$older->paid_at && la($a->id, $p->id) === 100.0 && $p->freeAmount === 0.0, 'А остаётся оплаченным, старый счёт денег не получил, аванса нет');
    check(ShopBill2payment::find()->select('source')->andWhere(['shop_bill_id' => $a->id, 'shop_payment_id' => $p->id])->scalar() === PaymentAllocator::SOURCE_GATEWAY, 'назначение осталось «онлайн-оплата»');
    $alloc->auto(ShopPayment::findOne($p->id), 't1b-'.$p->id);
    $a->refresh(); $older->refresh();
    check($a->paid_at && !$older->paid_at, 'повторная авторазноска тоже не переносит онлайн-оплату');

    echo "--- T4. услуга: старая часть оплаты без суммы + новая с суммой\n";
    $db->createCommand()->insert('cms_deal', ['created_at' => $now, 'start_at' => $now, 'cms_deal_type_id' => (int)$db->createCommand('SELECT id FROM cms_deal_type LIMIT 1')->queryScalar(),
        'cms_company_id' => $company->id, 'name' => 'T4', 'description' => '', 'amount' => 100, 'currency_code' => 'RUB', 'is_periodic' => 0, 'is_active' => 1, 'is_auto' => 0])->execute();
    $d4 = (int)$db->getLastInsertID();
    $s = $bill(100);
    $db->createCommand()->insert('cms_deal2bill', ['cms_deal_id' => $d4, 'shop_bill_id' => $s->id, 'created_at' => time()])->execute();
    $oldPay = $payment(60);
    $db->createCommand()->insert('shop_bill2payment', ['shop_bill_id' => $s->id, 'shop_payment_id' => $oldPay->id, 'created_at' => time()])->execute();
    $newPay = $payment(40);
    $alloc->manual(ShopPayment::findOne($newPay->id), [$s->id => 40], 't4-'.$newPay->id);
    $s->refresh();
    $dp = $alloc->dealPaid(\skeeks\cms\models\CmsDeal::findOne($d4))['RUB'];
    check($s->paid_at && $dp['paid'] === 100.0 && $dp['remaining'] === 0.0, 'счёт оплачен, услуга — оплачено 100, остаток 0');

    echo "--- T5. полностью оплаченный счёт закрывает каждую услугу без копеечного долга\n";
    $t5 = [];
    foreach (['T5-A', 'T5-B'] as $dn) {
        $db->createCommand()->insert('cms_deal', ['created_at' => $now, 'start_at' => $now, 'cms_deal_type_id' => (int)$db->createCommand('SELECT id FROM cms_deal_type LIMIT 1')->queryScalar(),
            'cms_company_id' => $company->id, 'name' => $dn, 'description' => '', 'amount' => 0.01, 'currency_code' => 'RUB', 'is_periodic' => 0, 'is_active' => 1, 'is_auto' => 0])->execute();
        $t5[] = (int)$db->getLastInsertID();
    }
    $s = $bill(0.02);
    foreach ($t5 as $d) {
        $db->createCommand()->insert('cms_deal2bill', ['cms_deal_id' => $d, 'shop_bill_id' => $s->id, 'created_at' => time()])->execute();
    }
    $payment(0.01, [$s->id]);
    $payment(0.01, [$s->id]);
    $s->refresh();
    $ok = (bool)$s->paid_at;
    foreach ($t5 as $d) {
        $dp = $alloc->dealPaid(\skeeks\cms\models\CmsDeal::findOne($d))['RUB'];
        $recorded = round((float)$db->createCommand('SELECT SUM(dp.amount) FROM cms_deal2payment dp JOIN shop_bill2payment bp ON bp.shop_payment_id = dp.shop_payment_id WHERE dp.cms_deal_id = :d AND bp.shop_bill_id = :b', [':d' => $d, ':b' => $s->id])->queryScalar(), 2);
        $ok = $ok && $dp['paid'] === 0.01 && $dp['remaining'] === 0.0 && $recorded === 0.01;
    }
    check($ok, 'каждая услуга оплачена на 0,01, долга нет, записанное совпадает с карточкой');
} catch (Throwable $e) {
    $tx->rollBack();
    echo "\n".$e->getMessage()."\n".$e->getFile().':'.$e->getLine()."\n";
    exit(1);
}
$tx->rollBack();
PaymentAllocator::dropPending();

echo "\nall {$checks} checks passed\n";
