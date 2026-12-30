<?php

namespace skeeks\cms\shop\helpers;

use skeeks\cms\shop\models\ShopCmsContentElement;

/**
 * Можно ли купить товар на сайте: одно правило для «в корзину», «купить в 1 клик» и оформления.
 *
 * Своих условий здесь нет: кнопку и сервер решает ProductCard::getAction(), здесь только отбор показываемых товаров и текст отказа.
 * Заказы сотрудников, касса и внешние системы этим правилом не ограничены.
 */
class ProductPurchase
{
    /**
     * Товары, которые покупатель может открыть на текущем сайте: включены, опубликованы, у варианта включён и общий товар.
     *
     * @param int[] $ids
     * @param bool  $isByQuantity ещё и по настройке «показывать только в наличии»
     * @return ShopCmsContentElement[] номер => товар
     */
    public static function findElements(array $ids, $isByQuantity = false)
    {
        $query = ShopCmsContentElement::find()->active()->cmsSite()->publishedTime()
            ->andWhere([ShopCmsContentElement::tableName().'.id' => $ids])
            ->with('shopProduct.shopProductPrices');
        if ($isByQuantity) {
            \Yii::$app->shop->filterByQuantityQuery($query);
        }
        $elements = $query->indexBy('id')->all();

        $parents = [];
        foreach ($elements as $element) {
            if ($element->shopProduct && $element->shopProduct->offers_pid) {
                $parents[] = $element->shopProduct->offers_pid;
            }
        }
        $activeParents = $parents ? ShopCmsContentElement::find()->active()->cmsSite()->publishedTime()
            ->andWhere(['id' => $parents])->select('id')->column() : [];

        return array_filter($elements, static function ($element) use ($activeParents) {
            $parent = $element->shopProduct ? $element->shopProduct->offers_pid : null;
            return !$parent || in_array($parent, $activeParents);
        });
    }

    /**
     * Почему товар нельзя купить — готовый текст для покупателя.
     *
     * @param ShopCmsContentElement|null $element из findElements(); null — там его не оказалось
     * @param bool                       $isOneClick это заявка с телефоном: товар без цены принимается, как и показывает страница товара
     * @return string|null null — купить можно
     */
    public static function refusal($element, $isOneClick = false)
    {
        if (!$element || !$element->shopProduct) {
            return 'Этот товар больше не продаётся.';
        }
        if ($element->shopProduct->isOffersProduct) {
            return 'Выберите вариант товара на его странице.';
        }
        $card = new ProductCard($element);
        if ($card->getAction() === ProductCard::ACTION_CART) {
            return null;
        }
        if (!\Yii::$app->cms->cmsSite->shopSite->is_show_cart) {
            return 'Заказ через корзину в этом магазине отключён. Свяжитесь с нами, чтобы купить товар.';
        }
        if ($card->isFreeCartAction()) {
            return $isOneClick ? null : 'Цена этого товара по запросу. Оставьте заявку, и мы её сообщим.';
        }

        return 'Этого товара сейчас нет в наличии.';
    }

    /**
     * Магазин разрешил заказывать товар без цены, и цена у этого товара именно нулевая, а не отрицательная из-за скидки.
     *
     * @param ShopCmsContentElement $element
     * @return bool
     */
    public static function isFreeAllowed(ShopCmsContentElement $element)
    {
        $card = new ProductCard($element);

        return $card->isFreeCartAction() && $card->getAction() === ProductCard::ACTION_CART;
    }
}
