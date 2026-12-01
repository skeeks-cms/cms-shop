<?php
/**
 * Блок «Оплата» в карточке счёта (П4б): оплачено, остаток, платежи с суммами,
 * зачёт аванса и распределение счёта по услугам. Подключает карточка счёта
 * skeeks/cms (admin-cms-bill/view).
 *
 * @var $this yii\web\View
 * @var $bill \skeeks\cms\shop\models\ShopBill
 * @var $advanceAction \skeeks\cms\backend\actions\BackendModelAction|null
 * @var $itemDealsAction \skeeks\cms\backend\actions\BackendModelAction|null
 * @var $payerAction \skeeks\cms\backend\actions\BackendModelAction|null «Сделать плательщиком счёта»
 */

use skeeks\cms\backend\widgets\BackendEntityLink;
use skeeks\cms\shop\payment\AllocationCardBlocks;
use skeeks\cms\shop\payment\PayerCheck;
use skeeks\cms\shop\payment\PaymentAllocator;

$payerAction = $payerAction ?? null;
use yii\helpers\Html;

if (!PaymentAllocator::isReady() || !AllocationCardBlocks::canSeeMoney($bill->cms_company_id, $bill->cms_user_id)) {
    return;
}

$allocator = new PaymentAllocator();
$formatter = Yii::$app->formatter;
$money = static function ($value) use ($formatter, $bill) {
    return $formatter->asDecimal((float)$value, 2).' '.Html::encode($bill->currency_code);
};
$rows = PaymentAllocator::billRows($bill);
$paid = $bill->paidTotal;
$remaining = $bill->remainingAmount;
$state = $bill->closed_at ? 'Отменён' : ($bill->paid_at ? 'Оплачен' : ($bill->isPartiallyPaid ? 'Оплачен частично' : 'Не оплачен'));
$advance = 0;
if ($remaining > 0) {
    $balance = $allocator->balance($bill->cms_company_id, $bill->cms_company_id ? null : $bill->cms_user_id);
    $advance = $balance[(string)$bill->currency_code]['advance'] ?? 0;
}
$deals = $bill->deals;
$shares = count($deals) > 1 ? PaymentAllocator::dealShares($bill) : [];
$items = $bill->billItems;
$sourceLabels = [
    PaymentAllocator::SOURCE_AUTO    => 'автоматически',
    PaymentAllocator::SOURCE_MANUAL  => 'вручную',
    PaymentAllocator::SOURCE_GATEWAY => 'онлайн-оплата',
    PaymentAllocator::SOURCE_ADVANCE => 'зачёт аванса',
    PaymentAllocator::SOURCE_API     => 'через API',
];

$this->registerCss(<<<CSS
.sx-bill-pay-summary { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; margin-bottom: 12px; }
.sx-bill-pay-summary .sx-surface { padding: 12px 14px; }
.sx-bill-pay-label { font-size: 0.85em; color: var(--sx-color-text-muted, #777); }
.sx-bill-pay-value { font-size: 1.15em; font-weight: 600; }
.sx-bill-pay-value.is-warning { color: var(--sx-color-warning, #b26a00); }
.sx-bill-pay-table { width: 100%; border-collapse: collapse; }
.sx-bill-pay-table th, .sx-bill-pay-table td { padding: 7px 10px; border-bottom: 1px solid var(--sx-color-border); text-align: left; }
.sx-bill-pay-table .is-num { text-align: right; white-space: nowrap; }
.sx-bill-pay-note { color: var(--sx-color-text-muted, #777); font-size: 0.9em; }
.sx-bill-pay-actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-top: 12px; }
.sx-bill-pay-wrap { overflow-x: auto; }
.sx-bill-payer-warning { padding: 12px 14px; margin-bottom: 12px; border-left: 3px solid var(--sx-color-warning, #e0a800); }
CSS
);
?>
<div class="sx-bill-section sx-bill-payment">
    <h3 class="sx-bill-section-title">Оплата</h3>
    <div class="sx-bill-pay-summary">
        <div class="sx-surface"><div class="sx-bill-pay-label">Статус</div><div class="sx-bill-pay-value <?= $bill->isPartiallyPaid ? 'is-warning' : ''; ?>"><?= Html::encode($state); ?></div></div>
        <div class="sx-surface"><div class="sx-bill-pay-label">Оплачено</div><div class="sx-bill-pay-value"><?= $money(min($paid, (float)$bill->amount)); ?> из <?= $money($bill->amount); ?></div></div>
        <?php if (!$bill->paid_at && !$bill->closed_at) : ?>
            <div class="sx-surface"><div class="sx-bill-pay-label">Осталось оплатить</div><div class="sx-bill-pay-value"><?= $money($remaining); ?></div></div>
        <?php endif; ?>
    </div>

    <?php foreach (PayerCheck::billMismatches($bill) as $payerMismatch) : ?>
        <div class="sx-surface sx-bill-payer-warning">
            <b>Плательщик не совпадает с оплатой.</b>
            Счёт выставлен на <?= Html::encode(PayerCheck::contractorName($payerMismatch['billPayer'])); ?>,
            а платёж №<?= (int)$payerMismatch['payment']->id; ?> пришёл от <?= Html::encode(PayerCheck::contractorName($payerMismatch['payer'])); ?>.
            <?php if ($payerMismatch['hasDocuments']) : ?>
                Документы по счёту выставлены на другое юрлицо — проверьте их у бухгалтера.
            <?php elseif ($payerAction && $payerAction->isAllow) : ?>
                <?= Html::beginForm($payerAction->url, 'post', ['data-pjax' => '0', 'style' => 'margin-top: 8px;']); ?>
                    <?= Html::hiddenInput('op_key', Yii::$app->security->generateRandomString(16)); ?>
                    <?= Html::hiddenInput('payment_id', (int)$payerMismatch['payment']->id); ?>
                    <button type="submit" class="btn btn-default">Сделать плательщиком счёта <?= Html::encode(PayerCheck::contractorName($payerMismatch['payer'])); ?></button>
                <?= Html::endForm(); ?>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>

    <?php if ($rows) : ?>
        <div class="sx-bill-pay-wrap">
            <table class="sx-bill-pay-table">
                <thead><tr><th>Платёж</th><th class="is-num">Сумма платежа</th><th class="is-num">В этот счёт</th><th>Как</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $row) : ?>
                    <tr>
                        <td><?= BackendEntityLink::widget([
                                'controllerId' => '/shop/admin-payment',
                                'modelId'      => (int)$row['payment_id'],
                                'content'      => Html::encode('№'.$row['payment_id'].' от '.$formatter->asDate((int)$row['paid_at'])),
                            ]); ?></td>
                        <td class="is-num"><?= $money($row['payment_amount']); ?></td>
                        <td class="is-num"><?= $row['amount'] === null ? '<span class="sx-bill-pay-note">весь платёж</span>' : $money($row['amount']); ?></td>
                        <td class="sx-bill-pay-note"><?= Html::encode($row['amount'] === null ? 'по старым правилам' : ($sourceLabels[$row['source']] ?? (string)$row['source'])); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else : ?>
        <div class="sx-bill-pay-note">Платежей по счёту пока нет.</div>
    <?php endif; ?>

    <?php if ($advance > 0 && $advanceAction && $advanceAction->isAllow) : ?>
        <div class="sx-bill-pay-actions">
            <?= Html::beginForm($advanceAction->url, 'post', ['data-pjax' => '0']); ?>
                <?= Html::hiddenInput('op_key', Yii::$app->security->generateRandomString(16)); ?>
                <button type="submit" class="btn btn-primary">Зачесть аванс клиента (<?= $money($advance); ?>)</button>
            <?= Html::endForm(); ?>
            <span class="sx-bill-pay-note">В счёт пойдёт не больше остатка; сначала из старых платежей.</span>
        </div>
    <?php endif; ?>

    <?php if ($shares) : ?>
        <h3 class="sx-bill-section-title" style="margin-top: 18px;">Распределение по услугам</h3>
        <?php $canEditItems = $items && $itemDealsAction && $itemDealsAction->isAllow; ?>
        <div class="sx-bill-pay-wrap">
            <table class="sx-bill-pay-table">
                <thead><tr><th>Услуга</th><th class="is-num">Доля счёта</th></tr></thead>
                <tbody>
                <?php foreach ($deals as $deal) : ?>
                    <tr>
                        <td><?= BackendEntityLink::widget([
                                'controllerId' => '/cms/admin-cms-deal',
                                'modelId'      => $deal->id,
                                'content'      => Html::encode($deal->asText),
                            ]); ?></td>
                        <td class="is-num"><?= $money($shares[$deal->id] ?? 0); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="sx-bill-pay-note">Строка счёта, отнесённая к услуге, идёт в неё целиком; остальное делится пропорционально тарифу услуг.</div>
        <?php if ($canEditItems) : ?>
            <?= Html::beginForm($itemDealsAction->url, 'post', ['data-pjax' => '0']); ?>
                <table class="sx-bill-pay-table" style="margin-top: 10px;">
                    <thead><tr><th>Строка счёта</th><th class="is-num">Сумма</th><th>Услуга</th></tr></thead>
                    <tbody>
                    <?php foreach ($items as $item) : ?>
                        <tr>
                            <td><?= Html::encode($item->name); ?></td>
                            <td class="is-num"><?= $money($item->amount); ?></td>
                            <td><?= Html::dropDownList('item_deals['.(int)$item->id.']', $item->cms_deal_id, \yii\helpers\ArrayHelper::map($deals, 'id', 'asText'), ['prompt' => '— по тарифу —', 'class' => 'form-control']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <div class="sx-bill-pay-actions"><button type="submit" class="btn btn-default">Сохранить распределение</button></div>
            <?= Html::endForm(); ?>
        <?php endif; ?>
    <?php endif; ?>
</div>
