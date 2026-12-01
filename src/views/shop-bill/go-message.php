<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */
/* @var $this yii\web\View */
/* @var $model \skeeks\cms\shop\models\ShopBill|null */
/* @var $title string */
/* @var $text string */

use yii\helpers\Html;

$this->registerCss(<<<CSS
.wrapper {
    background: #f5f5f5;
}
CSS
);
?>
<div class="container content">
    <div class="row">
        <div class="col-md-12" style="border: 1px solid #e4e4e4; padding: 27px; background: white; margin-top: 20px; margin-bottom: 20px; text-align: center;">
            <h1 style="margin-bottom: 15px;"><b><?= Html::encode($title); ?></b></h1>
            <?php if ($model) : ?>
                <p><?= Html::encode('Счёт №'.$model->id.' от '.Yii::$app->formatter->asDate($model->created_at).' на '.$model->money); ?></p>
            <?php endif; ?>
            <p><?= Html::encode($text); ?></p>
            <?php if ($model) : ?>
                <p style="margin-top: 20px;"><?= Html::a('Открыть счёт', $model->url, ['class' => 'btn btn-default btn-lg']); ?></p>
            <?php endif; ?>
        </div>
    </div>
</div>
