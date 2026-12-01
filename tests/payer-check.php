<?php
/**
 * Плательщик счёта = плательщик оплаты (PayerCheck, решение 01.12.2026) на локальной базе.
 * Всё в транзакции с откатом: данные стенда не меняются.
 *
 * PAYMENT_ALLOCATION_TEST=local php tests/payer-check.php
 * (TEST_APP_ROOT — корень приложения, по умолчанию /app; TEST_COMPANY_ID — компания)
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
use skeeks\cms\shop\models\ShopPayment;
use skeeks\cms\shop\payment\PayerCheck;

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

$db = Yii::$app->db;
$tx = $db->beginTransaction();
try {
    Yii::$app->user->setIdentity(CmsUser::findOne((int)(getenv('TEST_ADMIN_ID') ?: 1)));
    $company = CmsCompany::findOne((int)(getenv('TEST_COMPANY_ID') ?: 0)) ?: CmsCompany::find()->orderBy(['id' => SORT_DESC])->one();
    $siteId = (int)Yii::$app->skeeks->site->id;
    $paySystemId = (int)$db->createCommand('SELECT shop_pay_system_id FROM shop_bill ORDER BY id DESC LIMIT 1')->queryScalar();
    $now = time();
    // Своих оплат у компании в тесте нет: «последний плательщик» считается только по тестовым.
    $db->createCommand()->update('shop_payment', ['is_debit' => 0], ['cms_company_id' => $company->id, 'is_debit' => 1])->execute();

    $contractor = function ($name, $inn, $link = true) use ($db, $siteId, $company) {
        $db->createCommand()->insert('cms_contractor', ['cms_site_id' => $siteId, 'contractor_type' => 'legal', 'name' => $name, 'inn' => $inn, 'created_at' => time()])->execute();
        $id = (int)$db->getLastInsertID();
        if ($link) {
            $db->createCommand()->insert('cms_company2contractor', ['cms_company_id' => $company->id, 'cms_contractor_id' => $id, 'created_at' => time()])->execute();
        }
        return $id;
    };
    $bill = function ($payer, $shift = 0) use ($db, $paySystemId, $company, $now) {
        $db->createCommand()->insert('shop_bill', ['created_at' => $now - 86400 + $shift, 'shop_pay_system_id' => $paySystemId, 'cms_company_id' => $company->id,
            'sender_contractor_id' => $payer, 'amount' => 1000, 'currency_code' => 'RUB', 'code' => 'payer-'.uniqid('', true), 'description' => 'payer test'])->execute();
        return ShopBill::findOne((int)$db->getLastInsertID());
    };
    $payment = function ($payer, array $bills, $at) use ($company) {
        $p = new ShopPayment();
        $p->setAttributes(['is_debit' => 1, 'amount' => 1000, 'currency_code' => 'RUB', 'comment' => 'payer test', 'cms_company_id' => $company->id, 'sender_contractor_id' => $payer], false);
        $p->cms_site_id = Yii::$app->skeeks->site->id;
        if ($bills) {
            $p->bills = $bills;
        }
        $p->save(false);
        $p->updateAttributes(['created_at' => $at]);
        return ShopPayment::findOne($p->id);
    };

    $a = $contractor('ООО «Тест-А»', '7700000001');
    $b = $contractor('ООО «Тест-Б»', '7700000002');
    $c = $contractor('ООО «Тест-В»', '7700000003');
    $bank = $contractor('ПАО БАНК//ИВАНОВ ИВАН//770000000099//МОСКВА//', '7700000099', false);

    echo "--- расхождение при привязке\n";
    $b1 = $bill($a);
    $p1 = $payment($b, [$b1->id], $now - 3600);
    $m = PayerCheck::mismatch($b1, $p1);
    check($m && (int)$m['payer']->id === $b && !$m['hasDocuments'], 'счёт на А оплачен Б — расхождение без документов');
    check(ShopBill::find()->andWhere(['id' => $b1->id])->andWhere(PayerCheck::mismatchCondition(ShopBill::tableName()))->exists(), 'счёт попадает в фильтр «плательщик не совпадает»');
    PayerCheck::applyPaymentPayer($b1, $p1, 'test-payer-'.$b1->id);
    $b1->refresh();
    check((int)$b1->sender_contractor_id === $b && strpos((string)$b1->sender_contractor_name, 'Тест-Б') !== false, '«Сделать плательщиком счёта»: плательщик и реквизиты счёта — Б');
    check(!PayerCheck::mismatch($b1, $p1) && !ShopBill::find()->andWhere(['id' => $b1->id])->andWhere(PayerCheck::mismatchCondition(ShopBill::tableName()))->exists(), 'расхождения больше нет');
    $r = PayerCheck::applyPaymentPayer($b1, $p1, 'test-payer-'.$b1->id);
    check(!empty($r['repeated']), 'повтор с тем же ключом ничего не меняет');

    echo "--- документы уже выставлены\n";
    $b2 = $bill($a);
    $p2 = $payment($b, [$b2->id], $now - 1800);
    $db->createCommand()->insert('shop_document', ['code' => 'payer-doc-'.uniqid(), 'type' => 'act', 'status' => 'issued', 'cms_company_id' => $company->id, 'buyer_contractor_id' => $a, 'amount' => 1000, 'currency_code' => 'RUB', 'created_at' => time()])->execute();
    $db->createCommand()->insert('shop_document2bill', ['shop_document_id' => (int)$db->getLastInsertID(), 'shop_bill_id' => $b2->id, 'created_at' => time()])->execute();
    $m = PayerCheck::mismatch($b2, $p2);
    check($m && $m['hasDocuments'], 'с документами — расхождение отмечено «есть документы»');
    check(ShopBill::find()->andWhere(['id' => $b2->id])->andWhere(PayerCheck::mismatchCondition(ShopBill::tableName()))->andWhere(PayerCheck::documentsCondition(ShopBill::tableName()))->exists(), 'фильтр «не совпадает, есть документы»');
    $refused = false;
    try {
        PayerCheck::applyPaymentPayer($b2, $p2, 'test-payer-'.$b2->id);
    } catch (\yii\base\Exception $e) {
        $refused = true;
    }
    $b2->refresh();
    check($refused && (int)$b2->sender_contractor_id === $a, 'с документами плательщика счёта не меняем');

    echo "--- нераспознанный плательщик (банк-посредник)\n";
    $b3 = $bill($a);
    $p3 = $payment($bank, [$b3->id], $now - 900);
    check(PayerCheck::paymentPayer($p3) === null && PayerCheck::mismatch($b3, $p3) === null, 'перевод через банк «БАНК//ФИО//…» — правило молчит');
    check(!ShopBill::find()->andWhere(['id' => $b3->id])->andWhere(PayerCheck::mismatchCondition(ShopBill::tableName()))->exists(), 'и в фильтр не попадает');

    echo "--- плательщик по умолчанию и предупреждение\n";
    $recent = PayerCheck::recentPayers($company->id);
    check($recent && (int)$recent[0]['contractor']->id === $b, 'последний распознанный плательщик — Б');
    check((int)PayerCheck::defaultPayer($company->id, null, [$a, $b, $c])->id === $b, 'по умолчанию в счёт — Б');
    $new = new ShopBill();
    $new->setAttributes(['cms_company_id' => $company->id, 'shop_pay_system_id' => $paySystemId, 'amount' => 500, 'currency_code' => 'RUB', 'description' => 'payer test'], false);
    $new->validate(['company_name']);
    $new->ensureSnapshotData();
    check((int)$new->sender_contractor_id === $b, 'новый счёт без плательщика (API) получает Б');
    $warn = new ShopBill(['cms_company_id' => $company->id, 'sender_contractor_id' => $c]);
    check(($w = PayerCheck::billPayerWarning($warn)) && strpos($w, 'Тест-Б') !== false, 'выбран ни разу не плативший В — предупреждение «последние оплаты были от Б»');
    $ok = new ShopBill(['cms_company_id' => $company->id, 'sender_contractor_id' => $b]);
    check(PayerCheck::billPayerWarning($ok) === null, 'выбран плативший Б — без предупреждения');
} catch (Throwable $e) {
    $tx->rollBack();
    echo "\n".$e->getMessage()."\n".$e->getFile().':'.$e->getLine()."\n";
    exit(1);
}
$tx->rollBack();

echo "\nall {$checks} checks passed\n";
