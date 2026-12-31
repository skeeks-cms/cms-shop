<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 * @author Semenov Alexander <semenov@skeeks.com>
 */
/* @var $this yii\web\View */
/* @var $model \skeeks\cms\shop\models\ShopBill */
$this->registerCss(<<<CSS
.wrapper {
    background: #f5f5f5;
}
CSS
);
?>
<div class="container content">
    <div class="row">
        <div class="col-md-12" style="border: 1px solid #e4e4e4; padding: 27px; background: white; margin-top: 20px; margin-bottom: 20px;">

            <h1 style="text-align: center; margin-bottom: 15px;">
                <b>Счет №<?= $model->id; ?> от <?= \Yii::$app->formatter->asDate($model->created_at); ?></b>
            </h1>
            <div class="sx-data" style="margin-bottom: 15px;">

                <?php
                // Счёт заказа открывают по ссылке без входа: в нём имя из самого заказа, а не из кабинета покупателя.
                $order = $model->shopOrder;
                if ($order && !$order->isCustomerVisible()) {
                    $clientName = trim($order->contact_last_name.' '.$order->contact_first_name);
                } else {
                    $clientName = $model->cmsUser ? $model->cmsUser->shortDisplayName : '';
                }
                ?>
                <?php if($clientName) : ?>
                    <p>Клиент: <b><?= \yii\helpers\Html::encode($clientName); ?></b></p>
                <?php endif; ?>

                <?php if($model->billCompanyName) : ?>
                    <p>Компания: <b><?= \yii\helpers\Html::encode($model->billCompanyName); ?></b></p>
                <?php endif; ?>

                <? if ($model->shopOrder) : ?>
                    <p>Заказ: <b><a href="<?= $model->shopOrder->url; ?>" data-pjax="0">№<?= $model->shopOrder->id; ?></a></b></p>
                <? endif; ?>

                <p>Комментарий: <b><?= \yii\helpers\Html::encode($model->description); ?></b></p>

                <?php if ($model->isPartiallyPaid) : ?>
                    <p>Сумма счёта: <?= \yii\helpers\Html::tag('b', (string)$model->money); ?></p>
                    <p>Уже оплачено: <?= \yii\helpers\Html::tag('b', \Yii::$app->formatter->asDecimal($model->paidTotal, 2).' '.\yii\helpers\Html::encode($model->currency_code)); ?></p>
                    <p>Осталось оплатить: <?= \yii\helpers\Html::tag('b', \Yii::$app->formatter->asDecimal($model->remainingAmount, 2).' '.\yii\helpers\Html::encode($model->currency_code)); ?></p>
                <?php else : ?>
                    <p>
                        К оплате: <?= \yii\helpers\Html::tag('b', (string)$model->money); ?>
                    </p>
                <?php endif; ?>
                <p>
                    Тип оплаты: <?= \yii\helpers\Html::tag('b', \yii\helpers\Html::encode($model->billPaySystemName)); ?>
                </p>
            </div>
            <? if ($model->closed_at) : ?>
                <div class="" style="color: red; font-weight: bold;">Счет не оплачен и отменен</div>
            <? elseif ($model->paid_at) : ?>
                <div class="" style="color: green; font-weight: bold;">Счет оплачен</div>
            <? elseif ($model->isPartiallyPaid) : ?>
                <div class="" style="font-weight: bold;">
                    Оплачено <?= \Yii::$app->formatter->asDecimal($model->paidTotal, 2); ?> <?= \yii\helpers\Html::encode($model->currency_code); ?>,
                    осталось оплатить <?= \Yii::$app->formatter->asDecimal($model->remainingAmount, 2); ?> <?= \yii\helpers\Html::encode($model->currency_code); ?>.
                    Для оплаты остатка свяжитесь с менеджером.
                </div>
            <? else: ?>
                <a href="<?= \yii\helpers\Url::to(['/shop/shop-bill/go', 'code' => $model->code]) ?>" class="btn btn-primary btn-lg">Оплатить</a>
            <? endif; ?>
        </div>
    </div>
</div>
