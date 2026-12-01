<?php
/**
 * Блок «Разнесение» в карточке платежа (П4б): сколько из платежа пошло на
 * каждый счёт, остаток (аванс), правка сумм и автоматическая разноска.
 *
 * @var $this yii\web\View
 * @var $model \skeeks\cms\shop\models\ShopPayment
 * @var $allocateAction \skeeks\cms\backend\actions\BackendModelAction|null
 * @var $payerAction \skeeks\cms\backend\actions\BackendModelAction|null «Сделать плательщиком счёта»
 */

use skeeks\cms\backend\widgets\BackendEntityLink;
use skeeks\cms\shop\models\ShopBill2payment;
use skeeks\cms\shop\payment\PaymentAllocator;
use skeeks\cms\shop\payment\PayerCheck;
use yii\helpers\Html;

if (!PaymentAllocator::isReady()) {
    return;
}
$allocator = new PaymentAllocator();
$canEdit = $allocateAction && $allocateAction->isAllow;
$isLegacy = PaymentAllocator::isLegacyPayment($model);
$isAllocated = $model->allocated_amount !== null;
$bills = $allocator->candidateBills($model);
if (!$bills && !$isAllocated) {
    return;
}

$links = ShopBill2payment::find()->andWhere(['shop_payment_id' => $model->id])->indexBy('shop_bill_id')->all();
// Старая онлайн-оплата этим платежом (ссылка в счёте без строки связи) — тоже назначение.
$implicit = PaymentAllocator::implicitGatewayBills($model);
$plan = $isAllocated ? null : $allocator->plan($model);
$formatter = Yii::$app->formatter;
$money = static function ($value) use ($formatter, $model) {
    return $formatter->asDecimal((float)$value, 2).' '.Html::encode($model->currency_code);
};
$sourceLabels = [
    PaymentAllocator::SOURCE_AUTO    => 'автоматически',
    PaymentAllocator::SOURCE_MANUAL  => 'вручную',
    PaymentAllocator::SOURCE_GATEWAY => 'онлайн-оплата',
    PaymentAllocator::SOURCE_ADVANCE => 'зачёт аванса',
    PaymentAllocator::SOURCE_API     => 'через API',
];

$this->registerCss(<<<CSS
.sx-allocation-table { width: 100%; border-collapse: collapse; margin-top: 8px; }
.sx-allocation-table th, .sx-allocation-table td { padding: 8px 10px; border-bottom: 1px solid var(--sx-color-border); text-align: left; vertical-align: middle; }
.sx-allocation-table th { font-weight: 500; color: var(--sx-color-text-muted, #777); font-size: 0.9em; }
.sx-allocation-table td.is-num, .sx-allocation-table th.is-num { text-align: right; white-space: nowrap; }
.sx-allocation-table input { width: 130px; text-align: right; }
.sx-allocation-total td { font-weight: 600; border-bottom: none; }
.sx-allocation-note { color: var(--sx-color-text-muted, #777); font-size: 0.9em; }
.sx-allocation-note.is-warning { color: var(--sx-color-warning, #b26a00); }
.sx-allocation-actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-top: 12px; }
.sx-allocation-wrap { overflow-x: auto; }
CSS
);
?>
<section class="sx-payment-section sx-payment-allocation">
    <h3 class="sx-payment-section-title">Разнесение по счетам</h3>
    <?php if ($isLegacy) : ?>
        <div class="sx-allocation-note is-warning">
            Разнесён по старым правилам: весь платёж засчитан в каждый счёт. Укажите суммы, чтобы разнести его по счетам.
        </div>
    <?php elseif (!$isAllocated) : ?>
        <div class="sx-allocation-note">Платёж ещё не разнесён. Ниже — предложение: сначала старые неоплаченные счета клиента.</div>
    <?php endif; ?>

    <?php if ($canEdit) : ?>
        <?= Html::beginForm($allocateAction->url, 'post', ['data-pjax' => '0']); ?>
        <?= Html::hiddenInput('op_key', Yii::$app->security->generateRandomString(16)); ?>
    <?php endif; ?>
    <div class="sx-allocation-wrap">
        <table class="sx-allocation-table">
            <thead>
            <tr>
                <th>Счёт</th>
                <th class="is-num">Сумма счёта</th>
                <th class="is-num">Оплачено другими</th>
                <th class="is-num">Из этого платежа</th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            <?php $total = 0; ?>
            <?php foreach ($bills as $bill) : ?>
                <?php
                $link = $links[$bill->id] ?? null;
                if ($link && $link->amount !== null) {
                    $value = round((float)$link->amount, 2);
                } elseif (isset($implicit[(int)$bill->id])) {
                    $value = $implicit[(int)$bill->id];
                } else {
                    $value = $plan ? ($plan['bills'][(int)$bill->id] ?? 0) : 0;
                }
                $shown = $link || isset($implicit[(int)$bill->id]) || $value > 0 || $canEdit;
                if (!$shown) {
                    continue;
                }
                if ($link && $link->amount !== null) {
                    $total += $value;
                }
                $others = PaymentAllocator::billPaidAmount($bill, $model->id);
                $state = $bill->closed_at ? 'отменён' : ($bill->paid_at ? 'оплачен' : ($bill->isPartiallyPaid ? 'оплачен частично' : 'не оплачен'));
                ?>
                <tr>
                    <td>
                        <?= BackendEntityLink::widget([
                            'controllerId' => '/cms/admin-cms-bill',
                            'modelId'      => $bill->id,
                            'content'      => Html::encode('№'.$bill->id.' от '.$formatter->asDate($bill->created_at)),
                        ]); ?>
                        <div class="sx-allocation-note"><?= Html::encode($state.($link && $link->source ? ' · '.($sourceLabels[$link->source] ?? $link->source) : '')); ?></div>
                        <?php if ($payerMismatch = PayerCheck::mismatch($bill, $model)) : ?>
                            <div class="sx-allocation-note is-warning">
                                Плательщик счёта — <?= Html::encode(PayerCheck::contractorName($payerMismatch['billPayer'])); ?>, а платил <?= Html::encode(PayerCheck::contractorName($payerMismatch['payer'])); ?>.
                                <?php if ($payerMismatch['hasDocuments']) : ?>
                                    Документы по счёту выставлены на другое юрлицо — проверьте их.
                                <?php endif; ?>
                            </div>
                            <?php if ($link && !$payerMismatch['hasDocuments'] && $canEdit && $payerAction && $payerAction->isAllow) : ?>
                                <button type="submit" class="btn btn-default btn-xs" formaction="<?= Html::encode($payerAction->url); ?>" name="payer_bill_id" value="<?= (int)$bill->id; ?>">
                                    Сделать плательщиком счёта <?= Html::encode(PayerCheck::contractorName($payerMismatch['payer'])); ?>
                                </button>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>
                    <td class="is-num"><?= $money($bill->amount); ?></td>
                    <td class="is-num"><?= $money($others); ?></td>
                    <td class="is-num">
                        <?php if ($canEdit && !$bill->closed_at) : ?>
                            <?= Html::textInput('amounts['.(int)$bill->id.']', number_format($value, 2, ',', ''), ['class' => 'form-control', 'inputmode' => 'decimal']); ?>
                        <?php elseif ($link && $link->amount === null) : ?>
                            <span class="sx-allocation-note">весь платёж</span>
                        <?php else : ?>
                            <?= $money($value); ?>
                        <?php endif; ?>
                    </td>
                    <td><?= $link ? '' : (isset($implicit[(int)$bill->id]) ? '<span class="sx-allocation-note">оплачен онлайн</span>' : '<span class="sx-allocation-note">не привязан</span>'); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <?php if ($isAllocated) : ?>
                <tfoot>
                <tr class="sx-allocation-total">
                    <td>Разнесено</td>
                    <td></td>
                    <td></td>
                    <td class="is-num"><?= $money($model->allocated_amount); ?></td>
                    <td></td>
                </tr>
                <tr class="sx-allocation-total">
                    <td><?= $model->is_debit ? 'Не разнесено (аванс клиента)' : 'Не разнесено'; ?></td>
                    <td></td>
                    <td></td>
                    <td class="is-num"><?= $money($model->freeAmount); ?></td>
                    <td></td>
                </tr>
                </tfoot>
            <?php endif; ?>
        </table>
    </div>
    <?php if ($canEdit) : ?>
        <div class="sx-allocation-actions">
            <button type="submit" class="btn btn-primary" name="mode" value="manual">Сохранить суммы</button>
            <button type="submit" class="btn btn-default" name="mode" value="auto">Разнести автоматически</button>
            <span class="sx-allocation-note">
                Сумма платежа <?= $money($model->amount); ?>. Пустая или нулевая сумма — счёт отвязывается. Разносить можно только счета в валюте платежа.
            </span>
        </div>
        <?= Html::endForm(); ?>
    <?php endif; ?>
</section>
