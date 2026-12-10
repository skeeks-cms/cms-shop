<?php
/**
 * Договоры (Д1-3): договор счёта и основание «Договор №… от …» в счёте и документах.
 *
 * - договор строки = договор её услуги, у строки без услуги — договор единственной
 *   услуги счёта либо общий договор всех услуг счёта (contract\BillContracts);
 * - основанием годится только действующий договор, подписанный обеими сторонами
 *   (отметками либо подтверждением — ЭДО, скан): черновик, неподписанный, будущий,
 *   истёкший, с заявленным отказом и расторгнутый не печатаются;
 * - документ из счёта: один договор — вид, номер и дата основания; несколько (или
 *   договор не у всех строк) — перечень; без договора — счёт, как раньше; накладная,
 *   акт, УПД и XML; основание хранится в документе и после расторжения не меняется;
 *   перечень переживает сохранение формы и снимается ручной правкой основания;
 * - ядро без колонки cms_deal.cms_contract_id: договоров нет, всё по-старому;
 * - в карточке договор виден только сотруднику, которому он доступен.
 *
 * База стенда, всё в транзакции с откатом. Нужен skeeks/cms с договорами (Д1-2).
 *
 * BILL_CONTRACT_BASIS_TEST=local php tests/bill-contract-basis.php
 * (TEST_APP_ROOT, TEST_ADMIN_ID, TEST_DEAL_USER_ID — как в cms/tests/support/contract-stand.php)
 */
if (getenv('BILL_CONTRACT_BASIS_TEST') !== 'local') {
    throw new RuntimeException('Set BILL_CONTRACT_BASIS_TEST=local.');
}
$stand = require dirname(__DIR__, 2).'/cms/tests/support/contract-stand.php';

use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsContractSend;
use skeeks\cms\models\CmsDeal;
use skeeks\cms\shop\contract\BillContracts;
use skeeks\cms\shop\document\FnsUpdXmlGenerator;
use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\shop\models\ShopDocument;

/** Услуга «старого ядра»: колонки договора нет. */
class BillContractLegacyDeal extends CmsDeal
{
    public function hasAttribute($name)
    {
        return $name !== 'cms_contract_id' && parent::hasAttribute($name);
    }
}

$db = Yii::$app->db;
$transaction = $db->beginTransaction();
try {
    $stand->check(CmsDeal::hasContractColumn(), 'cms_deal.cms_contract_id есть (миграция Д1-2)');
    $stand->actAs($stand->admin);
    $today = CmsContract::today();
    $day = CmsContract::DAY;
    $now = time();
    $paySystemId = (int)$db->createCommand('SELECT shop_pay_system_id FROM shop_bill ORDER BY id DESC LIMIT 1')->queryScalar();
    $dealTypeId = (int)$db->createCommand('SELECT id FROM cms_deal_type ORDER BY id LIMIT 1')->queryScalar();

    $company = $stand->company('основание счёта');
    $seller = \skeeks\cms\models\CmsContractor::find()->our()->one();
    $buyer = $stand->contractor([], $company);

    // Подписан обеими сторонами: отметки и подтверждение (скан), как их оставляет ContractService.
    $marked = static function (CmsContract $contract) use ($db, $today, $day): CmsContract {
        $db->createCommand()->update(CmsContract::tableName(), ['signed_our_at' => $today - 20 * $day, 'signed_party_at' => $today - 19 * $day], ['id' => $contract->id])->execute();

        return CmsContract::findOne((int)$contract->id);
    };
    $signed = static function (CmsContract $contract) use ($marked, $stand): CmsContract {
        $contract = $marked($contract);
        $contract->attachFiles([$stand->token('scan.pdf')], \skeeks\cms\models\CmsContractFile::ROLE_SCAN);

        return CmsContract::findOne((int)$contract->id);
    };
    $contract = static function (string $number, array $attributes = []) use ($stand, $company, $today, $day): CmsContract {
        return $stand->contract(array_merge([
            'cms_company_id' => $company->id, 'number' => $number, 'contract_date' => '2026-03-05',
            'status' => CmsContract::STATUS_ACTIVE, 'start_at' => $today - 30 * $day,
        ], $attributes));
    };
    $deal = static function (string $name, ?CmsContract $contract) use ($db, $company, $dealTypeId, $now): CmsDeal {
        $db->createCommand()->insert('cms_deal', [
            'created_at' => $now, 'start_at' => $now, 'cms_deal_type_id' => $dealTypeId, 'cms_company_id' => $company->id,
            'name' => $name, 'description' => '', 'amount' => 1000, 'currency_code' => 'RUB', 'is_periodic' => 0,
            'is_active' => 1, 'is_auto' => 0, 'cms_contract_id' => $contract ? $contract->id : null,
        ])->execute();

        return CmsDeal::findOne((int)$db->getLastInsertID());
    };
    /** @param CmsDeal[] $deals услуги счёта; @param array $items строки: услуга строки либо null */
    $bill = static function (array $deals, array $items) use ($db, $company, $paySystemId, $seller, $buyer, $now): ShopBill {
        $db->createCommand()->insert('shop_bill', [
            'created_at' => $now - 86400, 'shop_pay_system_id' => $paySystemId, 'cms_company_id' => $company->id,
            'amount' => 1000 * max(1, count($items)), 'currency_code' => 'RUB', 'code' => 'd13-'.uniqid('', true),
            'description' => 'Оплата по тесту',
            'receiver_contractor_id' => $seller ? $seller->id : null, 'sender_contractor_id' => $buyer->id,
        ])->execute();
        $id = (int)$db->getLastInsertID();
        foreach ($deals as $one) {
            $db->createCommand()->insert('cms_deal2bill', ['cms_deal_id' => $one->id, 'shop_bill_id' => $id])->execute();
        }
        foreach ($items as $index => $one) {
            $db->createCommand()->insert('shop_bill_item', [
                'shop_bill_id' => $id, 'name' => 'Строка '.($index + 1), 'price' => 1000, 'amount' => 1000,
                'sort' => 100 + $index, 'cms_deal_id' => $one ? $one->id : null,
            ])->execute();
        }

        return ShopBill::findOne($id);
    };
    $basisNumbers = static fn(array $rows): array => array_values(array_map(static fn($one) => $one->number, BillContracts::basis($rows)));
    $rowNumbers = static fn(array $rows): array => array_map(static fn($row) => $row['basis'] ? $row['basis']->number : null, $rows);

    // ---------------------------------------------------------------- какой договор годится
    $c1 = $signed($contract('БК-1'));
    $c2 = $contract('БК-2', ['contract_date' => '2026-04-10']);
    $db->createCommand()->insert(CmsContractSend::tableName(), [
        'cms_contract_id' => $c2->id, 'sent_at' => $today - 10 * $day, 'method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'Диадок', 'edo_external_id' => 'd13-1',
    ])->execute();
    $unsigned = $contract('БК-НЕПОДПИСАН');
    $draft = $contract('БК-ЧЕРНОВИК', ['status' => CmsContract::STATUS_DRAFT]);
    $draftSigned = $signed($contract('БК-ЧЕРНОВИК-2', ['status' => CmsContract::STATUS_DRAFT]));
    $pending = $signed($contract('БК-БУДУЩИЙ', ['start_at' => $today + 5 * $day]));
    $expired = $signed($contract('БК-ИСТЁК', ['start_at' => $today - 400 * $day, 'end_at' => $today - 2 * $day]));
    $refusal = $signed($contract('БК-ОТКАЗ'));
    $db->createCommand()->update(CmsContract::tableName(), ['status' => CmsContract::STATUS_REFUSAL], ['id' => $refusal->id])->execute();
    $refusal = CmsContract::findOne((int)$refusal->id);
    $terminated = $signed($contract('БК-РАСТОРГНУТ'));
    $db->createCommand()->update(CmsContract::tableName(), ['status' => CmsContract::STATUS_TERMINATED], ['id' => $terminated->id])->execute();
    $terminated = CmsContract::findOne((int)$terminated->id);

    $stand->check(BillContracts::isBasis($c1), 'действующий договор с обеими подписями — основание');
    $stand->check($c2->signState !== CmsContract::SIGN_BOTH && $c2->hasSignProof() && BillContracts::isBasis($c2),
        'действующий договор без отметок подписей, но с подтверждением (ЭДО) — основание');
    $stand->check(!BillContracts::isBasis($unsigned) && mb_strpos(BillContracts::notBasisReason($unsigned), 'не подписан') !== false,
        'действующий неподписанный договор без подтверждения — не основание');
    foreach (['черновик' => $draft, 'черновик с подписями' => $draftSigned, 'ещё не начавшийся' => $pending, 'истёкший' => $expired, 'с заявленным отказом' => $refusal, 'расторгнутый' => $terminated] as $what => $one) {
        $stand->check(!BillContracts::isBasis($one) && BillContracts::notBasisReason($one) !== '', $what.' договор — не основание');
    }
    $stand->check(!BillContracts::isBasis(null) && BillContracts::notBasisReason($c1) === '', 'нет договора — нет основания; у годного договора причины отказа нет');
    // Замечание 23: одно правило с подтверждением подписи — отметок без подтверждения мало.
    $noProof = $marked($contract('БК-БЕЗ-ПОДТВЕРЖДЕНИЯ'));
    $stand->check($noProof->signState === CmsContract::SIGN_BOTH && !$noProof->hasSignProof() && !BillContracts::isBasis($noProof)
        && mb_strpos(BillContracts::notBasisReason($noProof), 'подтвержд') !== false,
        'договор с обеими отметками, но без сохранившегося подтверждения — не основание');

    // ---------------------------------------------------------------- договор строки и счёта
    $s1 = $deal('Услуга 1', $c1);
    $s1b = $deal('Услуга 1б', $c1);
    $s2 = $deal('Услуга 2', $c2);
    $sDraft = $deal('Услуга с черновиком', $draft);
    $sUnsigned = $deal('Услуга с неподписанным', $unsigned);
    $sExpired = $deal('Услуга с истёкшим', $expired);
    $sNone = $deal('Услуга без договора', null);

    $one = $bill([$s1], [null, null]);
    $rows = BillContracts::rows($one);
    $stand->check(count($rows) === 2 && $rowNumbers($rows) === ['БК-1', 'БК-1'] && BillContracts::kind($rows) === BillContracts::KIND_ONE,
        'счёт с одной услугой: строки без услуги получают её договор');
    $stand->check(BillContracts::billText($one) === 'Договор №БК-1 от 05.03.2026', 'основание счёта: «Договор №БК-1 от 05.03.2026»');

    $noItems = $bill([$s1], []);
    $stand->check(BillContracts::kind(BillContracts::rows($noItems)) === BillContracts::KIND_ONE && BillContracts::billText($noItems) === 'Договор №БК-1 от 05.03.2026',
        'старый счёт без строк: договор единственной услуги');

    $many = $bill([$s1, $s2], [$s1, $s2, $s1]);
    $rows = BillContracts::rows($many);
    $stand->check($rowNumbers($rows) === ['БК-1', 'БК-2', 'БК-1'] && BillContracts::kind($rows) === BillContracts::KIND_MANY && $basisNumbers($rows) === ['БК-1', 'БК-2'],
        'счёт с услугами под разными договорами: у каждой строки договор её услуги, у счёта — перечень');
    $stand->check(BillContracts::billText($many) === 'Договор №БК-1 от 05.03.2026, Договор №БК-2 от 10.04.2026', 'перечень договоров в основании счёта');

    $ownRow = $bill([$sNone], [$s2]);
    $stand->check($rowNumbers(BillContracts::rows($ownRow)) === ['БК-2'], 'услуга строки главнее единственной услуги счёта');

    $sameContract = $bill([$s1, $s1b], [null, null]);
    $rows = BillContracts::rows($sameContract);
    $stand->check($rowNumbers($rows) === ['БК-1', 'БК-1'] && BillContracts::kind($rows) === BillContracts::KIND_ONE,
        'несколько услуг под одним договором, строки без услуг: договор один');

    $unknown = $bill([$s1, $s2], [null, null]);
    $stand->check(BillContracts::kind(BillContracts::rows($unknown)) === BillContracts::KIND_NONE && BillContracts::billText($unknown) === '',
        'услуги под разными договорами, строки без услуг: договор строки неизвестен, основания нет');

    $partial = $bill([$s1, $sDraft], [$s1, $sDraft]);
    $rows = BillContracts::rows($partial);
    $stand->check($rowNumbers($rows) === ['БК-1', null] && $rows[1]['contract'] && $rows[1]['contract']->number === 'БК-ЧЕРНОВИК'
        && BillContracts::kind($rows) === BillContracts::KIND_MANY && BillContracts::billText($partial) === 'Договор №БК-1 от 05.03.2026',
        'договор не у всех строк: в перечне только годный договор, счёт не считается «под одним договором»');

    foreach (['черновик' => $sDraft, 'неподписанный' => $sUnsigned, 'истёкший' => $sExpired, 'без договора' => $sNone] as $what => $service) {
        $plain = $bill([$service], [null]);
        $stand->check(BillContracts::kind(BillContracts::rows($plain)) === BillContracts::KIND_NONE && BillContracts::billText($plain) === '',
            'услуга: '.$what.' — основание не печатается');
    }
    $none = $bill([$sNone], [null]);

    // ---------------------------------------------------------------- печать счёта
    $print = static fn(ShopBill $model): string => Yii::$app->view->renderFile(Yii::getAlias('@skeeks/cms/shop/views/shop-bill/bank_transfer.php'), ['model' => $model, 'isPdf' => true, 'noSignature' => true]);
    $html = $print($one);
    $stand->check(mb_strpos($html, 'Основание: Договор №БК-1 от 05.03.2026') !== false
        && mb_strpos($html, 'Основание:') > mb_strpos($html, 'Плательщик:') && mb_strpos($html, 'Основание:') < mb_strpos($html, 'Оплата по тесту'),
        'печать счёта: строка основания между плательщиком и описанием');
    $stand->check(mb_strpos($print($many), 'Основание: Договор №БК-1 от 05.03.2026, Договор №БК-2 от 10.04.2026') !== false, 'печать счёта: перечень договоров');
    $stand->check(mb_strpos($print($none), 'Основание') === false && mb_strpos($print($bill([$sDraft], [null])), 'Основание') === false,
        'печать счёта без годного договора не изменилась: строки основания нет');

    // ---------------------------------------------------------------- документ из счёта
    $document = static function (ShopBill $model, string $type): ShopDocument {
        $doc = ShopDocument::createFromBill($model, $type);
        $doc->status = ShopDocument::STATUS_ISSUED;
        if (!$doc->save()) {
            throw new RuntimeException('document: '.json_encode($doc->errors, JSON_UNESCAPED_UNICODE));
        }

        return ShopDocument::findOne((int)$doc->id);
    };
    $act = static fn(ShopDocument $doc): string => Yii::$app->view->renderFile(Yii::getAlias('@skeeks/cms/shop/views/shop-document/document.php'), ['model' => $doc, 'isPdf' => true, 'noSignature' => true]);
    $updPrint = static fn(ShopDocument $doc): string => Yii::$app->view->renderFile(Yii::getAlias('@skeeks/cms/shop/views/shop-document/upd.php'), ['model' => $doc, 'isPdf' => true, 'noSignature' => true]);

    $upd = $document($one, ShopDocument::TYPE_UPD);
    $base = $upd->resolvedBaseDocument('upd');
    $stand->check($base['name'] === 'Договор' && $base['number'] === 'БК-1' && $base['date'] === '2026-03-05' && $base['documents'] === []
        && $base['additionalInfo'] === 'Оплата по тесту', 'УПД из счёта с одним договором: вид, номер и дата основания — договор');
    $stand->check($upd->baseDocumentText('upd') === 'Договор №БК-1 от 05.03.2026' && mb_strpos($updPrint($upd), 'Договор №БК-1 от 05.03.2026') !== false,
        'печать УПД: основание — договор');
    $xml = (new FnsUpdXmlGenerator($upd))->generate();
    $xml = mb_convert_encoding($xml, 'UTF-8', 'Windows-1251');
    $stand->check(preg_match('~<ОснПер[^>]*РеквНаимДок="Договор"[^>]*РеквНомерДок="БК-1"[^>]*РеквДатаДок="05\.03\.2026"~u', $xml) === 1 && substr_count($xml, '<ОснПер') === 1,
        'XML УПД: основание передачи — договор');
    $stand->check((string)\yii\helpers\ArrayHelper::getValue($upd->document_data, 'waybill.base_document') === 'Договор №БК-1 от 05.03.2026',
        'накладная из того же счёта: основание — договор');

    $actDoc = $document($one, ShopDocument::TYPE_ACT);
    $stand->check($actDoc->contractBasisText() === 'Договор №БК-1 от 05.03.2026' && mb_strpos($act($actDoc), 'Основание: Договор №БК-1 от 05.03.2026') !== false,
        'акт: строка «Основание: Договор №БК-1 от 05.03.2026»');

    $updMany = $document($many, ShopDocument::TYPE_UPD);
    $base = $updMany->resolvedBaseDocument('upd');
    $stand->check($base['name'] === 'Счет' && $base['number'] === (string)$many->id && count($base['documents']) === 2
        && $updMany->baseDocumentText('upd') === 'Договор №БК-1 от 05.03.2026, Договор №БК-2 от 10.04.2026',
        'УПД из счёта с разными договорами: перечень договоров (поля основания — счёт)');
    $xml = mb_convert_encoding((new FnsUpdXmlGenerator($updMany))->generate(), 'UTF-8', 'Windows-1251');
    $stand->check(substr_count($xml, '<ОснПер') === 2 && mb_strpos($xml, 'РеквНомерДок="БК-1"') !== false && mb_strpos($xml, 'РеквНомерДок="БК-2"') !== false,
        'XML УПД: основание — каждый договор перечня');
    $stand->check(mb_strpos($act($document($many, ShopDocument::TYPE_ACT)), 'Основание: Договор №БК-1 от 05.03.2026, Договор №БК-2 от 10.04.2026') !== false, 'акт: перечень договоров');

    $updNone = $document($none, ShopDocument::TYPE_UPD);
    $base = $updNone->resolvedBaseDocument('upd');
    $stand->check($base['name'] === 'Счет' && $base['number'] === (string)$none->id && $base['documents'] === [] && $updNone->contractBasisText() === ''
        && (string)\yii\helpers\ArrayHelper::getValue($updNone->document_data, 'waybill.base_document') === 'Оплата по тесту'
        && !array_key_exists('base_documents', (array)$updNone->document_data['upd']),
        'документ из счёта без договора: основание — счёт, как раньше');
    $stand->check(mb_strpos($act($document($none, ShopDocument::TYPE_ACT)), 'Основание') === false, 'акт без договора: строки основания нет');
    $xml = mb_convert_encoding((new FnsUpdXmlGenerator($updNone))->generate(), 'UTF-8', 'Windows-1251');
    $stand->check(substr_count($xml, '<ОснПер') === 1 && mb_strpos($xml, 'РеквНаимДок="Счет"') !== false, 'XML УПД без договора: основание — счёт');

    // форма документа перечень не передаёт: сохранение без правки основания его оставляет, правка — снимает
    $data = (array)$updMany->document_data;
    unset($data['upd']['base_documents']);
    $updMany->document_data = $data;
    $updMany->comment_after = 'правка без основания';
    $stand->check($updMany->save() && count(ShopDocument::findOne((int)$updMany->id)->resolvedBaseDocument('upd')['documents']) === 2,
        'сохранение формы без правки основания: перечень договоров остался');
    $updMany = ShopDocument::findOne((int)$updMany->id);
    $data = (array)$updMany->document_data;
    unset($data['upd']['base_documents']);
    $data['upd']['base_document_name'] = 'Заказ';
    $data['upd']['base_document_number'] = '77';
    $updMany->document_data = $data;
    $updMany->save();
    $updMany = ShopDocument::findOne((int)$updMany->id);
    $stand->check($updMany->resolvedBaseDocument('upd')['documents'] === [] && $updMany->baseDocumentText('upd') === 'Заказ №77 от '.date('d.m.Y', (int)$many->created_at)
        && $updMany->contractBasisText() === '', 'ручная правка основания главнее: перечень снят');

    // основание не записано в документе (старый документ): берётся по услугам счёта
    $legacy = $document($one, ShopDocument::TYPE_UPD);
    $data = (array)$legacy->document_data;
    $data['upd']['base_document_name'] = $data['upd']['base_document_number'] = $data['upd']['base_document_date'] = '';
    $legacy->document_data = $data;
    $legacy->save();
    $legacy = ShopDocument::findOne((int)$legacy->id);
    $stand->check($legacy->resolvedBaseDocument('upd')['name'] === 'Договор' && $legacy->resolvedBaseDocument('upd')['number'] === 'БК-1',
        'документ без записанного основания: договор услуг счёта');

    // ---------------------------------------------------------------- расторжение: документ хранит основание, счёт — нет
    $db->createCommand()->update(CmsContract::tableName(), ['status' => CmsContract::STATUS_TERMINATED], ['id' => $c1->id])->execute();
    $stand->check(BillContracts::billText(ShopBill::findOne((int)$one->id)) === '', 'договор расторгнут: новый счёт основание не печатает');
    $stand->check(ShopDocument::findOne((int)$upd->id)->baseDocumentText('upd') === 'Договор №БК-1 от 05.03.2026'
        && ShopDocument::findOne((int)$actDoc->id)->contractBasisText() === 'Договор №БК-1 от 05.03.2026',
        'договор расторгнут: выпущенные документы основание не меняют');
    $stand->check(ShopDocument::findOne((int)$legacy->id)->resolvedBaseDocument('upd')['name'] === 'Счет', 'документ без записанного основания после расторжения: счёт');
    $db->createCommand()->update(CmsContract::tableName(), ['status' => CmsContract::STATUS_ACTIVE], ['id' => $c1->id])->execute();

    // ---------------------------------------------------------------- ядро без колонки
    $old = ShopBill::findOne((int)$one->id);
    $old->populateRelation('deals', [BillContractLegacyDeal::findOne((int)$s1->id)]);
    $rows = BillContracts::rows($old);
    $stand->check(BillContracts::kind($rows) === BillContracts::KIND_NONE && $rows[0]['contract'] === null && BillContracts::billText($old) === ''
        && BillContracts::visible($old) === [], 'услуга без колонки договора (старое ядро): договоров нет');
    $oldDoc = ShopDocument::createFromBill($old, ShopDocument::TYPE_UPD);
    $stand->check($oldDoc->document_data['upd']['base_document_name'] === 'Счет' && $oldDoc->document_data['upd']['base_document_number'] === (string)$one->id
        && mb_strpos($print($old), 'Основание') === false, 'старое ядро: документ и счёт печатаются как раньше');

    // ---------------------------------------------------------------- карточка: только доступный договор
    $numbers = static fn(array $list): array => array_map(static fn($row) => $row['contract']->number, $list);
    $stand->check($numbers(BillContracts::visible($partial)) === ['БК-1', 'БК-ЧЕРНОВИК'], 'администратор видит договоры услуг счёта, в том числе негодный');
    $visible = BillContracts::visible($partial);
    $stand->check($visible[0]['note'] === '' && mb_strpos($visible[1]['note'], 'черновик') !== false, 'у негодного договора — пояснение, почему он не печатается');
    $stand->check($numbers(BillContracts::visible(ShopDocument::findOne((int)$upd->id))) === ['БК-1'], 'карточка документа: договоры услуг его счетов');
    $stand->check(BillContracts::visible($none) === [], 'счёт без договора: строки «Договор» нет');
    $stand->check(BillContracts::visible($partial, $stand->worker) === [], 'сотрудник без доступа к клиенту: договор не называется');
    $stand->actAs($stand->worker);
    $stand->check(BillContracts::visible($partial) === [] && BillContracts::visible(ShopDocument::findOne((int)$upd->id)) === [],
        'то же для текущего сотрудника (карточка счёта и документа)');
    $stand->actAs(null);
    $stand->check(BillContracts::visible($partial) === [], 'гость договоров не видит');
    $stand->actAs($stand->admin);

    // ---------------------------------------------------------------- услуга другого клиента (замечание 7)
    $foreignCompany = $stand->company('чужой клиент');
    $foreignContract = $stand->contract(['cms_company_id' => $foreignCompany->id, 'number' => 'БК-ЧУЖОЙ', 'contract_date' => '2026-05-01',
        'status' => CmsContract::STATUS_ACTIVE, 'start_at' => $today - 30 * $day]);
    $foreignContract = $signed($foreignContract);
    $db->createCommand()->insert('cms_deal', [
        'created_at' => $now, 'start_at' => $now, 'cms_deal_type_id' => $dealTypeId, 'cms_company_id' => $foreignCompany->id,
        'name' => 'Услуга чужого клиента', 'description' => '', 'amount' => 1000, 'currency_code' => 'RUB', 'is_periodic' => 0,
        'is_active' => 1, 'is_auto' => 0, 'cms_contract_id' => $foreignContract->id,
    ])->execute();
    $foreignDeal = CmsDeal::findOne((int)$db->getLastInsertID());
    $stand->check(BillContracts::isBasis($foreignContract), 'заготовка: договор чужого клиента сам по себе годится основанием');

    // Строка счёта компании ссылается на услугу другой компании (услуга не из услуг счёта).
    $byItem = $bill([], [$foreignDeal]);
    $rows = BillContracts::rows($byItem);
    $stand->check(BillContracts::kind($rows) === BillContracts::KIND_NONE && $rows[0]['contract'] === null && $rows[0]['deal'] === null,
        'строка с услугой другого клиента: договора у строки нет');
    $stand->check(BillContracts::billText($byItem) === '' && mb_strpos($print($byItem), 'БК-ЧУЖОЙ') === false, 'счёт не печатает основанием договор другого клиента');
    $stand->check(BillContracts::visible($byItem) === [], 'карточка счёта не называет договор другого клиента');
    $doc = ShopDocument::createFromBill($byItem, ShopDocument::TYPE_UPD);
    $stand->check($doc->document_data['upd']['base_document_name'] === 'Счет' && mb_strpos(json_encode($doc->document_data, JSON_UNESCAPED_UNICODE), 'БК-ЧУЖОЙ') === false,
        'документ из такого счёта не получает основанием договор другого клиента');

    // То же, когда чужая услуга привязана к счёту (cms_deal2bill), а строка без услуги.
    $byLink = $bill([$foreignDeal], [null]);
    $stand->check(BillContracts::kind(BillContracts::rows($byLink)) === BillContracts::KIND_NONE && BillContracts::billText($byLink) === '',
        'услуга другого клиента среди услуг счёта основания не даёт');
    $mixed = $bill([$s1, $foreignDeal], [$s1, $foreignDeal]);
    $stand->check($basisNumbers(BillContracts::rows($mixed)) === ['БК-1'], 'своя услуга рядом с чужой: основанием только договор своей');

    // Запись строки: услуга должна принадлежать клиенту счёта.
    $edited = ShopBill::findOne((int)$one->id);
    $edited->billItemsData = [['name' => 'Строка', 'price' => 1000, 'quantity' => 1, 'cms_deal_id' => (int)$foreignDeal->id]];
    $edited->validate();
    $error = (string)$edited->getFirstError('billItemsData');
    $stand->check($error !== '' && mb_strpos($error, 'Услуга чужого клиента') === false && mb_strpos($error, $foreignCompany->name) === false,
        'счёт со строкой на услугу другого клиента не проходит проверку, услуга и клиент не названы');
    $edited = ShopBill::findOne((int)$one->id);
    $edited->billItemsData = [['name' => 'Строка', 'price' => 1000, 'quantity' => 1, 'cms_deal_id' => (int)$s1->id]];
    $edited->validate();
    $stand->check(!$edited->hasErrors('billItemsData'), 'строка с услугой клиента счёта проходит ('.$edited->getFirstError('billItemsData').')');
    $item = new \skeeks\cms\shop\models\ShopBillItem(['shop_bill_id' => (int)$one->id, 'name' => 'Строка', 'price' => 1000, 'amount' => 1000, 'quantity' => 1,
        'cms_deal_id' => (int)$foreignDeal->id]);
    $stand->check(!$item->validate(['cms_deal_id']), 'строка счёта сама не принимает услугу другого клиента');
    $item->cms_deal_id = (int)$s1->id;
    $stand->check($item->validate(['cms_deal_id']), 'строка счёта принимает услугу клиента счёта');

    echo "\nOK: {$stand->checks} checks\n";
} finally {
    $transaction->rollBack();
}
