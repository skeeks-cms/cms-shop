<?php
/**
 * Подсказка «Привязать к счёту» и проверка связей платежа на локальной базе.
 * Всё выполняется в транзакции и откатывается: данные стенда не меняются.
 *
 * PAYMENT_SUGGESTION_TEST=local php tests/payment-bill-suggestion-db.php
 * (TEST_APP_ROOT — корень приложения, по умолчанию /app)
 */
if (getenv('PAYMENT_SUGGESTION_TEST') !== 'local') {
    throw new RuntimeException('Set PAYMENT_SUGGESTION_TEST=local.');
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
use skeeks\cms\rbac\CmsManager;
use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\shop\models\ShopPayment;
use skeeks\cms\shop\payment\PaymentBillSuggestion;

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

function suggested(ShopPayment $payment)
{
    $payment = ShopPayment::findOne($payment->id);
    return array_map('intval', array_column((new PaymentBillSuggestion(['payment' => $payment]))->getBills(), 'id'));
}

$db = Yii::$app->db;
$tx = $db->beginTransaction();
try {
    $admin = CmsUser::findOne((int)(getenv('TEST_ADMIN_ID') ?: 1));
    Yii::$app->user->setIdentity($admin);

    $companies = CmsCompany::find()->orderBy(['id' => SORT_DESC])->limit(2)->all();
    [$companyA, $companyB] = $companies;
    $contact = CmsUser::find()->orderBy(['id' => SORT_DESC])->one();
    $paySystemId = (int)$db->createCommand('SELECT shop_pay_system_id FROM shop_bill ORDER BY id DESC LIMIT 1')->queryScalar();

    $tz = new DateTimeZone(Yii::$app->timeZone);
    $paidAt = (new DateTime('2026-11-10 16:00:00', $tz))->getTimestamp();

    $bill = function (array $attrs) use ($db, $paySystemId, $paidAt) {
        $db->createCommand()->insert('shop_bill', array_merge([
            'created_at'         => $paidAt - 86400,
            'shop_pay_system_id' => $paySystemId,
            'amount'             => 1000,
            'currency_code'      => 'RUB',
            'code'               => 'test-'.uniqid('', true),
            'description'        => 'test',
        ], $attrs))->execute();
        return (int)$db->getLastInsertID();
    };
    $payment = function ($comment, $amount = 1000, array $attrs = []) use ($companyA, $contact, $paySystemId, $paidAt) {
        $p = new ShopPayment();
        $p->setAttributes(array_merge([
            'is_debit'           => 1,
            'amount'             => $amount,
            'currency_code'      => 'RUB',
            'comment'            => $comment,
            'cms_company_id'     => $companyA->id,
            'cms_user_id'        => $contact->id,
            'shop_pay_system_id' => $paySystemId,
            'cms_site_id'        => (int)Yii::$app->db->createCommand('SELECT cms_site_id FROM shop_payment ORDER BY id DESC LIMIT 1')->queryScalar(),
        ], $attrs), false);
        $p->created_at = $paidAt;
        if (!$p->save(false)) {
            throw new RuntimeException('payment not saved');
        }
        $p->updateAttributes(['created_at' => $paidAt]);
        return $p;
    };

    // Плательщик: своя компания, контакт без компании — да; другая компания с тем же контактом — нет.
    $own = $bill(['cms_company_id' => $companyA->id]);
    $otherCompany = $bill(['cms_company_id' => $companyB->id, 'cms_user_id' => $contact->id]);
    $contactOnly = $bill(['cms_user_id' => $contact->id]);
    check(suggested($payment("Оплата по счету №{$own}")) === [$own], 'счёт своей компании предложен');
    check(suggested($payment("Оплата по счету №{$otherCompany}")) === [], 'счёт другой компании с тем же контактом не предложен');
    check(suggested($payment("Оплата по счету №{$contactOnly}")) === [$contactOnly], 'счёт контакта без компании предложен');

    // Личный платёж (без компании): только личные счета клиента, не счета компании, где он контакт
    $personal = ['cms_company_id' => null];
    $companyOfContact = $bill(['cms_company_id' => $companyA->id, 'cms_user_id' => $contact->id]);
    check(suggested($payment("Оплата по счету №{$companyOfContact}", 1000, $personal)) === [], 'личный платёж: счёт компании, где клиент контакт, не предложен');
    check(suggested($payment("Оплата по счету №{$contactOnly}", 1000, $personal)) === [$contactOnly], 'личный платёж: личный счёт клиента предложен');
    $p = ShopPayment::findOne($payment('Без номера', 123, $personal)->id);
    $p->bills = [$companyOfContact];
    check(!$p->validate(['bills']), 'личный платёж: модель не даёт привязать счёт компании');

    // Валюта
    $usd = $bill(['cms_company_id' => $companyA->id, 'currency_code' => 'USD']);
    check(suggested($payment("Оплата по счету №{$usd}")) === [], 'счёт в другой валюте не предложен');

    // Номер назван, но не подошёл — по сумме не подбираем
    $byAmount = $bill(['cms_company_id' => $companyA->id, 'amount' => 777]);
    check(suggested($payment("Оплата по счету №{$usd}", 777)) === [], 'названный, но неподходящий номер — без подбора по сумме');
    check(suggested($payment('Оплата за поддержку сайта', 777)) === [$byAmount], 'без номера — единственный счёт на ту же сумму');
    check(suggested($payment("Оплата по счетам {$usd},{$otherCompany}", 777)) === [], 'явный список чужих/неподходящих счетов — без подбора по сумме');
    check(suggested($payment('Оплата по счёту №0', 777)) === [], 'номер счёта упомянут, но не разобран — без подбора по сумме');
    check(suggested($payment('Оплата по счёту №АБ-4172', 777)) === [], 'составной номер «№АБ-…» — без подбора по сумме');
    check(suggested($payment("Оплата по счёту №{$byAmount}/1", 777)) === [], 'составной номер «№<id>/1» — счёт с этим id и счёт по сумме не предложены');
    foreach (["№{$byAmount}.1", "№{$byAmount}_1", "№{$byAmount}МСК", "№{$byAmount}А", "№{$byAmount}.МСК",'No. АБ-4172', '№АБ.4172', 'на оплату №АБ-4172'] as $composite) {
        check(suggested($payment("Оплата по счёту {$composite}", 777)) === [], "составной номер «{$composite}» — ни по номеру, ни по сумме");
    }
    $l1 = $bill(['cms_company_id' => $companyA->id, 'amount' => 300]);
    $l2 = $bill(['cms_company_id' => $companyA->id, 'amount' => 300]);
    $l3 = $bill(['cms_company_id' => $companyA->id, 'amount' => 300]);
    check(suggested($payment("По счетам №{$l1},{$l2},{$l3}", 900)) === [$l1, $l2, $l3], 'список «№a,b,c» — предложены все три счёта');
    $bill(['cms_company_id' => $companyA->id, 'amount' => 777]);
    check(suggested($payment('Оплата за поддержку сайта', 777)) === [], 'два счёта на ту же сумму — подсказки нет');

    // Граница дня: счёт следующего дня не подходит, того же дня — подходит
    $nextDay = $bill(['cms_company_id' => $companyA->id, 'created_at' => (new DateTime('2026-11-11 15:00:00', $tz))->getTimestamp()]);
    $sameDay = $bill(['cms_company_id' => $companyA->id, 'created_at' => (new DateTime('2026-11-10 22:00:00', $tz))->getTimestamp()]);
    check(suggested($payment("Оплата по счету №{$nextDay}")) === [], 'счёт следующего дня не предложен');
    check(suggested($payment("Оплата по счету №{$sameDay}")) === [$sameDay], 'счёт того же дня предложен');

    // Два счёта, денег на один: разом нельзя, по одному — можно, оплачен только привязанный
    $b1 = $bill(['cms_company_id' => $companyA->id]);
    $b2 = $bill(['cms_company_id' => $companyA->id]);
    $p = $payment("Оплата по счетам №{$b1} и №{$b2}");
    $s = new PaymentBillSuggestion(['payment' => ShopPayment::findOne($p->id)]);
    check(count($s->getBills()) === 2 && !$s->getCanLinkAll(), 'два счёта на сумму больше платежа — привязать разом нельзя');
    try {
        (new PaymentBillSuggestion(['payment' => ShopPayment::findOne($p->id)]))->apply([$b1, $b2]);
        check(false, 'apply двух счетов должен отказать');
    } catch (yii\base\Exception $e) {
        check(strpos($e->getMessage(), 'не хватает') !== false, 'apply двух счетов отказал');
    }
    (new PaymentBillSuggestion(['payment' => ShopPayment::findOne($p->id)]))->apply([$b1]);
    check(ShopBill::findOne($b1)->paid_at && !ShopBill::findOne($b2)->paid_at, 'привязан и оплачен только выбранный счёт');

    // Обычное сохранение без изменения связей не пересоздаёт их строки
    $rows = function ($paymentId) use ($db) {
        return $db->createCommand('SELECT id FROM shop_bill2payment WHERE shop_payment_id = :p ORDER BY id', [':p' => $paymentId])->queryColumn()
            ?: [];
    };
    $before = $rows($p->id);
    $loaded = ShopPayment::findOne($p->id);
    $loaded->comment = $loaded->comment.' ';
    check($loaded->save() && $rows($p->id) === $before && $before, 'сохранение платежа без изменения счетов не пересоздаёт связи');
    $loaded = ShopPayment::findOne($p->id);
    $loaded->bills = [$b1];
    check($loaded->save() && $rows($p->id) === $before, 'присвоение того же набора счетов не пересоздаёт связи');

    // Устаревший выбор: счёт не из подсказки — ошибка, а не частичная привязка
    $b3 = $bill(['cms_company_id' => $companyA->id, 'amount' => 500]);
    $b4 = $bill(['cms_company_id' => $companyA->id, 'amount' => 500]);
    $p = $payment("Оплата по счетам №{$b3} и №{$b4}");
    $db->createCommand()->update('shop_bill', ['closed_at' => time()], ['id' => $b4])->execute();
    try {
        (new PaymentBillSuggestion(['payment' => ShopPayment::findOne($p->id)]))->apply([$b3, $b4]);
        check(false, 'apply с отменённым счётом должен отказать');
    } catch (yii\base\Exception $e) {
        check(!ShopPayment::findOne($p->id)->bills, 'отменённый счёт в выборе — ничего не привязано');
    }

    // Проверка связей в модели (форма, API): чужой счёт не привязать
    $p = ShopPayment::findOne($payment('Без номера', 123)->id);
    $p->bills = [$otherCompany];
    check(!$p->validate(['bills']), 'модель не даёт привязать счёт другой компании');
    $p = ShopPayment::findOne($p->id);
    $p->bills = [$own];
    check($p->validate(['bills']), 'модель даёт привязать счёт своей компании');
    $p = ShopPayment::findOne($payment('Без клиента', 123, ['cms_company_id' => null, 'cms_user_id' => null])->id);
    $p->bills = [$own];
    check(!$p->validate(['bills']), 'без плательщика счёт не привязать');

    // Доступ сотрудника: счёт, которого он не видит, не предлагается и не привязывается
    $worker = null;
    foreach (CmsUser::find()->andWhere(['is_worker' => 1])->limit(200)->all() as $candidate) {
        if (!Yii::$app->authManager->checkAccess($candidate->id, CmsManager::PERMISSION_ROLE_ADMIN_ACCESS)
            && !CmsCompany::find()->forManager($candidate)->andWhere(['cms_company.id' => $companyA->id])->exists()) {
            $worker = $candidate;
            break;
        }
    }
    if ($worker) {
        Yii::$app->user->setIdentity($worker);
        $p = $payment("Оплата по счету №{$own}");
        check(suggested($p) === [], 'сотрудник без доступа к счёту не видит его в подсказке');
        $p = ShopPayment::findOne($p->id);
        $p->bills = [$own];
        check(!$p->validate(['bills']), 'сотрудник без доступа не может привязать счёт через форму/API');
        Yii::$app->user->setIdentity($admin);
    } else {
        echo "skip сотрудник без доступа к компании не найден\n";
    }
} finally {
    $tx->rollBack();
}

echo "Все проверки пройдены ({$checks}), изменения откатены\n";
