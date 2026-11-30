<?php
/**
 * @author Semenov Alexander <semenov@skeeks.com>
 * @link http://skeeks.com/
 * @copyright 2010 SkeekS (СкикС)
 * @date 21.09.2015
 */

namespace skeeks\cms\shop\controllers;

use skeeks\cms\base\Controller;
use skeeks\cms\filters\CmsAccessControl;
use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\shop\models\ShopOrder;
use skeeks\cms\shop\paysystem\BankTransferPaysystemHandler;
use yii\base\UserException;
use yii\helpers\ArrayHelper;
use yii\web\NotFoundHttpException;

/**
 * @author Semenov Alexander <semenov@skeeks.com>
 */
class ShopBillController extends Controller
{
    public $defaultAction = 'view';

    /**
     * @return string
     */
    public function actionView()
    {
        if (!$code = \Yii::$app->request->get('code')) {
            throw new NotFoundHttpException('');
        }

        
        if (!$bill = ShopBill::find()->where(['code' => $code])->one()) {
            throw new NotFoundHttpException('');
        }

        $this->view->title = "Счет №{$bill->id} от " . \Yii::$app->formatter->asDate($bill->created_at);

        /**
         * @var ShopBill $bill 
         */
        if ($bill->shopPaySystem && $bill->shopPaySystem->handler && $bill->shopPaySystem->handler instanceof BankTransferPaysystemHandler) {
            
            if (!$bill->receiver_contractor_bank_id) {
                if ($bill->receiverContractor) {
                    if ($bank = $bill->receiverContractor->getBanks()->one()) {
                        $bill->receiver_contractor_bank_id = $bank->id;
                        $bill->update(false, ['receiver_contractor_bank_id']);
                    }
                }
            }
            return $this->render('bank_transfer', [
                'model' => $bill,
                'isPdf' => false,
            ]);
        } else {
            return $this->render($this->action->id, [
                'model' => $bill
            ]);
        }
        
    }

    /**
     * @return string
     */
    public function actionPdf()
    {
        if (!$code = \Yii::$app->request->get('code')) {
            throw new NotFoundHttpException('');
        }


        if (!$bill = ShopBill::find()->where(['code' => $code])->one()) {
            throw new NotFoundHttpException('');
        }

        $this->view->title = $bill->asText;

        /**
         * @var ShopBill $bill
         */
        if ($bill->shopPaySystem && $bill->shopPaySystem->handler && $bill->shopPaySystem->handler instanceof BankTransferPaysystemHandler) {

            $pdf = \Yii::$app->pdf;
            $mPDF = $pdf->getApi();
            $mPDF->title = $bill->asText;
            $mPDF->subject = $bill->asText;
            //$mPDF->keywords = $bill->asText;
            $mPDF->default_font = 'helvetica';
    
            $pdf->cssFile = \Yii::getAlias('@skeeks/cms/shop/views/shop-bill/bank_transfer.css');
            $pdf->content = $this->renderPartial('@skeeks/cms/shop/views/shop-bill/bank_transfer', [
                "model"       => $bill,
                'isPdf'       => true,
                'noSignature' => \Yii::$app->request->get('noSignature'),
            ]);
    
            return $pdf->render();
            
        } else {
            
            return $this->render('view', [
                'model' => $bill
            ]);
        }

    }
    


    /**
     * @return string
     * @throws NotFoundHttpException
     */
    public function actionGo()
    {

        if (!$code = \Yii::$app->request->get('code')) {
            throw new NotFoundHttpException('');
        }

        /**
         * @var $shopBill ShopBill
         */
        if (!$shopBill = ShopBill::find()->where(['code' => $code])->one()) {
            throw new NotFoundHttpException('');
        }

        // Отменённый, оплаченный и частично оплаченный счёт в платёжную систему не ведём:
        // шлюз списал бы полную сумму счёта ещё раз (П4б, решение владельца 30.11.2026).
        if ($shopBill->closed_at) {
            return $this->goMessage($shopBill, 'Счёт отменён', 'Этот счёт отменён и не может быть оплачен. Если нужно оплатить услугу, свяжитесь с менеджером.');
        }
        if ($shopBill->paid_at) {
            return $this->goMessage($shopBill, 'Счёт оплачен', 'Этот счёт уже оплачен. Спасибо!');
        }
        if ($shopBill->isPartiallyPaid) {
            $formatter = \Yii::$app->formatter;
            return $this->goMessage($shopBill, 'Счёт оплачен частично',
                'По счёту оплачено '.$formatter->asDecimal($shopBill->paidTotal, 2).' '.$shopBill->currency_code
                .', осталось оплатить '.$formatter->asDecimal($shopBill->remainingAmount, 2).' '.$shopBill->currency_code
                .'. Онлайн-оплата остатка недоступна — свяжитесь с менеджером, он подскажет, как оплатить.');
        }

        // Счёт заказа оплачивается через оплату заказа (раньше здесь всегда был 404:
        // при переделке потерялось отрицание в проверке «заказ не найден»).
        /** @var $shopOrder ShopOrder|null */
        $shopOrder = $shopBill->shop_order_id ? ShopOrder::find()->where(['id' => $shopBill->shop_order_id])->one() : null;
        if ($shopOrder) {
            return $this->redirect($shopOrder->payUrl);
        }

        $handler = $shopBill->shopPaySystem ? $shopBill->shopPaySystem->handler : null;
        if ($handler && method_exists($handler, 'actionPayBill')) {
            return $handler->actionPayBill($shopBill);
        }

        // Банковский перевод и другие способы без онлайн-оплаты: реквизиты — на странице счёта.
        return $this->goMessage($shopBill, 'Онлайн-оплата недоступна', 'Этот счёт нельзя оплатить онлайн. Откройте счёт, чтобы посмотреть способ оплаты и реквизиты.');
    }

    /**
     * Понятная страница вместо перехода к оплате.
     *
     * @param ShopBill $bill
     * @param string   $title
     * @param string   $text
     * @return string
     */
    protected function goMessage(ShopBill $bill, $title, $text)
    {
        $this->view->title = $title;

        return $this->render('go-message', [
            'model' => $bill,
            'title' => $title,
            'text'  => $text,
        ]);
    }
}