<?php
/**
 * Договоры (Д1-3): договор счёта и основание «Договор №… от …» в счёте и документах.
 *
 * - договор строки = договор её услуги, у строки без услуги — договор единственной
 *   услуги счёта либо общий договор всех услуг счёта (contract\BillContracts);
 * - основанием годится только действующий договор, подписанный обеими сторонами
 *   (отметками либо подтверждением — ЭДО, скан): черновик, неподписанный, будущий,
 *   истёкший, заменённый и расторгнутый не печатаются; договор с заявленным отказом —
 *   основание до даты прекращения включительно (Д1-10);
 * - основание записывается в счёт при выставлении и печатается из записи: расторжение,
 *   отказ, замена, возврат договора в работу его не меняют; изменение состава счёта и
 *   «Обновить основание» пересчитывают; счёт без записи считается как раньше; документ
 *   по счёту берёт запись (Д1-10);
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
    foreach (['черновик' => $draft, 'черновик с подписями' => $draftSigned, 'ещё не начавшийся' => $pending, 'истёкший' => $expired, 'расторгнутый' => $terminated] as $what => $one) {
        $stand->check(!BillContracts::isBasis($one) && BillContracts::notBasisReason($one) !== '', $what.' договор — не основание');
    }
    // Д1-10: договор с заявленным отказом — основание до даты прекращения включительно.
    $stand->check(BillContracts::isBasis($refusal) && BillContracts::notBasisReason($refusal) === '', 'договор с заявленным отказом (дата прекращения не задана или впереди) — основание');
    $db->createCommand()->update(CmsContract::tableName(), ['ends_at_planned' => $today], ['id' => $refusal->id])->execute();
    $stand->check(BillContracts::isBasis(CmsContract::findOne((int)$refusal->id)), 'заявлен отказ, сегодня последний день — основание');
    $db->createCommand()->update(CmsContract::tableName(), ['ends_at_planned' => $today - $day], ['id' => $refusal->id])->execute();
    $refusalOver = CmsContract::findOne((int)$refusal->id);
    $stand->check(!BillContracts::isBasis($refusalOver) && mb_strpos(BillContracts::notBasisReason($refusalOver), 'истёк') !== false,
        'заявлен отказ, дата прекращения прошла — на следующий день не основание («истёк»)');
    $db->createCommand()->update(CmsContract::tableName(), ['ends_at_planned' => $today + 10 * $day], ['id' => $refusal->id])->execute();
    $refusal = CmsContract::findOne((int)$refusal->id);
    $unsignedRefusal = $contract('БК-ОТКАЗ-БЕЗ-ПОДПИСИ');
    $db->createCommand()->update(CmsContract::tableName(), ['status' => CmsContract::STATUS_REFUSAL], ['id' => $unsignedRefusal->id])->execute();
    $stand->check(!BillContracts::isBasis(CmsContract::findOne((int)$unsignedRefusal->id)), 'заявлен отказ без подтверждения подписи — не основание (прочие условия прежние)');
    // Д1-10: заменённый договор — не основание со дня начала нового.
    $replaced = $signed($contract('БК-ЗАМЕНЁН'));
    $db->createCommand()->update(CmsContract::tableName(), ['replaced_end_at' => $today], ['id' => $replaced->id])->execute();
    $stand->check(BillContracts::isBasis(CmsContract::findOne((int)$replaced->id)), 'заменяемый договор в свой последний день — ещё основание');
    $db->createCommand()->update(CmsContract::tableName(), ['replaced_end_at' => $today - $day], ['id' => $replaced->id])->execute();
    $replaced = CmsContract::findOne((int)$replaced->id);
    $stand->check(!BillContracts::isBasis($replaced) && mb_strpos(BillContracts::notBasisReason($replaced), 'заменён') !== false, 'заменённый договор — не основание');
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

    // ---------------------------------------------------------------- Д1-10: основание записывается при выставлении
    $stand->check(BillContracts::hasRecordColumn(), 'shop_bill.contract_basis есть (миграция Д1-10)');
    $stand->check(BillContracts::recorded(ShopBill::findOne((int)$one->id)) === null, 'счёт, выставленный раньше, записи не имеет: считается по текущему состоянию договоров');
    $cF = $signed($contract('БК-ФИКС', ['contract_date' => '2026-06-01']));
    $sF = $deal('Услуга под записью', $cF);
    $sF2 = $deal('Вторая услуга под записью', $cF);
    /** Счёт, выставленный как из формы: модель, услуги, строки. */
    $issue = static function (array $deals, array $items) use ($company, $paySystemId, $seller, $buyer): ShopBill {
        $model = new ShopBill();
        $model->shop_pay_system_id = $paySystemId;
        $model->cms_company_id = $company->id;
        $model->currency_code = 'RUB';
        $model->description = 'Оплата по тесту записи';
        $model->receiver_contractor_id = $seller ? $seller->id : null;
        $model->sender_contractor_id = $buyer->id;
        $model->amount = 1000 * max(1, count($items));
        $model->deals = array_map(static fn($one) => $one->id, $deals);
        $model->billItemsData = $items;
        if (!$model->save()) {
            throw new RuntimeException('bill: '.json_encode($model->errors, JSON_UNESCAPED_UNICODE));
        }

        return ShopBill::findOne((int)$model->id);
    };
    $row = static fn(string $name, ?CmsDeal $one = null): array => ['name' => $name, 'price' => 1000, 'quantity' => 1, 'amount' => 1000, 'cms_deal_id' => $one ? (int)$one->id : null];
    $fixed = $issue([$sF], [$row('Строка 1'), $row('Строка 2')]);
    $record = BillContracts::recorded($fixed);
    $stand->check($record !== null && $record['kind'] === BillContracts::KIND_ONE && count($record['rows']) === 1 && $record['rows'][0]['id'] === (int)$cF->id
        && $record['rows'][0]['number'] === 'БК-ФИКС' && $record['rows'][0]['date'] === '2026-06-01' && $record['at'] > 0,
        'основание записано в счёт при создании: вид, номер, дата и id договора');
    $stand->check(BillContracts::billText($fixed) === 'Договор №БК-ФИКС от 01.06.2026' && mb_strpos($print($fixed), 'Основание: Договор №БК-ФИКС от 01.06.2026') !== false,
        'счёт печатает записанное основание');
    $stand->check(!array_key_exists('contract_basis', array_flip($fixed->safeAttributes())), 'запись основания из запроса не заполняется');
    $stand->check(!array_key_exists('contract_basis', $fixed->toArray()) && $fixed->getAttribute('contract_basis') !== null,
        'запись основания в выдачу счёта (toArray, API) не попадает: в ней номера договоров, которые сотруднику могут быть недоступны');

    // Что бы ни стало с договором потом — выставленный счёт печатается по записи.
    $basisNow = static fn(ShopBill $model): string => BillContracts::billText(ShopBill::findOne((int)$model->id));
    $was = ['status' => CmsContract::STATUS_ACTIVE, 'ends_at_planned' => null, 'replaced_end_at' => null, 'terminated_at' => null];
    foreach ([
        'расторжение' => ['status' => CmsContract::STATUS_TERMINATED, 'terminated_at' => $today],
        'отказ, дата прекращения прошла' => ['status' => CmsContract::STATUS_REFUSAL, 'ends_at_planned' => $today - $day],
        'замена другим договором' => ['replaced_end_at' => $today - $day],
        'возврат договора в работу' => ['status' => CmsContract::STATUS_DRAFT],
    ] as $what => $change) {
        $db->createCommand()->update(CmsContract::tableName(), $change, ['id' => $cF->id])->execute();
        $stand->check(!BillContracts::isBasis(CmsContract::findOne((int)$cF->id)) && $basisNow($fixed) === 'Договор №БК-ФИКС от 01.06.2026', $what.': печать выставленного счёта не меняется');
        $db->createCommand()->update(CmsContract::tableName(), $was, ['id' => $cF->id])->execute();
    }
    $db->createCommand()->update('cms_deal', ['cms_contract_id' => $c2->id], ['id' => $sF->id])->execute();
    $stand->check($basisNow($fixed) === 'Договор №БК-ФИКС от 01.06.2026', 'смена договора у услуги: печать выставленного счёта не меняется');
    $visible = BillContracts::visible(ShopBill::findOne((int)$fixed->id));
    $visibleNumbers = array_map(static fn($one) => $one['contract']->number, $visible);
    $stand->check(in_array('БК-ФИКС', $visibleNumbers, true) && in_array('БК-2', $visibleNumbers, true), 'карточка: и записанный договор, и нынешний договор услуги');
    $notes = array_column(array_map(static fn($one) => ['n' => $one['contract']->number, 'note' => $one['note']], $visible), 'note', 'n');
    $stand->check($notes['БК-ФИКС'] === '' && mb_strpos($notes['БК-2'], 'Обновить основание') !== false,
        'карточка: записанный договор печатается, нынешний — нет, с подсказкой «Обновить основание»');
    $db->createCommand()->update('cms_deal', ['cms_contract_id' => $cF->id], ['id' => $sF->id])->execute();

    // Документ по счёту берёт запись счёта.
    $db->createCommand()->update(CmsContract::tableName(), ['status' => CmsContract::STATUS_TERMINATED], ['id' => $cF->id])->execute();
    $updFixed = $document(ShopBill::findOne((int)$fixed->id), ShopDocument::TYPE_UPD);
    $base = $updFixed->resolvedBaseDocument('upd');
    $stand->check($base['name'] === 'Договор' && $base['number'] === 'БК-ФИКС' && $base['date'] === '2026-06-01'
        && (string)\yii\helpers\ArrayHelper::getValue($updFixed->document_data, 'waybill.base_document') === 'Договор №БК-ФИКС от 01.06.2026',
        'документ по счёту после расторжения договора: основание — записанное в счёте');
    $stand->check(mb_strpos($act($document(ShopBill::findOne((int)$fixed->id), ShopDocument::TYPE_ACT)), 'Основание: Договор №БК-ФИКС от 01.06.2026') !== false,
        'акт по счёту: записанное основание');
    $data = (array)$updFixed->document_data;
    $data['upd']['base_document_name'] = $data['upd']['base_document_number'] = $data['upd']['base_document_date'] = '';
    $updFixed->document_data = $data;
    $updFixed->save();
    $stand->check(ShopDocument::findOne((int)$updFixed->id)->resolvedBaseDocument('upd')['number'] === 'БК-ФИКС',
        'документ без своего основания: запись его счёта, а не текущее состояние договора');

    // Сохранение без изменения состава записи не трогает; изменение состава — выставление заново.
    $recordBefore = (string)ShopBill::findOne((int)$fixed->id)->contract_basis;
    $same = ShopBill::findOne((int)$fixed->id);
    $same->description = 'Оплата по тесту записи, уточнено';
    $same->billItemsData = [$row('Строка 1'), $row('Строка 2')];
    $stand->check($same->save() && (string)ShopBill::findOne((int)$fixed->id)->contract_basis === $recordBefore && $basisNow($fixed) === 'Договор №БК-ФИКС от 01.06.2026',
        'правка счёта без изменения строк и услуг запись не пересчитывает ('.json_encode($same->errors, JSON_UNESCAPED_UNICODE).')');
    // Д1-12 (п. 5, решение владельца 11.12.2026): строки без услуги — не состав, от которого зависит основание.
    $changed = ShopBill::findOne((int)$fixed->id);
    $changed->billItemsData = [$row('Строка 1'), $row('Строка 2'), $row('Строка 3')];
    $changed->amount = 3000;
    $stand->check($changed->save() && (string)ShopBill::findOne((int)$fixed->id)->contract_basis === $recordBefore && $basisNow($fixed) === 'Договор №БК-ФИКС от 01.06.2026',
        'строка без услуги добавлена при расторгнутом договоре: записанное основание не пересчитано ('.json_encode($changed->errors, JSON_UNESCAPED_UNICODE).')');
    $db->createCommand()->update(CmsContract::tableName(), ['status' => CmsContract::STATUS_ACTIVE], ['id' => $cF->id])->execute();
    $withDeals = ShopBill::findOne((int)$fixed->id);
    $withDeals->deals = [$sF->id, $sF2->id];
    $stand->check($withDeals->save() && $basisNow($fixed) === 'Договор №БК-ФИКС от 01.06.2026', 'изменение услуг счёта пересчитывает основание');
    // Услуга строки («Распределение по услугам»): та же служба.
    $s2Fixed = $deal('Услуга под другим договором', $c2);
    $db->createCommand()->insert('cms_deal2bill', ['cms_deal_id' => $s2Fixed->id, 'shop_bill_id' => $fixed->id])->execute();
    $firstItem = ShopBill::findOne((int)$fixed->id)->billItems[0];
    $firstItem->updateAttributes(['cms_deal_id' => (int)$s2Fixed->id]);
    $stand->check(BillContracts::fix(ShopBill::findOne((int)$fixed->id)) && BillContracts::recorded(ShopBill::findOne((int)$fixed->id))['kind'] === BillContracts::KIND_MANY
        && $basisNow($fixed) === 'Договор №БК-2 от 10.04.2026',
        'строке назначена услуга: основание пересчитано (договор этой строки; у остальных строк он теперь неизвестен)');
    $stand->check(!BillContracts::fix(ShopBill::findOne((int)$fixed->id)), 'повторный вызов без изменений запись не трогает');

    // ---------------------------------------------------------------- Д1-12, п. 5: что пересчитывает запись
    // Решение владельца 11.12.2026: автоматически — только смена клиента счёта, услуг счёта или услуги строки.
    $cP = $signed($contract('БК-П5', ['contract_date' => '2026-08-01']));
    $sP = $deal('Услуга п. 5', $cP);
    $sP2 = $deal('Вторая услуга п. 5', $c2);
    $kept = $issue([$sP], [$row('Работы за месяц'), $row('Доп. работы')]);
    $textP = 'Договор №БК-П5 от 01.08.2026';
    $rawOf = static fn(ShopBill $model): string => (string)ShopBill::findOne((int)$model->id)->contract_basis;
    $autoNotes = static fn(ShopBill $model) => \skeeks\cms\models\CmsLog::find()->andWhere(['model_code' => $model->skeeksModelCode, 'model_id' => (int)$model->id])
        ->andWhere(['like', 'comment', 'Основание счёта пересчитано'])->orderBy(['id' => SORT_ASC])->all();
    $stand->check($basisNow($kept) === $textP && BillContracts::recorded($kept)['v'] === BillContracts::SIGNATURE_VERSION && !$autoNotes($kept),
        'заготовка: счёт выставлен с основанием-договором, запись — с отпечатком новой версии, в ленте записи о пересчёте нет');
    $rawP = $rawOf($kept);
    $edit = static function (ShopBill $model, array $items, array $attributes = []) {
        $one = ShopBill::findOne((int)$model->id);
        $one->billItemsData = $items;
        foreach ($attributes as $name => $value) {
            $one->{$name} = $value;
        }
        if (!$one->save()) {
            throw new RuntimeException('bill edit: '.json_encode($one->errors, JSON_UNESCAPED_UNICODE));
        }
    };
    foreach ([
        'расторжения' => ['status' => CmsContract::STATUS_TERMINATED, 'terminated_at' => $today],
        'отказа с прошедшей датой прекращения' => ['status' => CmsContract::STATUS_REFUSAL, 'ends_at_planned' => $today - $day],
        'замены другим договором' => ['replaced_end_at' => $today - $day],
    ] as $what => $change) {
        $db->createCommand()->update(CmsContract::tableName(), $change, ['id' => $cP->id])->execute();
        $stand->check(!BillContracts::isBasis(CmsContract::findOne((int)$cP->id)), 'заготовка: после '.$what.' договор — не основание');
        $edit($kept, [$row('Работы за месяц (исправлена опечатка)'), $row('Доп. работы')]);
        $stand->check($rawOf($kept) === $rawP && $basisNow($kept) === $textP, 'после '.$what.' договора: правка названия строки основание не меняет');
        $edit($kept, [['price' => 1500, 'amount' => 3000, 'quantity' => 2] + $row('Работы за месяц'), $row('Доп. работы')], ['amount' => 4000]);
        $stand->check($rawOf($kept) === $rawP && $basisNow($kept) === $textP, 'после '.$what.' договора: правка цены, количества и суммы основание не меняет');
        $edit($kept, [$row('Работы за месяц'), $row('Доп. работы'), $row('Строка без услуги')], ['amount' => 3000]);
        $edit($kept, [$row('Работы за месяц'), $row('Доп. работы')], ['amount' => 2000]);
        $stand->check($rawOf($kept) === $rawP && $basisNow($kept) === $textP && !$autoNotes($kept),
            'после '.$what.' договора: строка без услуги добавлена и удалена — основание прежнее, записи в ленте нет');
        $db->createCommand()->update(CmsContract::tableName(), $was, ['id' => $cP->id])->execute();
    }
    // Услуга строки — то, от чего основание зависит: пересчёт и запись в ленту счёта.
    $db->createCommand()->update(CmsContract::tableName(), ['status' => CmsContract::STATUS_TERMINATED, 'terminated_at' => $today], ['id' => $cP->id])->execute();
    $edit($kept, [$row('Работы за месяц', $sP), $row('Доп. работы')]);
    $notes = $autoNotes($kept);
    $stand->check($basisNow($kept) === '' && BillContracts::recorded(ShopBill::findOne((int)$kept->id))['kind'] === BillContracts::KIND_NONE && count($notes) === 1
        && mb_strpos($notes[0]->comment, 'основание-договор больше не печатается') !== false && mb_strpos($notes[0]->comment, 'БК-П5') === false,
        'строке назначена услуга (договор расторгнут): основание пересчитано, в ленте счёта запись без номера договора');
    $edit($kept, [$row('Работы за месяц, уточнено', $sP), $row('Доп. работы')]);
    $stand->check(count($autoNotes($kept)) === 1 && $basisNow($kept) === '', 'дальнейшая правка названия той же строки ничего не пересчитывает и не пишет');
    $db->createCommand()->update(CmsContract::tableName(), $was, ['id' => $cP->id])->execute();
    // Пересчёт, давший то же основание, записи не пишет.
    $edit($kept, [$row('Работы за месяц'), $row('Доп. работы')]);
    $notes = $autoNotes($kept);
    $stand->check($basisNow($kept) === $textP && count($notes) === 2 && mb_strpos($notes[1]->comment, 'в счёте печатается основание-договор') !== false
        && mb_strpos($notes[1]->comment, 'БК-П5') === false, 'услуга со строки снята (договор снова действует): основание пересчитано, запись в ленте');
    $edit($kept, [$row('Работы за месяц', $sP), $row('Доп. работы', $sP)]);
    $stand->check($basisNow($kept) === $textP && count($autoNotes($kept)) === 2, 'услуги строк изменены, основание вышло тем же: записи в ленте нет');
    // Услуги счёта.
    $withService = ShopBill::findOne((int)$kept->id);
    $withService->deals = [$sP->id, $sP2->id];
    $withService->billItemsData = [$row('Работы за месяц', $sP), $row('Доп. работы', $sP2)];
    $stand->check($withService->save() && BillContracts::recorded(ShopBill::findOne((int)$kept->id))['kind'] === BillContracts::KIND_MANY && count($autoNotes($kept)) === 3
        && mb_strpos($autoNotes($kept)[2]->comment, 'основание-договор изменилось') !== false && mb_strpos($autoNotes($kept)[2]->comment, 'БК-') === false,
        'услуги счёта изменены: основание пересчитано (два договора), запись в ленте без номеров');
    // Клиент счёта.
    $otherClient = $stand->company('п. 5, другой клиент');
    $moved = ShopBill::findOne((int)$kept->id);
    $moved->cms_company_id = (int)$otherClient->id;
    $moved->save(false);
    $stand->check($basisNow($kept) === '' && count($autoNotes($kept)) === 4, 'клиент счёта сменён: основание пересчитано (услуги прежнего клиента договора не дают), запись в ленте');

    // Счёт с прежним отпечатком (записан до этой правки: без версии, в отпечатке названия и цены строк).
    $legacySig = static function (ShopBill $model): string {
        $fresh = ShopBill::findOne((int)$model->id);
        $items = [];
        foreach ((array)$fresh->billItems as $item) {
            $items[] = [(int)$item->cms_deal_id, (int)$item->shop_product_id, trim((string)$item->name), (float)$item->quantity, round((float)$item->price, 4), round((float)$item->amount, 4)];
        }
        $deals = array_map('intval', \yii\helpers\ArrayHelper::getColumn((array)$fresh->deals, 'id'));
        sort($deals);

        return md5(json_encode([(int)$fresh->cms_company_id, (int)$fresh->cms_user_id, $deals, $items]));
    };
    $toLegacy = static function (ShopBill $model, ?string $sig = null) use ($db, $legacySig) {
        $data = json_decode((string)ShopBill::findOne((int)$model->id)->contract_basis, true);
        unset($data['v']);
        $data['sig'] = $sig ?? $legacySig($model);
        $db->createCommand()->update('shop_bill', ['contract_basis' => json_encode($data, JSON_UNESCAPED_UNICODE)], ['id' => $model->id])->execute();
    };
    $old = $issue([$sP], [$row('Старая строка'), $row('Ещё строка')]);
    $toLegacy($old);
    $stand->check(BillContracts::recorded(ShopBill::findOne((int)$old->id))['v'] === 1 && $basisNow($old) === $textP, 'заготовка: запись с прежним отпечатком (без версии)');
    $db->createCommand()->update(CmsContract::tableName(), ['status' => CmsContract::STATUS_TERMINATED, 'terminated_at' => $today], ['id' => $cP->id])->execute();
    $atBefore = BillContracts::recorded(ShopBill::findOne((int)$old->id))['at'];
    $touch = ShopBill::findOne((int)$old->id);
    $touch->description = 'Старый счёт, правка описания';
    $record = $touch->save() ? BillContracts::recorded(ShopBill::findOne((int)$old->id)) : null;
    $stand->check($record && $record['v'] === BillContracts::SIGNATURE_VERSION && $record['at'] === $atBefore && $record['rows'][0]['number'] === 'БК-П5' && $basisNow($old) === $textP
        && !$autoNotes($old), 'прежний отпечаток: первое сохранение без смены клиента и услуг основание не пересчитывает — отпечаток переведён на новую версию');
    $edit($old, [$row('Старая строка, исправлено'), ['price' => 700, 'amount' => 700] + $row('Ещё строка')], ['amount' => 1700]);
    $stand->check($basisNow($old) === $textP && !$autoNotes($old), 'после перевода: правка названия и цены строки основание не меняет');
    // Миграция переводит такие записи заранее — до первой правки строк.
    $byMigration = $issue([$sP], [$row('Счёт для миграции')]);
    $db->createCommand()->update(CmsContract::tableName(), $was, ['id' => $cP->id])->execute();
    BillContracts::refresh(ShopBill::findOne((int)$byMigration->id));
    $pending = $issue([$sP], [$row('Счёт с изменением, не учтённым прежним правилом')]);
    $toLegacy($byMigration);
    $toLegacy($pending, md5('состав изменён, пересчёта ещё не было'));
    $db->createCommand()->update(CmsContract::tableName(), ['status' => CmsContract::STATUS_TERMINATED, 'terminated_at' => $today], ['id' => $cP->id])->execute();
    require_once Yii::getAlias('@skeeks/cms/shop/migrations/m261211_160000__update_shop_bill__contract_basis_signature.php');
    $upgrade = new m261211_160000__update_shop_bill__contract_basis_signature(['db' => $db, 'compact' => true]);
    $upgrade->safeUp();
    $upgrade->safeUp();
    $stand->check(BillContracts::recorded(ShopBill::findOne((int)$byMigration->id))['v'] === BillContracts::SIGNATURE_VERSION && $basisNow($byMigration) === $textP
        && BillContracts::recorded(ShopBill::findOne((int)$pending->id))['v'] === 1, 'миграция: запись с совпавшим прежним отпечатком переведена без пересчёта, с несовпавшим — оставлена (повтор ничего не меняет)');
    $edit($byMigration, [$row('Счёт для миграции, исправлена опечатка')]);
    $stand->check($basisNow($byMigration) === $textP && !$autoNotes($byMigration), 'после миграции: первая же правка названия строки основание не меняет');
    $edit($pending, [$row('Счёт с изменением, не учтённым прежним правилом')]);
    $stand->check($basisNow($pending) === '' && BillContracts::recorded(ShopBill::findOne((int)$pending->id))['v'] === BillContracts::SIGNATURE_VERSION,
        'прежний отпечаток не совпал (состав менялся ещё по прежнему правилу): пересчёт, как и было бы до правки');
    $db->createCommand()->update(CmsContract::tableName(), $was, ['id' => $cP->id])->execute();

    // Счёт, выставленный до подписания договора, остаётся с основанием «счёт»; «Обновить основание» пересчитывает.
    $cLate = $contract('БК-ПОЗЖЕ', ['contract_date' => '2026-07-01']);
    $sLate = $deal('Услуга до подписания', $cLate);
    $early = $issue([$sLate], [$row('Строка')]);
    $record = BillContracts::recorded($early);
    $stand->check($record !== null && $record['kind'] === BillContracts::KIND_NONE && $record['rows'] === [] && BillContracts::billText($early) === ''
        && mb_strpos($print($early), 'Основание') === false, 'счёт до подписания договора: записано «без основания-договора»');
    $cLate = $signed($cLate);
    $stand->check(BillContracts::isBasis($cLate) && $basisNow($early) === '', 'договор подписан позже: выставленный счёт остаётся с основанием «счёт»');
    $earlyDoc = ShopDocument::createFromBill(ShopBill::findOne((int)$early->id), ShopDocument::TYPE_UPD);
    $stand->check($earlyDoc->document_data['upd']['base_document_name'] === 'Счет', 'документ по такому счёту: основание — счёт');
    $card = BillContracts::cardBasis(ShopBill::findOne((int)$early->id));
    $stand->check($card['recorded'] && $card['total'] === 0 && $card['text'] === '', 'карточка: основание записано, договора в нём нет');
    $visible = BillContracts::visible(ShopBill::findOne((int)$early->id));
    $stand->check(count($visible) === 1 && mb_strpos($visible[0]['note'], 'Обновить основание') !== false, 'карточка: у подписанного позже договора — подсказка «Обновить основание»');
    $refreshed = ShopBill::findOne((int)$early->id);
    $result = BillContracts::refresh($refreshed);
    $stand->check($result['changed'] && $result['before'] === '' && $result['after'] === 'Договор №БК-ПОЗЖЕ от 01.07.2026' && $basisNow($early) === 'Договор №БК-ПОЗЖЕ от 01.07.2026'
        && BillContracts::billText($refreshed) === 'Договор №БК-ПОЗЖЕ от 01.07.2026', '«Обновить основание»: основание записано заново по текущему состоянию');
    $stand->check(!BillContracts::refresh(ShopBill::findOne((int)$early->id))['changed'], '«Обновить основание» повторно: основание прежнее');
    // Счёт без записи: «Обновить основание» записывает; обычное сохранение — нет.
    $legacyBill = $bill([$sLate], [null]);
    $legacyModel = ShopBill::findOne((int)$legacyBill->id);
    $legacyModel->description = 'Старый счёт, правка';
    $stand->check($legacyModel->save() && BillContracts::recorded(ShopBill::findOne((int)$legacyBill->id)) === null
        && $basisNow($legacyBill) === 'Договор №БК-ПОЗЖЕ от 01.07.2026', 'счёт без записи после сохранения остаётся без записи и считается как раньше');
    BillContracts::refresh(ShopBill::findOne((int)$legacyBill->id));
    $stand->check(BillContracts::recorded(ShopBill::findOne((int)$legacyBill->id)) !== null, 'счёт без записи: «Обновить основание» записывает основание');
    // Карточка: недоступный договор в основании не называется, только считается.
    $card = BillContracts::cardBasis(ShopBill::findOne((int)$early->id));
    $hiddenCard = BillContracts::cardBasis(ShopBill::findOne((int)$early->id), $stand->worker);
    $stand->check($card['text'] === 'Договор №БК-ПОЗЖЕ от 01.07.2026' && $card['hidden'] === 0 && $hiddenCard['text'] === '' && $hiddenCard['hidden'] === 1 && $hiddenCard['total'] === 1,
        'карточка счёта: администратору основание названо, сотруднику без доступа к договору — нет');

    // ---------------------------------------------------------------- Д1-11, Б6: документ и его счета — одного клиента
    $c6 = $signed($contract('БК-Б6', ['contract_date' => '2026-09-01']));
    $s6 = $deal('Услуга для проверки клиента документа', $c6);
    $bill6 = $issue([$s6], [$row('Строка')]);
    $stand->check(BillContracts::billText($bill6) === 'Договор №БК-Б6 от 01.09.2026', 'заготовка: счёт компании А с записанным основанием');
    $otherClient = $stand->company('документ другого клиента');
    $otherBuyer = $stand->contractor(['name' => 'ООО «Другой клиент документа»'], $otherClient);
    // A mixed link that is already in the database (older data): the basis is not taken from the bill of another client.
    $mixed6 = $document($bill6, ShopDocument::TYPE_UPD);
    $data = (array)$mixed6->document_data;
    $data['upd']['base_document_name'] = $data['upd']['base_document_number'] = $data['upd']['base_document_date'] = '';
    unset($data['upd']['base_documents']);
    $db->createCommand()->update('shop_document', ['cms_company_id' => $otherClient->id, 'document_data' => json_encode($data, JSON_UNESCAPED_UNICODE)], ['id' => $mixed6->id])->execute();
    $mixed6 = ShopDocument::findOne((int)$mixed6->id);
    $base = $mixed6->resolvedBaseDocument('upd');
    $basis6 = BillContracts::documentBasis($mixed6);
    $stand->check(count($mixed6->bills) === 1 && BillContracts::documentBills($mixed6) === [] && $basis6['kind'] === BillContracts::KIND_NONE && $basis6['rows'] === []
        && mb_strpos(json_encode($base, JSON_UNESCAPED_UNICODE), 'БК-Б6') === false && $base['number'] !== (string)$bill6->id && $mixed6->contractBasisText() === ''
        && BillContracts::documentRows($mixed6) === [] && BillContracts::visible($mixed6) === [],
        'Б6: документ компании Б со счётом компании А в связях — основание из чужого счёта не берётся, чужой счёт запасным основанием не называется');
    $xml6 = mb_convert_encoding((new FnsUpdXmlGenerator($mixed6))->generate(), 'UTF-8', 'Windows-1251');
    $stand->check(mb_strpos($xml6, 'БК-Б6') === false && mb_strpos($updPrint($mixed6), 'БК-Б6') === false && mb_strpos($act($mixed6), 'БК-Б6') === false,
        'Б6: печать и XML такого документа договор другой компании не называют');
    // A new link of that kind is refused: the field «Счета», the source bill of a row, a row saved on its own.
    $newDoc = static function () use ($otherClient, $otherBuyer, $seller): ShopDocument {
        $model = new ShopDocument();
        $model->type = ShopDocument::TYPE_UPD;
        $model->cms_company_id = $otherClient->id;
        $model->currency_code = 'RUB';
        $model->seller_contractor_id = $seller ? $seller->id : null;
        $model->buyer_contractor_id = $otherBuyer->id;

        return $model;
    };
    $linking = $newDoc();
    $linking->bills = [(int)$bill6->id];
    $stand->check(!$linking->validate() && $linking->getFirstError('bills') === ShopDocument::BILL_CLIENT_ERROR
        && mb_strpos(json_encode($linking->errors, JSON_UNESCAPED_UNICODE), (string)$company->name) === false, 'Б6: новый документ компании Б со счётом компании А в поле «Счета» не проходит проверку');
    $byRow = $newDoc();
    $byRow->documentItemsData = [['name' => 'Строка', 'price' => 1000, 'quantity' => 1, 'source_shop_bill_id' => (int)$bill6->id]];
    $stand->check(!$byRow->validate() && $byRow->getFirstError('documentItemsData') === ShopDocument::BILL_CLIENT_ERROR, 'Б6: строка документа со счётом-источником другого клиента — отказ');
    $ownDoc = $newDoc();
    $ownDoc->cms_company_id = $company->id;
    $ownDoc->buyer_contractor_id = $buyer->id;
    $ownDoc->bills = [(int)$bill6->id];
    $ownDoc->validate();
    $stand->check(!$ownDoc->hasErrors('bills') && !$ownDoc->hasErrors('documentItemsData'), 'Б6: счёт своего клиента связывается как раньше ('.json_encode($ownDoc->errors, JSON_UNESCAPED_UNICODE).')');
    $item6 = new \skeeks\cms\shop\models\ShopDocumentItem(['shop_document_id' => (int)$mixed6->id, 'name' => 'Строка', 'price' => 1000, 'amount' => 1000, 'quantity' => 1,
        'source_shop_bill_id' => (int)$bill6->id]);
    $stand->check(!$item6->validate(['source_shop_bill_id']) && $item6->getFirstError('source_shop_bill_id') === ShopDocument::BILL_CLIENT_ERROR,
        'Б6: строка документа сама не принимает счёт-источник другого клиента');
    // The existing mixed link is not repaired and does not block the document: it is saved as before.
    $mixed6->comment_after = 'правка документа со старой смешанной связью';
    $stand->check($mixed6->save() && count(ShopDocument::findOne((int)$mixed6->id)->bills) === 1, 'Б6: документ с прежней смешанной связью сохраняется, связь не удаляется ('.json_encode($mixed6->errors, JSON_UNESCAPED_UNICODE).')');

    // ---------------------------------------------------------------- Д1-11, Б1: основание в данных документа — по видимости договора
    $upd1 = $document($bill6, ShopDocument::TYPE_UPD);
    [$forAdmin, $hiddenForAdmin] = BillContracts::documentDataFor($upd1, $upd1->document_data);
    [$forWorker, $hiddenForWorker] = BillContracts::documentDataFor($upd1, $upd1->document_data, $stand->worker);
    $stand->check(!$hiddenForAdmin && $forAdmin['upd']['base_document_number'] === 'БК-Б6' && mb_strpos(json_encode($forAdmin, JSON_UNESCAPED_UNICODE), 'БК-Б6') !== false,
        'Б1: сотруднику, который видит договор, основание в данных документа отдаётся целиком');
    $stand->check($hiddenForWorker && mb_strpos(json_encode($forWorker, JSON_UNESCAPED_UNICODE), 'БК-Б6') === false && mb_strpos(json_encode($forWorker, JSON_UNESCAPED_UNICODE), '2026-09-01') === false
        && $forWorker['upd']['base_document_name'] === 'Договор' && $forWorker['upd']['consignee'] === $forAdmin['upd']['consignee'],
        'Б1: сотруднику без доступа к договору номер и дата основания (УПД и накладная) не называются, остальные данные документа на месте');
    $many1 = $document($issue([$s6, $deal('Вторая услуга Б1', $c2)], [$row('Строка 1', $s6), $row('Строка 2')]), ShopDocument::TYPE_UPD);
    [$manyWorker, $manyHidden] = BillContracts::documentDataFor($many1, $many1->document_data, $stand->worker);
    $stand->check(!empty($many1->document_data['upd']['base_documents']) && $manyHidden && ($manyWorker['upd']['base_documents'] ?? []) === []
        && mb_strpos(json_encode($manyWorker, JSON_UNESCAPED_UNICODE), 'БК-Б6') === false, 'Б1: перечень договоров-оснований скрыт так же');
    [$guestData, $guestHidden] = [null, null];
    $stand->actAs(null);
    [$guestData, $guestHidden] = BillContracts::documentDataFor($upd1, $upd1->document_data);
    $stand->actAs($stand->admin);
    $stand->check($guestHidden && mb_strpos(json_encode($guestData, JSON_UNESCAPED_UNICODE), 'БК-Б6') === false, 'Б1: без сотрудника основание не называется');
    $stand->check(mb_strpos($updPrint($upd1), 'Договор №БК-Б6 от 01.09.2026') !== false, 'Б1: печать документа договор печатает, как и раньше');
    // A form that does not send the basis (it is hidden from its employee) keeps the stored one.
    $kept = ShopDocument::findOne((int)$upd1->id);
    $posted = (array)$kept->document_data;
    unset($posted['upd']['base_document_name'], $posted['upd']['base_document_number'], $posted['upd']['base_document_date'], $posted['waybill']['base_document']);
    $kept->document_data = $posted;
    $kept->comment_after = 'правка без полей основания';
    $kept->save();
    $kept = ShopDocument::findOne((int)$upd1->id);
    $stand->check($kept->document_data['upd']['base_document_number'] === 'БК-Б6' && $kept->document_data['upd']['base_document_date'] === '2026-09-01'
        && $kept->document_data['waybill']['base_document'] === 'Договор №БК-Б6 от 01.09.2026', 'Б1: сохранение формы без полей основания записанное основание не стирает');

    // ---------------------------------------------------------------- Д1-13, п. 1: источники основания хранятся в документе
    $json = static fn($value): string => json_encode($value, JSON_UNESCAPED_UNICODE);
    $reload = static fn(ShopDocument $doc): ShopDocument => ShopDocument::findOne((int)$doc->id);
    $forUser = static fn(ShopDocument $doc, $user) => BillContracts::documentDataFor($doc, $doc->document_data, $user);
    $unlink = static function (CmsDeal $service, ShopBill $model, ?CmsContract $to = null) use ($db) {
        // The service is moved to work without a contract (or under another one) and the basis of the bill is refreshed.
        $db->createCommand()->update('cms_deal', ['cms_contract_id' => $to ? $to->id : null], ['id' => $service->id])->execute();
        BillContracts::refresh(ShopBill::findOne((int)$model->id));
    };
    $c13 = $signed($contract('БК-13-ЧУЖОЙ', ['contract_date' => '2026-10-01']));
    $s13 = $deal('Услуга Д1-13', $c13);
    $bill13 = $issue([$s13], [$row('Строка', $s13)]);
    $upd13 = $document($bill13, ShopDocument::TYPE_UPD);
    $unlink($s13, $bill13);
    $upd13 = $reload($upd13);
    $stand->check(BillContracts::billText(ShopBill::findOne((int)$bill13->id)) === '' && BillContracts::documentContractIds($upd13) === []
        && $upd13->document_data['upd']['base_document_number'] === 'БК-13-ЧУЖОЙ', 'заготовка: услуга переведена на работу без договора, основание счёта обновлено — по нынешним связям договоров у УПД нет, номер в УПД прежний');
    [$data, $hidden] = $forUser($upd13, $stand->worker);
    $stand->check($hidden && mb_strpos($json($data), 'БК-13-ЧУЖОЙ') === false && mb_strpos($json($data), '2026-10-01') === false,
        'Д1-13: после пересчёта счёта сотруднику без доступа к исходному договору номер и дата основания УПД не называются');
    [$data, $hidden] = $forUser($upd13, $stand->admin);
    $stand->check(!$hidden && $data['upd']['base_document_number'] === 'БК-13-ЧУЖОЙ', 'Д1-13: администратору основание отдаётся');
    $stand->check(BillContracts::documentSource($upd13) === ['state' => BillContracts::SOURCE_KNOWN, 'ids' => [(int)$c13->id]], 'Д1-13: документ из счёта хранит id договора-источника основания');
    $stand->check(!array_key_exists(BillContracts::SOURCE_KEY, (array)$upd13->toArray()['document_data']) && !array_key_exists(BillContracts::SOURCE_KEY, $forUser($upd13, $stand->admin)[0]),
        'Д1-13: служебные источники в выдачу документа (toArray, API) не попадают');
    // The source is replaced by another contract the employee sees: the stored number is of the first one.
    $cSeen = $signed($contract('БК-13-ВИДИМЫЙ', ['worker_id' => $stand->worker->id]));
    $unlink($s13, $bill13, $cSeen);
    $upd13 = $reload($upd13);
    $sees = static fn(CmsContract $one) => CmsContract::find()->forManager($stand->worker)->andWhere([CmsContract::tableName().'.id' => (int)$one->id])->exists();
    [$data, $hidden] = $forUser($upd13, $stand->worker);
    $stand->check($sees($cSeen) && !$sees($c13) && BillContracts::documentContractIds($upd13) === [(int)$cSeen->id] && $hidden && mb_strpos($json($data), 'БК-13-ЧУЖОЙ') === false,
        'Д1-13: источник заменён другим, видимым договором — проверяется договор, чей номер записан, а не нынешний');
    $stand->check(mb_strpos($updPrint($upd13), 'Договор №БК-13-ЧУЖОЙ от 01.10.2026') !== false
        && mb_strpos(mb_convert_encoding((new FnsUpdXmlGenerator($upd13))->generate(), 'UTF-8', 'Windows-1251'), 'РеквНомерДок="БК-13-ЧУЖОЙ"') !== false,
        'Д1-13: печать и XML выпущенного УПД сохраняют записанные реквизиты');
    // An employee who sees the source contract gets the number, whatever the links are now.
    $cOwn13 = $signed($contract('БК-13-СВОЙ', ['contract_date' => '2026-10-02', 'worker_id' => $stand->worker->id]));
    $sOwn13 = $deal('Услуга сотрудника Д1-13', $cOwn13);
    $billOwn13 = $issue([$sOwn13], [$row('Строка', $sOwn13)]);
    $updOwn13 = $document($billOwn13, ShopDocument::TYPE_UPD);
    $unlink($sOwn13, $billOwn13);
    [$data, $hidden] = $forUser($reload($updOwn13), $stand->worker);
    $stand->check(!$hidden && $data['upd']['base_document_number'] === 'БК-13-СВОЙ', 'Д1-13: сотруднику с доступом к исходному договору основание отдаётся и после пересчёта счёта');
    // Several contracts in the basis.
    $s13b = $deal('Вторая услуга Д1-13', $c13);
    $sOwn13b = $deal('Вторая услуга сотрудника Д1-13', $cOwn13);
    $billMany13 = $issue([$s13b, $sOwn13b], [$row('Строка 1', $s13b), $row('Строка 2', $sOwn13b)]);
    $updMany13 = $document($billMany13, ShopDocument::TYPE_UPD);
    $ids = BillContracts::documentSource($updMany13)['ids'];
    sort($ids);
    $stand->check(count($updMany13->document_data['upd']['base_documents']) === 2 && $ids === [(int)$c13->id, (int)$cOwn13->id], 'Д1-13: перечень из двух договоров — источники оба');
    $db->createCommand()->update('cms_deal', ['cms_contract_id' => null], ['id' => [$s13b->id, $sOwn13b->id]])->execute();
    BillContracts::refresh(ShopBill::findOne((int)$billMany13->id));
    [$data, $hidden] = $forUser($reload($updMany13), $stand->worker);
    $stand->check($hidden && mb_strpos($json($data), 'БК-13-ЧУЖОЙ') === false && mb_strpos($json($data), 'БК-13-СВОЙ') === false,
        'Д1-13: перечень после пересчёта счёта — сотруднику, который видит не все исходные договоры, не называется ни один');
    [$data, $hidden] = $forUser($reload($updMany13), $stand->admin);
    $stand->check(!$hidden && count($data['upd']['base_documents']) === 2, 'Д1-13: администратору перечень отдаётся');
    // The service key never comes from a request and survives a form that does not send it.
    $posted = $reload($upd13);
    $forged = (array)$posted->document_data;
    $forged[BillContracts::SOURCE_KEY] = ['ids' => []];
    $posted->document_data = $forged;
    $posted->comment_after = 'правка с подменой источников';
    $stand->check($posted->save() && BillContracts::documentSource($reload($upd13)) === ['state' => BillContracts::SOURCE_KNOWN, 'ids' => [(int)$c13->id]], 'Д1-13: источники из запроса не принимаются ('.$json($posted->errors).')');
    $posted = $reload($upd13);
    $plain = (array)$posted->document_data;
    unset($plain[BillContracts::SOURCE_KEY]);
    $posted->document_data = $plain;
    $posted->comment_after = 'правка формой без служебного ключа';
    $stand->check($posted->save() && BillContracts::documentSource($reload($upd13)) === ['state' => BillContracts::SOURCE_KNOWN, 'ids' => [(int)$c13->id]], 'Д1-13: форма без служебного ключа источники не стирает');
    // A document made before this rule: the source is unknown.
    $dropSource = static function (ShopDocument $doc) use ($db) {
        $data = (array)ShopDocument::findOne((int)$doc->id)->document_data;
        unset($data[BillContracts::SOURCE_KEY]);
        $db->createCommand()->update('shop_document', ['document_data' => json_encode($data, JSON_UNESCAPED_UNICODE)], ['id' => $doc->id])->execute();
    };
    $dropSource($upd13);
    $legacy13 = $reload($upd13);
    [$data, $hidden] = $forUser($legacy13, $stand->worker);
    $stand->check(BillContracts::documentSource($legacy13) === null && $hidden && mb_strpos($json($data), 'БК-13-ЧУЖОЙ') === false,
        'Д1-13: прежний документ с неизвестным источником (нынешние связи ведут к другому договору) — номер скрыт');
    $stand->check(!$forUser($legacy13, $stand->admin)[1], 'Д1-13: администратору основание прежнего документа отдаётся');
    $dropSource($updOwn13);
    [$data, $hidden] = $forUser($reload($updOwn13), $stand->worker);
    $stand->check($hidden && mb_strpos($json($data), 'БК-13-СВОЙ') === false, 'Д1-13: прежний документ, связи которого пусты, — номер скрыт всем, кроме администратора, пока источник не установлен');
    // …and one whose links still lead to the contract of the stored number: the source is found by them.
    $sLive13 = $deal('Услуга с целой связью Д1-13', $cOwn13);
    $updLive13 = $document($issue([$sLive13], [$row('Строка', $sLive13)]), ShopDocument::TYPE_UPD);
    $dropSource($updLive13);
    $stand->check(!$forUser($reload($updLive13), $stand->worker)[1], 'Д1-13: прежний документ с целой связью — источник определяется по счёту, видящему договор основание отдаётся');
    require_once Yii::getAlias('@skeeks/cms/shop/migrations/m261211_170000__update_shop_document__basis_source.php');
    $sourceMigration = new m261211_170000__update_shop_document__basis_source(['db' => $db, 'compact' => true]);
    $sourceMigration->safeUp();
    $sourceMigration->safeUp();
    $stand->check(BillContracts::documentSource($reload($updLive13)) === ['state' => BillContracts::SOURCE_KNOWN, 'ids' => [(int)$cOwn13->id]] && BillContracts::documentSource($reload($upd13)) === null
        && BillContracts::documentSource($reload($updOwn13)) === null,
        'Д1-13: миграция записывает источник, пока связь цела и номер совпадает; неоднозначное и потерянное не угадывает (повтор ничего не меняет)');
    // A basis typed by hand: the document has and had no contracts.
    $manual = new ShopDocument();
    $manual->type = ShopDocument::TYPE_UPD;
    $manual->status = ShopDocument::STATUS_ISSUED;
    $manual->cms_company_id = $company->id;
    $manual->currency_code = 'RUB';
    $manual->seller_contractor_id = $seller ? $seller->id : null;
    $manual->buyer_contractor_id = $buyer->id;
    $manual->document_data = ['upd' => ['base_document_name' => 'Договор', 'base_document_number' => 'РУЧНОЙ-13', 'base_document_date' => '2026-01-15']];
    $stand->check($manual->save() && BillContracts::documentSource($reload($manual)) === ['state' => BillContracts::SOURCE_MANUAL, 'ids' => []], 'Д1-13: основание, введённое вручную, — источников-договоров нет, и это записано ('.$json($manual->errors).')');
    [$data, $hidden] = $forUser($reload($manual), $stand->worker);
    $stand->check(!$hidden && $data['upd']['base_document_number'] === 'РУЧНОЙ-13', 'Д1-13: ручное основание остаётся видимым');
    // A new document whose form did not send the basis (it is hidden from its employee): taken from the bill.
    $sNew13 = $deal('Услуга для нового документа Д1-13', $c13);
    $billNew13 = $issue([$sNew13], [$row('Строка', $sNew13)]);
    $prefilled = ShopDocument::createFromBill(ShopBill::findOne((int)$billNew13->id), ShopDocument::TYPE_UPD);
    $stand->check($forUser($prefilled, $stand->worker)[1] && mb_strpos($json($forUser($prefilled, $stand->worker)[0]), 'БК-13-ЧУЖОЙ') === false,
        'Д1-13: новый документ из счёта (ещё не сохранён) — сотруднику без доступа к договору основание не называется');
    $blind = (array)$prefilled->document_data;
    unset($blind['upd']['base_document_name'], $blind['upd']['base_document_number'], $blind['upd']['base_document_date'], $blind['waybill']['base_document']);
    $prefilled->document_data = $blind;
    $prefilled->status = ShopDocument::STATUS_ISSUED;
    $stand->check($prefilled->save() && $reload($prefilled)->document_data['upd']['base_document_number'] === 'БК-13-ЧУЖОЙ'
        && $reload($prefilled)->document_data['waybill']['base_document'] === 'Договор №БК-13-ЧУЖОЙ от 01.10.2026'
        && BillContracts::documentSource($reload($prefilled)) === ['state' => BillContracts::SOURCE_KNOWN, 'ids' => [(int)$c13->id]],
        'Д1-13: новый документ, форма которого основание не прислала, получает основание счёта и его источник ('.$json($prefilled->errors).')');

    // ---------------------------------------------------------------- Д1-13, п. 2: смена клиента сохранённого документа
    $c132 = $signed($contract('БК-13-КЛИЕНТ', ['contract_date' => '2026-10-05']));
    $s132 = $deal('Услуга для смены клиента', $c132);
    $bill132 = $issue([$s132], [$row('Строка', $s132)]);
    foreach ([ShopDocument::TYPE_UPD => 'УПД', ShopDocument::TYPE_ACT => 'акт', ShopDocument::TYPE_WAYBILL => 'накладная'] as $docType => $docName) {
        $moved = $reload($document($bill132, $docType));
        $moved->cms_company_id = $otherClient->id;
        $moved->buyer_contractor_id = $otherBuyer->id;
        $saved = $moved->save();
        $after = $reload($moved);
        $stand->check(!$saved && in_array(ShopDocument::BILL_CLIENT_ERROR, $moved->getErrors('cms_company_id'), true) && mb_strpos($json($moved->errors), (string)$company->name) === false
            && mb_strpos($json($moved->errors), 'БК-13-КЛИЕНТ') === false && (int)$after->cms_company_id === (int)$company->id && count($after->bills) === 1,
            'Д1-13: '.$docName.' со связанным счётом другому клиенту не переносится — отказ без названия счёта и договора, документ прежний');
    }
    // A document without links may be moved; the stored contract basis does not survive.
    $free = new ShopDocument();
    $free->type = ShopDocument::TYPE_UPD;
    $free->status = ShopDocument::STATUS_ISSUED;
    $free->cms_company_id = $company->id;
    $free->currency_code = 'RUB';
    $free->seller_contractor_id = $seller ? $seller->id : null;
    $free->buyer_contractor_id = $buyer->id;
    $free->deals = [(int)$s132->id];
    $free->document_data = ['upd' => ['base_document_name' => 'Договор', 'base_document_number' => 'БК-13-КЛИЕНТ', 'base_document_date' => '2026-10-05'],
        'waybill' => ['base_document' => 'Договор №БК-13-КЛИЕНТ от 05.10.2026']];
    $stand->check($free->save() && BillContracts::documentSource($reload($free)) === ['state' => BillContracts::SOURCE_KNOWN, 'ids' => [(int)$c132->id]], 'заготовка: документ без счетов с основанием — договором своей услуги ('.$json($free->errors).')');
    $moved = $reload($free);
    $moved->cms_company_id = $otherClient->id;
    $moved->buyer_contractor_id = $otherBuyer->id;
    $saved = $moved->save();
    $after = $reload($free);
    $stand->check($saved && (int)$after->cms_company_id === (int)$otherClient->id && mb_strpos($json($after->document_data), 'БК-13-КЛИЕНТ') === false
        && BillContracts::documentSource($after) === ['state' => BillContracts::SOURCE_MANUAL, 'ids' => []], 'Д1-13: документ без счетов переносится, записанное основание-договор прежнего клиента очищено ('.$json($moved->errors).')');
    $xmlMoved = mb_convert_encoding((new FnsUpdXmlGenerator($after))->generate(), 'UTF-8', 'Windows-1251');
    $stand->check(mb_strpos($updPrint($after), 'БК-13-КЛИЕНТ') === false && mb_strpos($act($after), 'БК-13-КЛИЕНТ') === false && mb_strpos($xmlMoved, 'БК-13-КЛИЕНТ') === false
        && $after->contractBasisText() === '', 'Д1-13: печать УПД, акта и XML перенесённого документа договор прежнего клиента не называют');
    // The older mixed link (Б6) with a stored basis, not cleared beforehand: saved as before, nothing is repaired.
    $mixed13 = $reload($document($bill132, ShopDocument::TYPE_UPD));
    $db->createCommand()->update('shop_document', ['cms_company_id' => $otherClient->id], ['id' => $mixed13->id])->execute();
    $mixed13 = $reload($mixed13);
    $mixed13->comment_after = 'правка документа со старой смешанной связью и записанным основанием';
    $stand->check($mixed13->save() && count($reload($mixed13)->bills) === 1, 'Д1-13: прежняя смешанная связь не чинится и сохранению без смены клиента не мешает ('.$json($mixed13->errors).')');
    [$data, $hidden] = $forUser($reload($mixed13), $stand->worker);
    $stand->check($hidden && mb_strpos($json($data), 'БК-13-КЛИЕНТ') === false, 'Д1-13: у такого документа номер договора другой компании сотруднику без доступа не отдаётся');

    // ---------------------------------------------------------------- Д1-14, п. 2: договор без номера
    $cNoNumber = $signed($contract('', ['contract_date' => '2026-11-03']));
    $sNoNumber = $deal('Услуга по договору без номера', $cNoNumber);
    $billNoNumber = $issue([$sNoNumber], [$row('Строка', $sNoNumber)]);
    $stand->check(BillContracts::recorded($billNoNumber)['rows'][0]['id'] === (int)$cNoNumber->id && BillContracts::recorded($billNoNumber)['rows'][0]['number'] === '',
        'заготовка: счёт по договору без номера — в записи основания id договора, номера нет');
    $updNoNumber = $document($billNoNumber, ShopDocument::TYPE_UPD);
    $stand->check($updNoNumber->document_data['upd']['base_document_number'] === '' && $updNoNumber->document_data['upd']['base_document_date'] === '2026-11-03'
        && $updNoNumber->document_data['waybill']['base_document'] === 'Договор от 03.11.2026', 'заготовка: в УПД — дата договора без номера, в накладной «Договор от …»');
    $stand->check(BillContracts::documentSource($updNoNumber) === ['state' => BillContracts::SOURCE_KNOWN, 'ids' => [(int)$cNoNumber->id]],
        'Д1-14: источник УПД по договору без номера перенесён из основания счёта по id');
    [$data, $hidden] = $forUser($updNoNumber, $stand->worker);
    $stand->check($hidden && mb_strpos($json($data), '2026-11-03') === false && mb_strpos($json($data), '03.11.2026') === false && mb_strpos($json($data), BillContracts::SOURCE_KEY) === false,
        'Д1-14: дата договора без номера сотруднику без доступа не отдаётся (УПД и строка накладной)');
    [$data, $hidden] = $forUser($updNoNumber, $stand->admin);
    $stand->check(!$hidden && $data['upd']['base_document_date'] === '2026-11-03', 'Д1-14: администратору дата отдаётся');
    $stand->check(mb_strpos($updPrint($updNoNumber), 'от 03.11.2026') !== false, 'Д1-14: печать УПД дату договора сохраняет');
    $cNoNumberOwn = $signed($contract('', ['contract_date' => '2026-11-04', 'worker_id' => $stand->worker->id]));
    $sNoNumberOwn = $deal('Услуга по своему договору без номера', $cNoNumberOwn);
    $updNoNumberOwn = $document($issue([$sNoNumberOwn], [$row('Строка', $sNoNumberOwn)]), ShopDocument::TYPE_UPD);
    [$data, $hidden] = $forUser($updNoNumberOwn, $stand->worker);
    $stand->check(!$hidden && $data['upd']['base_document_date'] === '2026-11-04', 'Д1-14: сотруднику с доступом к договору без номера дата отдаётся');
    // Several contracts, one of them without a number.
    $sMixA = $deal('Услуга: договор без номера', $cNoNumber);
    $sMixB = $deal('Услуга: свой договор с номером', $cOwn13);
    $updMix = $document($issue([$sMixA, $sMixB], [$row('Строка 1', $sMixA), $row('Строка 2', $sMixB)]), ShopDocument::TYPE_UPD);
    $ids = BillContracts::documentSource($updMix)['ids'];
    sort($ids);
    $expected = [(int)$cNoNumber->id, (int)$cOwn13->id];
    sort($expected);
    [$data, $hidden] = $forUser($updMix, $stand->worker);
    $stand->check($ids === $expected && $hidden && mb_strpos($json($data), '2026-11-03') === false && mb_strpos($json($data), 'БК-13-СВОЙ') === false,
        'Д1-14: перечень из договора с номером и договора без номера — источники оба, сотруднику, который видит не все, не называется ни один');
    // Neither a number nor a date: nothing of the contract is stored, nothing is hidden.
    $cBare = $signed($contract('', ['contract_date' => null]));
    $sBare = $deal('Услуга по договору без номера и даты', $cBare);
    $updBare = $document($issue([$sBare], [$row('Строка', $sBare)]), ShopDocument::TYPE_UPD);
    [$data, $hidden] = $forUser($updBare, $stand->worker);
    $stand->check($updBare->document_data['upd']['base_document_number'] === '' && $updBare->document_data['upd']['base_document_date'] === '' && !$hidden
        && mb_strpos($json($data), BillContracts::SOURCE_KEY) === false, 'Д1-14: договор без номера и даты — в документе нет его реквизитов, скрывать нечего, id не отдаётся');
    // A date typed by hand stays a manual basis.
    $manualDate = new ShopDocument();
    $manualDate->type = ShopDocument::TYPE_UPD;
    $manualDate->status = ShopDocument::STATUS_ISSUED;
    $manualDate->cms_company_id = $company->id;
    $manualDate->currency_code = 'RUB';
    $manualDate->seller_contractor_id = $seller ? $seller->id : null;
    $manualDate->buyer_contractor_id = $buyer->id;
    $manualDate->document_data = ['upd' => ['base_document_name' => 'Договор', 'base_document_number' => '', 'base_document_date' => '2026-02-20']];
    $stand->check($manualDate->save() && BillContracts::documentSource($reload($manualDate)) === ['state' => BillContracts::SOURCE_MANUAL, 'ids' => []]
        && !$forUser($reload($manualDate), $stand->worker)[1], 'Д1-14: дата основания, введённая вручную (договоров у документа нет), остаётся видимой ('.$json($manualDate->errors).')');
    // Documents written by step Д1-13: an empty list without a state is not «введено вручную».
    $toStep13 = static function (ShopDocument $doc, ?array $source) use ($db) {
        $data = (array)ShopDocument::findOne((int)$doc->id)->document_data;
        unset($data[BillContracts::SOURCE_KEY]);
        if ($source !== null) {
            $data[BillContracts::SOURCE_KEY] = $source;
        }
        $db->createCommand()->update('shop_document', ['document_data' => json_encode($data, JSON_UNESCAPED_UNICODE)], ['id' => $doc->id])->execute();
    };
    $toStep13($updNoNumber, ['ids' => []]);
    $step13 = $reload($updNoNumber);
    [$data, $hidden] = $forUser($step13, $stand->worker);
    $stand->check(BillContracts::documentSource($step13) === null && $hidden && mb_strpos($json($data), '2026-11-03') === false,
        'Д1-14: документ шага Д1-13 с пустым перечнем источников при основании-договоре — источник неизвестен, а не «ручной ввод»: дата скрыта');
    $sLost = $deal('Услуга, которую потом переведут', $cNoNumber);
    $billLost = $issue([$sLost], [$row('Строка', $sLost)]);
    $updLost = $document($billLost, ShopDocument::TYPE_UPD);
    $unlink($sLost, $billLost);
    $toStep13($updLost, ['ids' => []]);
    $bareOld = $document($issue([$sF], [$row('Строка без договора-основания')]), ShopDocument::TYPE_ACT);
    $db->createCommand()->update('shop_document', ['document_data' => json_encode(['upd' => ['base_document_name' => 'Счет', 'base_document_number' => '1', 'base_document_date' => '2026-01-01']])], ['id' => $bareOld->id])->execute();
    require_once Yii::getAlias('@skeeks/cms/shop/migrations/m261211_180000__update_shop_document__basis_source_state.php');
    $stateMigration = new m261211_180000__update_shop_document__basis_source_state(['db' => $db, 'compact' => true]);
    $stateMigration->safeUp();
    $stateMigration->safeUp();
    $rawState = static fn(ShopDocument $doc) => \yii\helpers\ArrayHelper::getValue((array)ShopDocument::findOne((int)$doc->id)->document_data, [BillContracts::SOURCE_KEY, 'state']);
    $stand->check(BillContracts::documentSource($reload($updNoNumber)) === ['state' => BillContracts::SOURCE_KNOWN, 'ids' => [(int)$cNoNumber->id]]
        && $rawState($updLost) === BillContracts::SOURCE_UNKNOWN && BillContracts::documentSource($reload($updLost)) === null
        && $rawState($bareOld) === BillContracts::SOURCE_MANUAL,
        'Д1-14: миграция — источник установлен по основанию счёта (договор без номера — по дате), потерянная связь — «источник неизвестен», без основания-договора — «договоров нет» (повтор ничего не меняет)');
    [$data, $hidden] = $forUser($reload($updLost), $stand->worker);
    $stand->check($hidden && mb_strpos($json($data), '2026-11-03') === false && !$forUser($reload($updLost), $stand->admin)[1],
        'Д1-14: «источник неизвестен» — дата основания отдаётся только администратору');
    $edited = $reload($updLost);
    $edited->comment_after = 'правка документа с неизвестным источником';
    $stand->check($edited->save() && $rawState($updLost) === BillContracts::SOURCE_UNKNOWN, 'Д1-14: правка такого документа состояние «источник неизвестен» сохраняет ('.$json($edited->errors).')');

    // Четвёртая проверка: документ шага Д1-13 с двумя строками основания и одним id (неполное совпадение по
    // номеру: второй договор без номера). Прежний перечень принимается только подтверждённым по каждой строке.
    $mixedBill = static fn(string $suffix) => $issue([$a = $deal('Смешанный: без номера '.$suffix, $cNoNumber), $b = $deal('Смешанный: свой '.$suffix, $cOwn13)], [$row('Строка 1', $a), $row('Строка 2', $b)]);
    $billKeep = $mixedBill('связи целы');
    $mixKeep = $document($billKeep, ShopDocument::TYPE_UPD);
    $billLostMix = $mixedBill('связи утрачены');
    $mixLost = $document($billLostMix, ShopDocument::TYPE_UPD);
    $stand->check(count($mixKeep->document_data['upd']['base_documents']) === 2 && count(BillContracts::documentSource($mixKeep)['ids']) === 2, 'заготовка: УПД по двум договорам — две строки основания, два источника');
    $db->createCommand()->update('cms_deal', ['cms_contract_id' => null], ['id' => array_map(static fn($one) => (int)$one->id, ShopBill::findOne((int)$billLostMix->id)->deals)])->execute();
    BillContracts::refresh(ShopBill::findOne((int)$billLostMix->id));
    foreach ([$mixKeep, $mixLost] as $doc) {
        $toStep13($doc, ['ids' => [(int)$cOwn13->id]]);
    }
    $stand->check($sees($cOwn13) && !$sees($cNoNumber), 'заготовка: сотруднику доступен только один из двух договоров — тот, чей id сохранил шаг Д1-13');
    $stateMigration->safeUp();
    $stateMigration->safeUp();
    $ids = BillContracts::documentSource($reload($mixKeep))['ids'] ?? [];
    sort($ids);
    $stand->check($rawState($mixKeep) === BillContracts::SOURCE_KNOWN && $ids === $expected,
        'четвёртая проверка: две строки и один старый id, связи целы — миграция записывает полный набор источников');
    $stand->check($rawState($mixLost) === BillContracts::SOURCE_UNKNOWN && BillContracts::documentSource($reload($mixLost)) === null,
        'четвёртая проверка: две строки и один старый id, связи утрачены — «источник неизвестен», а не «известны» по неполному перечню');
    foreach (['связи целы' => $mixKeep, 'связи утрачены' => $mixLost] as $what => $doc) {
        [$data, $hidden] = $forUser($reload($doc), $stand->worker);
        $stand->check($hidden && mb_strpos($json($data), '2026-11-03') === false && mb_strpos($json($data), 'БК-13-СВОЙ') === false && ($data['upd']['base_documents'] ?? []) === [],
            'четвёртая проверка ('.$what.'): сотруднику, которому доступен только один из двух договоров, не отдаётся ни одна строка основания');
        $stand->check(!$forUser($reload($doc), $stand->admin)[1], 'четвёртая проверка ('.$what.'): администратору основание отдаётся');
    }
    // Записи, уже помеченные «известны» первой редакцией миграции: повторяемая перепроверка.
    foreach ([$mixKeep, $mixLost] as $doc) {
        $toStep13($doc, BillContracts::sourceValue(BillContracts::SOURCE_KNOWN, [(int)$cOwn13->id]));
    }
    [$data, $hidden] = $forUser($reload($mixKeep), $stand->worker);
    $stand->check(!$hidden && mb_strpos($json($data), '2026-11-03') !== false, 'заготовка (проверка не пустая): после первой редакции миграции сотрудник получал дату второго договора');
    require_once Yii::getAlias('@skeeks/cms/shop/migrations/m261211_210000__update_shop_document__basis_source_verify.php');
    $verifyMigration = new m261211_210000__update_shop_document__basis_source_verify(['db' => $db, 'compact' => true]);
    $verifyMigration->safeUp();
    $verifyMigration->safeUp();
    $ids = BillContracts::documentSource($reload($mixKeep))['ids'] ?? [];
    sort($ids);
    $stand->check($ids === $expected && $rawState($mixLost) === BillContracts::SOURCE_UNKNOWN && $forUser($reload($mixKeep), $stand->worker)[1] && $forUser($reload($mixLost), $stand->worker)[1]
        && BillContracts::documentSource($reload($updNoNumber)) === ['state' => BillContracts::SOURCE_KNOWN, 'ids' => [(int)$cNoNumber->id]]
        && BillContracts::documentSource($reload($updLive13)) === ['state' => BillContracts::SOURCE_KNOWN, 'ids' => [(int)$cOwn13->id]],
        'четвёртая проверка: перепроверка уже помеченных — перечень дополнен по целым связям, по утраченным «источник неизвестен», верные записи не тронуты (повтор ничего не меняет)');

    // ---------------------------------------------------------------- Д1-14, п. 1: журнал изменений документа
    $logsOf = static fn($model): array => \skeeks\cms\models\CmsLog::find()->andWhere(['model_code' => $model->skeeksModelCode, 'model_id' => (int)$model->id])->orderBy(['id' => SORT_ASC])->all();
    $logText = static fn(array $logs): string => json_encode(array_map(static fn($log) => [$log->log_type, $log->data, $log->comment, $log->model_as_text, $log->sub_model_as_text], $logs), JSON_UNESCAPED_UNICODE);
    $cLog = $signed($contract('БК-14-ЖУРНАЛ', ['contract_date' => '2026-11-11']));
    $sLog = $deal('Услуга для журнала', $cLog);
    $billLog = $issue([$sLog], [$row('Строка', $sLog)]);
    $updLog = $document($billLog, ShopDocument::TYPE_UPD);
    $stand->check($updLog->document_data['upd']['base_document_number'] === 'БК-14-ЖУРНАЛ' && count($logsOf($updLog)) === 1, 'заготовка: УПД с договорным основанием, в журнале запись о создании');
    $editLog = $reload($updLog);
    $changedData = (array)$editLog->document_data;
    $changedData['upd']['status'] = '1';
    $editLog->document_data = $changedData;
    $editLog->comment_after = 'правка для журнала';
    $editLog->save();
    $logs = $logsOf($updLog);
    $text = $logText($logs);
    $stand->check(count($logs) === 2 && mb_strpos($text, 'БК-14-ЖУРНАЛ') === false && mb_strpos($text, '2026-11-11') === false && mb_strpos($text, '11.11.2026') === false
        && mb_strpos($text, BillContracts::SOURCE_KEY) === false, 'Д1-14: записи журнала УПД (создание и изменение) не хранят номер, дату основания и служебные источники');
    $update = $logs[1]->data;
    $stand->check(isset($update['comment_after']) && $update['comment_after']['value'] === 'правка для журнала' && isset($update['document_data'])
        && \yii\helpers\ArrayHelper::getValue($update, 'document_data.value.upd.status') === '1' && \yii\helpers\ArrayHelper::getValue($update, 'document_data.old_value.upd.status') === '2'
        && \yii\helpers\ArrayHelper::getValue($update, 'document_data.value.upd.base_document_name') === 'Договор' && !isset($update['document_basis']),
        'Д1-14: остальные поля документа журналируются как прежде — прежнее и новое значение, вид основания на месте');
    $stand->check(isset($logs[0]->data['document_data']) && \yii\helpers\ArrayHelper::getValue($logs[0]->data, 'document_data.value.upd.consignee') !== null
        && isset($logs[0]->data['amount']), 'Д1-14: запись о создании хранит остальные данные документа');
    // A change of the basis itself is told as a fact.
    $editLog = $reload($updLog);
    $changedData = (array)$editLog->document_data;
    $changedData['upd']['base_document_number'] = 'БК-14-ДРУГОЙ';
    $editLog->document_data = $changedData;
    $editLog->save();
    $logs = $logsOf($updLog);
    $last = end($logs);
    $stand->check(count($logs) === 3 && isset($last->data['document_basis']) && $last->data['document_basis']['as_text'] === 'изменено' && !isset($last->data['document_data'])
        && mb_strpos($logText($logs), 'БК-14') === false, 'Д1-14: изменение основания-договора отмечено фактом «изменено» без прежнего и нового номера');
    $same = $reload($updLog);
    $same->description = (string)$same->description;
    $same->save();
    $keys = array_merge(...array_map(static fn($log) => array_keys((array)$log->data), array_slice($logsOf($updLog), 3) ?: [new \skeeks\cms\models\CmsLog()]));
    $stand->check(!in_array('document_data', $keys, true) && !in_array('document_basis', $keys, true), 'Д1-14: сохранение без изменений данных документа записи о них в журнал не добавляет');
    // Accumulated entries: the migration takes the basis out, the rest of the entry stays.
    $oldEntry = new \skeeks\cms\models\CmsLog(['log_type' => \skeeks\cms\models\CmsLog::LOG_TYPE_UPDATE, 'model_code' => $updLog->skeeksModelCode, 'model_id' => (int)$updLog->id]);
    $oldData = ['upd' => ['status' => '2', 'base_document_name' => 'Договор', 'base_document_number' => 'БК-14-СТАРАЯ-ЗАПИСЬ', 'base_document_date' => '2026-11-12',
        'base_documents' => [['name' => 'Договор', 'number' => 'БК-14-ПЕРЕЧЕНЬ', 'date' => '2026-11-13']], 'consignee' => 'Получатель'],
        'waybill' => ['base_document' => 'Договор №БК-14-СТАРАЯ-ЗАПИСЬ от 12.11.2026'], BillContracts::SOURCE_KEY => ['ids' => [(int)$cLog->id]]];
    $oldEntry->data = ['comment_after' => ['name' => 'Комментарий', 'value' => 'новое', 'as_text' => 'новое', 'old_value' => 'старое', 'old_as_text' => 'старое'],
        'document_data' => ['name' => 'Специфичные данные документа', 'value' => $oldData, 'as_text' => $oldData, 'old_value' => json_encode($oldData, JSON_UNESCAPED_UNICODE), 'old_as_text' => $oldData]];
    $oldEntry->save(false);
    $billEntry = new \skeeks\cms\models\CmsLog(['log_type' => \skeeks\cms\models\CmsLog::LOG_TYPE_UPDATE, 'model_code' => $billLog->skeeksModelCode, 'model_id' => (int)$billLog->id]);
    $billEntry->data = ['description' => ['name' => 'Описание', 'value' => 'Счёт упоминает document_data и БК-14-НЕ-ДОКУМЕНТ', 'as_text' => '', 'old_value' => '', 'old_as_text' => '']];
    $billEntry->save(false);
    $stand->check(mb_strpos($logText($logsOf($updLog)), 'БК-14-СТАРАЯ-ЗАПИСЬ') !== false, 'заготовка: накопленная запись журнала с основанием и источниками');
    require_once Yii::getAlias('@skeeks/cms/shop/migrations/m261211_190000__update_cms_log__document_basis.php');
    $logMigration = new m261211_190000__update_cms_log__document_basis(['db' => $db, 'compact' => true]);
    $logMigration->safeUp();
    $cleaned = \skeeks\cms\models\CmsLog::findOne((int)$oldEntry->id);
    $textAfter = $logText($logsOf($updLog));
    $stand->check(mb_strpos($textAfter, 'БК-14') === false && mb_strpos($textAfter, '2026-11-12') === false && mb_strpos($textAfter, '12.11.2026') === false
        && mb_strpos($textAfter, BillContracts::SOURCE_KEY) === false, 'Д1-14: миграция убирает из накопленных записей номер, дату, перечень, строку накладной и источники');
    $stand->check($cleaned->data['comment_after']['old_value'] === 'старое' && \yii\helpers\ArrayHelper::getValue($cleaned->data, 'document_data.value.upd.consignee') === 'Получатель'
        && \yii\helpers\ArrayHelper::getValue($cleaned->data, 'document_data.old_value.upd.status') === '2'
        && \yii\helpers\ArrayHelper::getValue($cleaned->data, 'document_data.value.upd.base_document_name') === 'Договор',
        'Д1-14: остальные поля накопленной записи на месте');
    $before = (string)$db->createCommand('SELECT data FROM cms_log WHERE id = :id', [':id' => $oldEntry->id])->queryScalar();
    $logMigration->safeUp();
    $stand->check((string)$db->createCommand('SELECT data FROM cms_log WHERE id = :id', [':id' => $oldEntry->id])->queryScalar() === $before
        && mb_strpos((string)json_encode(\skeeks\cms\models\CmsLog::findOne((int)$billEntry->id)->data, JSON_UNESCAPED_UNICODE), 'БК-14-НЕ-ДОКУМЕНТ') !== false,
        'Д1-14: повтор миграции ничего не меняет, записи других моделей не трогаются');
    // The journal of a bill: the record of the basis is a service column.
    $editBill = ShopBill::findOne((int)$billLog->id);
    $editBill->description = 'Счёт для журнала, правка';
    $editBill->deals = [$sLog->id, $sP2->id];
    $editBill->save();
    $stand->check(mb_strpos($logText($logsOf($billLog)), BillContracts::COLUMN) === false && mb_strpos($logText($logsOf($billLog)), 'БК-14-ЖУРНАЛ') === false
        && mb_strpos($logText($logsOf($billLog)), 'БК-2') === false, 'Д1-14: журнал счёта (создание, изменение, пересчёт основания) запись основания и номера договоров не хранит');

    // ---------------------------------------------------------------- Д1-14, п. 3: сверка мест
    // Поиск по счетам не читает служебную запись основания (иначе номер подбирается по символу).
    $searchable = ShopBill::findOne((int)$billLog->id);
    $stand->check(mb_strpos((string)$searchable->getAttribute('contract_basis'), 'БК-14-ЖУРНАЛ') !== false || mb_strpos((string)$searchable->getAttribute('contract_basis'), 'БК-2') !== false,
        'заготовка: запись основания счёта хранит номер договора');
    $inSearch = static fn(string $word): bool => ShopBill::find()->search($word)->andWhere([ShopBill::tableName().'.id' => (int)$billLog->id])->exists();
    $stand->check($inSearch('Счёт для журнала') && !$inSearch('"number":"') && !$inSearch('БК-2') && !$inSearch('"kind":'),
        'Д1-14: поиск по счетам находит счёт по его полям и не находит по записи основания-договора');
    $stand->check((new ShopBill())->gridAutoColumnsExcluded() === [BillContracts::COLUMN], 'Д1-14: запись основания не становится автоматической колонкой списка счетов и не попадает в выгрузку');
    // Подбор номера: набранное вручную сопоставляется только с договорами, которые сотрудник видит.
    $guess = static function () use ($company, $seller, $buyer, $s13): ShopDocument {
        $doc = new ShopDocument();
        $doc->type = ShopDocument::TYPE_UPD;
        $doc->status = ShopDocument::STATUS_ISSUED;
        $doc->cms_company_id = $company->id;
        $doc->currency_code = 'RUB';
        $doc->seller_contractor_id = $seller ? $seller->id : null;
        $doc->buyer_contractor_id = $buyer->id;
        $doc->deals = [(int)$s13->id];
        $doc->document_data = ['upd' => ['base_document_name' => 'Договор', 'base_document_number' => 'БК-13-ЧУЖОЙ', 'base_document_date' => '2026-10-01']];

        return $doc;
    };
    $db->createCommand()->update('cms_deal', ['cms_contract_id' => $c13->id], ['id' => $s13->id])->execute();
    $byAdmin = $guess();
    $stand->check($byAdmin->save() && BillContracts::documentSource($reload($byAdmin)) === ['state' => BillContracts::SOURCE_KNOWN, 'ids' => [(int)$c13->id]],
        'заготовка: сотрудник, который видит договор услуги, набрал его номер — источник записан ('.$json($byAdmin->errors).')');
    $stand->actAs($stand->worker);
    $byWorker = $guess();
    // The employee has no access to this client, so the save itself is refused; the sources are set before the rules run.
    $byWorker->validate();
    $stand->actAs($stand->admin);
    $typed = (array)$byWorker->document_data;
    $stand->check(($typed[BillContracts::SOURCE_KEY] ?? null) === ['state' => BillContracts::SOURCE_MANUAL, 'ids' => []] && !BillContracts::documentDataFor($byWorker, $typed, $stand->worker)[1],
        'Д1-14: сотрудник без доступа набрал номер наугад — совпадение со скрытым договором не записывается и не подтверждается (основание остаётся его ручным вводом)');

    // ---------------------------------------------------------------- Д1-16: источник основания при правке документа
    // Одно правило для создания и правки: поля основания изменились — источник пересчитывается по текущему тексту.
    $cK1 = $signed($contract('БК-16-К1', ['contract_date' => '2026-12-01', 'worker_id' => $stand->worker->id]));
    $cK2 = $signed($contract('БК-16-К2', ['contract_date' => '2026-12-02']));
    $stand->check($sees($cK1) && !$sees($cK2), 'заготовка: сотрудник видит договор К1 и не видит К2');
    $setBasis = static function (ShopDocument $doc, array $upd, ?string $waybill = null) use ($reload): ShopDocument {
        $model = $reload($doc);
        $data = (array)$model->document_data;
        $data['upd'] = $upd + (array)($data['upd'] ?? []);
        if (array_key_exists('base_documents', $upd) && $upd['base_documents'] === null) {
            unset($data['upd']['base_documents']);
        }
        if ($waybill !== null) {
            $data['waybill']['base_document'] = $waybill;
        }
        $model->document_data = $data;
        if (!$model->save()) {
            throw new RuntimeException('document edit: '.json_encode($model->errors, JSON_UNESCAPED_UNICODE));
        }

        return $reload($doc);
    };
    $known = static fn(CmsContract ...$contracts): array => ['state' => BillContracts::SOURCE_KNOWN, 'ids' => array_map(static fn($one) => (int)$one->id, $contracts)];
    $manualSource = ['state' => BillContracts::SOURCE_MANUAL, 'ids' => []];
    // «Счёт» → договор, который редактор видит.
    $sFree = $deal('Услуга без договора Д1-16', null);
    $byBill = $document($issue([$sFree], [$row('Строка', $sFree)]), ShopDocument::TYPE_UPD);
    $stand->check($byBill->document_data['upd']['base_document_name'] === 'Счет' && BillContracts::documentSource($byBill) === $manualSource,
        'заготовка: УПД создан, когда договора не было, — основание «Счёт», источников нет');
    $edited = $setBasis($byBill, ['base_document_name' => 'Договор', 'base_document_number' => 'БК-16-К2', 'base_document_date' => '2026-12-02'], 'Договор №БК-16-К2 от 02.12.2026');
    $stand->check(BillContracts::documentSource($edited) === $known($cK2), 'Д1-16: основание «Счёт» исправлено на договор клиента — источник пересчитан: известен договор К2');
    [$data, $hidden] = $forUser($edited, $stand->worker);
    $stand->check($hidden && mb_strpos($json($data), 'БК-16-К2') === false && mb_strpos($json($data), '2026-12-02') === false && mb_strpos($json($data), '02.12.2026') === false,
        'Д1-16: сотруднику, который договора К2 не видит, вписанные при правке номер и дата не отдаются (УПД и накладная)');
    $stand->check(!$forUser($edited, $stand->admin)[1] && mb_strpos($updPrint($edited), 'Договор №БК-16-К2 от 02.12.2026') !== false, 'Д1-16: администратору основание отдаётся, печать его печатает');
    // Правка других полей источник не трогает.
    $other = $reload($edited);
    $other->comment_after = 'правка без основания';
    $otherData = (array)$other->document_data;
    $otherData['upd']['status'] = '1';
    $other->document_data = $otherData;
    $stand->check($other->save() && BillContracts::documentSource($reload($edited)) === $known($cK2), 'Д1-16: правка других полей документа источник не меняет ('.$json($other->errors).')');
    // known [K1] → исправлено на K2.
    $sK1 = $deal('Услуга по К1', $cK1);
    $docK1 = $document($issue([$sK1], [$row('Строка', $sK1)]), ShopDocument::TYPE_UPD);
    $stand->check(BillContracts::documentSource($docK1) === $known($cK1) && !$forUser($docK1, $stand->worker)[1], 'заготовка: УПД по договору К1, сотрудник его основание видит');
    $swapped = $setBasis($docK1, ['base_document_number' => 'БК-16-К2', 'base_document_date' => '2026-12-02'], 'Договор №БК-16-К2 от 02.12.2026');
    [$data, $hidden] = $forUser($swapped, $stand->worker);
    $stand->check(BillContracts::documentSource($swapped) === $known($cK2) && $hidden && mb_strpos($json($data), 'БК-16-К2') === false,
        'Д1-16: основание К1 исправлено на К2 — прежний источник ушёл, сотрудник, видящий К1, номер К2 не получает');
    $back = $setBasis($swapped, ['base_document_number' => 'БК-16-К1', 'base_document_date' => '2026-12-01'], 'Договор №БК-16-К1 от 01.12.2026');
    $stand->check(BillContracts::documentSource($back) === $known($cK1) && !$forUser($back, $stand->worker)[1], 'Д1-16: исправлено обратно на К1 — источник К1, сотруднику основание видно');
    // Основание заменено на недоговорное.
    $toBill = $setBasis($back, ['base_document_name' => 'Счет', 'base_document_number' => '777', 'base_document_date' => '2026-12-03'], 'Оплата по счёту');
    $stand->check(BillContracts::documentSource($toBill) === $manualSource && !$forUser($toBill, $stand->worker)[1], 'Д1-16: основание заменено на «Счёт» — источников нет');
    // Перечень из двух договоров, набранный при правке.
    $listed = $setBasis($toBill, ['base_documents' => [['name' => 'Договор', 'number' => 'БК-16-К1', 'date' => '2026-12-01'], ['name' => 'Договор', 'number' => 'БК-16-К2', 'date' => '2026-12-02']]]);
    $ids = BillContracts::documentSource($listed)['ids'] ?? [];
    sort($ids);
    $both = [(int)$cK1->id, (int)$cK2->id];
    sort($both);
    [$data, $hidden] = $forUser($listed, $stand->worker);
    $stand->check($ids === $both && $hidden && mb_strpos($json($data), 'БК-16-К') === false, 'Д1-16: при правке вписан перечень из двух договоров — источники оба, видящему один не называется ни один');
    // С5: редактор вписал номер договора, которого не видит, — система не подтверждает.
    $ownDoc = $document($issue([$sK1], [$row('Строка для подбора', $sK1)]), ShopDocument::TYPE_UPD);
    $stand->actAs($stand->worker);
    $guessed = $reload($ownDoc);
    $guessData = (array)$guessed->document_data;
    $guessData['upd'] = ['base_document_number' => 'БК-16-К2', 'base_document_date' => '2026-12-02'] + $guessData['upd'];
    $guessData['waybill']['base_document'] = 'Договор №БК-16-К2 от 02.12.2026';
    $guessed->document_data = $guessData;
    $guessed->validate();
    $stand->actAs($stand->admin);
    $typed = (array)$guessed->document_data;
    $stand->check(($typed[BillContracts::SOURCE_KEY] ?? null) === $manualSource && !BillContracts::documentDataFor($guessed, $typed, $stand->worker)[1],
        'Д1-16 (С5): редактор без доступа к К2 вписал его номер — совпадение не записывается и не подтверждается, основание остаётся его ручным текстом');
    $stand->actAs($stand->worker);
    $visibleEdit = $reload($ownDoc);
    $visibleData = (array)$visibleEdit->document_data;
    $visibleData['upd'] = ['base_document_date' => '2026-12-01', 'base_document_number' => 'БК-16-К1', 'base_document' => 'уточнение'] + $visibleData['upd'];
    $visibleEdit->document_data = $visibleData;
    $visibleEdit->validate();
    $stand->actAs($stand->admin);
    $stand->check(((array)$visibleEdit->document_data)[BillContracts::SOURCE_KEY] === $known($cK1), 'Д1-16: правка без изменения полей основания прежний источник сохраняет');
    // Форма со скрытым основанием (поля не присланы) основание и источник не стирает и не меняет.
    $hiddenForm = $reload($edited);
    $posted = (array)$hiddenForm->document_data;
    unset($posted['upd']['base_document_name'], $posted['upd']['base_document_number'], $posted['upd']['base_document_date'], $posted['waybill']['base_document'], $posted[BillContracts::SOURCE_KEY]);
    $hiddenForm->document_data = $posted;
    $hiddenForm->comment_after = 'форма без полей основания';
    $stand->check($hiddenForm->save() && $reload($edited)->document_data['upd']['base_document_number'] === 'БК-16-К2'
        && $reload($edited)->document_data['waybill']['base_document'] === 'Договор №БК-16-К2 от 02.12.2026' && BillContracts::documentSource($reload($edited)) === $known($cK2),
        'Д1-16: форма со скрытым основанием основание и источник не стирает и не меняет ('.$json($hiddenForm->errors).')');
    // Неизвестный источник без правки основания остаётся неизвестным; с правкой — пересчитывается.
    $stand->check($rawState($updLost) === BillContracts::SOURCE_UNKNOWN, 'заготовка: документ с неизвестным источником');
    $relinked = $setBasis($updLost, ['base_document_name' => 'Договор', 'base_document_number' => 'БК-16-К1', 'base_document_date' => '2026-12-01'], 'Договор №БК-16-К1 от 01.12.2026');
    $stand->check(BillContracts::documentSource($relinked) === $known($cK1), 'Д1-16: у документа с неизвестным источником основание исправили на договор клиента — источник установлен по тексту');
    // Уже сохранённые документы: основание-договор вписано правкой при источнике «договоров нет».
    $oldEdit = $document($issue([$sFree], [$row('Строка прежней правки', $sFree)]), ShopDocument::TYPE_UPD);
    $oldTyped = $document($issue([$sFree], [$row('Строка ручного текста', $sFree)]), ShopDocument::TYPE_UPD);
    foreach ([[$oldEdit, 'БК-16-К2', '2026-12-02'], [$oldTyped, 'ДРУГОЙ-РУЧНОЙ-16', '2026-12-09']] as [$doc, $number, $dateValue]) {
        $raw = (array)ShopDocument::findOne((int)$doc->id)->document_data;
        $raw['upd'] = ['base_document_name' => 'Договор', 'base_document_number' => $number, 'base_document_date' => $dateValue] + $raw['upd'];
        $raw[BillContracts::SOURCE_KEY] = $manualSource;
        $db->createCommand()->update('shop_document', ['document_data' => json_encode($raw, JSON_UNESCAPED_UNICODE)], ['id' => $doc->id])->execute();
    }
    $stand->check(!$forUser($reload($oldEdit), $stand->worker)[1], 'заготовка (проверка не пустая): до миграции номер договора К2, вписанный прежней правкой, сотрудник получает');
    require_once Yii::getAlias('@skeeks/cms/shop/migrations/m261211_220000__update_shop_document__basis_source_edited.php');
    $editedMigration = new m261211_220000__update_shop_document__basis_source_edited(['db' => $db, 'compact' => true]);
    $editedMigration->safeUp();
    $editedMigration->safeUp();
    $stand->check(BillContracts::documentSource($reload($oldEdit)) === $known($cK2) && $forUser($reload($oldEdit), $stand->worker)[1]
        && BillContracts::documentSource($reload($oldTyped)) === $manualSource && !$forUser($reload($oldTyped), $stand->worker)[1]
        && BillContracts::documentSource($reload($manual)) === $manualSource,
        'Д1-16: миграция — основание, совпавшее с договором клиента, получает источник; ручной текст остаётся ручным (повтор ничего не меняет)');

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
