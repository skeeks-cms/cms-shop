<?php
/**
 * @author Semenov Alexander <semenov@skeeks.com>
 * @link http://skeeks.com/
 * @copyright 2010 SkeekS (СкикС)
 * @date 21.09.2015
 */

namespace skeeks\cms\shop\controllers;

use Imagine\Image\Box;
use Imagine\Image\Palette\RGB;
use Imagine\Image\Point;
use Imagine\Imagick\Font;
use skeeks\cms\base\Controller;
use skeeks\cms\helpers\FileHelper;
use skeeks\cms\helpers\RequestResponse;
use skeeks\cms\shop\models\ShopBasket;
use skeeks\cms\shop\models\ShopDiscountCoupon;
use skeeks\cms\shop\models\ShopOrder2discountCoupon;
use skeeks\cms\shop\models\ShopOrderItem;
use skeeks\cms\shop\models\ShopProduct;
use skeeks\imagine\Image;
use yii\base\Exception;
use yii\filters\VerbFilter;
use yii\helpers\ArrayHelper;
use yii\helpers\Url;
use yii\web\NotFoundHttpException;

/**
 * Class CartController
 * @package skeeks\cms\shop\controllers
 */
class CouponController extends Controller
{
    public $defaultAction = 'view';

    public function actionView()
    {
        $shopDiscountCoupon = null;
        if ($couponCode = \Yii::$app->request->get("c")) {
            $shopDiscountCoupon = ShopDiscountCoupon::find()->where(['coupon' => $couponCode])->one();
        }

        if (!$shopDiscountCoupon) {
            throw new NotFoundHttpException("Купон не существует");
        }

        \Yii::$app->view->title = $shopDiscountCoupon->coupon . ' - купон на скидку';

        \Yii::$app->view->registerMetaTag([
            'property' => 'og:title',
            'content'  => $shopDiscountCoupon->coupon . ' - купон на скидку',
        ], 'og:title');

        \Yii::$app->view->registerMetaTag([
            'property' => 'description',
            'content'  => "Дополнительная скидка в магазине: " . \Yii::$app->name,
        ], 'description');

        \Yii::$app->view->registerMetaTag([
            'property' => 'og:description',
            'content'  => "Дополнительная скидка в магазине: " . \Yii::$app->name,
        ], 'og:description');



        $qrCodeBase64 = (new \chillerlan\QRCode\QRCode())->render($shopDiscountCoupon->coupon);




        // The picture is served by actionImage(): nothing from @runtime is published into the public assets folder.
        $couponPublicImageUrl = Url::to(['/shop/coupon/image', 'c' => $shopDiscountCoupon->coupon], true);

        \Yii::$app->view->registerMetaTag([
            'property' => 'og:image',
            'content'  => $couponPublicImageUrl,
        ], 'og:image');

        return $this->render($this->action->id, [
            'shopDiscountCoupon' => $shopDiscountCoupon,
            'qrCodeBase64' => $qrCodeBase64,
            'couponPublicImageUrl' => $couponPublicImageUrl
        ]);
    }

    /**
     * The coupon picture for link previews (og:image).
     * It is kept in @runtime/shop-coupon and sent by this action; the runtime folder itself is never made public.
     */
    public function actionImage()
    {
        $couponCode = \Yii::$app->request->get("c");
        $shopDiscountCoupon = is_string($couponCode) && $couponCode !== ''
            ? ShopDiscountCoupon::find()->where(['coupon' => $couponCode])->one()
            : null;
        if (!$shopDiscountCoupon) {
            throw new NotFoundHttpException("Купон не существует");
        }

        $dir = \Yii::getAlias("@runtime/shop-coupon");
        $file = $dir . "/" . md5((string)$shopDiscountCoupon->coupon) . ".png";
        if (!file_exists($file)) {
            FileHelper::createDirectory($dir);

            $palette = new RGB();
            $fileSrc = \Yii::getAlias("@skeeks/cms/shop/assets/fonts/Open_Sans/OpenSans-Bold.ttf");
            $font = Image::getImagine()->font($fileSrc, 50, $palette->color("#FFF"));

            $image = Image::getImagine()->create(new Box(600, 300), $palette->color('#000'));
            $image->draw()->text($shopDiscountCoupon->coupon, $font, new Point(180, 125));
            $image->save($file);
        }

        return \Yii::$app->response->sendFile($file, 'coupon.png', ['mimeType' => 'image/png', 'inline' => true]);
    }

}
