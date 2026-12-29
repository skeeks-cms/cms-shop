<?php

namespace skeeks\cms\shop\helpers;

use skeeks\cms\models\CmsContentPropertyEnum;
use skeeks\cms\models\CmsStorageFile;
use skeeks\cms\money\Money;
use skeeks\cms\shop\models\ShopCmsContentElement;
use skeeks\cms\shop\models\ShopProduct;
use yii\helpers\ArrayHelper;

/**
 * Карточка товара в списке: чьи название и фото показывать, показывать ли цену, есть ли скидка и остаток, какая кнопка.
 * Все правила карточки — здесь; саму цену считает ProductPriceHelper.
 *
 * Два результата:
 * - методы объекта — для штатной карточки темы, они повторяют её прежнее поведение до мелочей;
 * - getVisitorData() — готовый набор для своего шаблона: в нём только то, что посетителю можно видеть.
 *
 * Живёт один показ. Не хранить в общем кеше, статических полях и между посетителями.
 */
class ProductCard
{
    const ACTION_CART = 'cart';
    const ACTION_MORE = 'more';

    const IN_STOCK = 'in_stock';
    const ON_ORDER = 'on_order';
    const OUT_OF_STOCK = 'out_of_stock';

    /** @var ShopCmsContentElement товар списка: его адрес, цена, остаток и номер */
    public $model;
    /** @var ShopProduct */
    public $shopProduct;
    /** @var ShopCmsContentElement чьи название, фото и метки показывать */
    public $infoModel;
    /** @var ProductPriceHelper|null */
    public $priceHelper;

    /** @var ProductCardData|null данные списка, если этот товар в них есть */
    private $data;
    private $hasStock;
    private $quantity = 0;
    private $isPriceVisible;
    // Снимок до вывода: Money при печати переводит в валюту сайта сам себя, и сравнение со старой ценой после этого неверно.
    private $isDiscount;
    private $percent = 0;
    private $isPricePositive;
    private $isPriceZero;

    /**
     * @param ShopCmsContentElement $model
     * @param ProductCardData|null  $cardData данные списка; без них карточка загружает своё сама
     * @param bool                  $isPrice  нужны ли цена, наличие и кнопка; без них карточка — только название, фото, адрес и метки
     */
    public function __construct(ShopCmsContentElement $model, $cardData = null, $isPrice = true)
    {
        $this->model = $model;
        $this->shopProduct = $model->shopProduct;
        $this->infoModel = self::infoModel($model);
        $this->data = $cardData instanceof ProductCardData && $cardData->hasProduct($this->shopProduct->id) ? $cardData : null;
        if (!$isPrice) {
            return;
        }
        $this->priceHelper = \Yii::$app->shop->shopUser->getProductPriceHelper($model);

        $stock = $this->data ? $this->data->getStoreProducts($this->shopProduct->id)
            : $this->shopProduct->getShopStoreProducts(\Yii::$app->shop->allStores)->all();
        $this->hasStock = (bool)$stock;
        foreach ($stock as $storeProduct) {
            $this->quantity = $this->quantity + $storeProduct->quantity;
        }

        $this->isPriceVisible = $this->resolvePriceVisible();
        $amount = $this->priceHelper ? (float)$this->priceHelper->minMoney->getAmount() : null;
        $this->isPricePositive = $amount > 0;
        $this->isPriceZero = $amount !== null && $amount == 0;
        $this->isDiscount = $this->priceHelper && $this->priceHelper->hasDiscount;
        if ($this->isDiscount) {
            $this->percent = round($this->priceHelper->percent * 100, 0);
        }
    }

    /**
     * Привязанный к главному показывает его название, фото и метки; если главный — предложение, то его товар с предложениями.
     */
    private static function infoModel(ShopCmsContentElement $model)
    {
        if (!$model->main_cce_id) {
            return $model;
        }
        $main = $model->mainCmsContentElement->shopProduct;

        return $main->isOfferProduct ? $main->shopProductWhithOffers->cmsContentElement : $model->mainCmsContentElement;
    }

    private function resolvePriceVisible()
    {
        $settings = \Yii::$app->cms->cmsSite->shopSite;
        if (!$this->priceHelper || !$settings->is_show_prices) {
            return false;
        }
        // Цены только в наличии. Если товар без остатка разрешено класть в корзину или остаток не ведётся (нет ни одной строки), цена видна.
        if ($settings->is_show_prices_only_quantity && !$settings->is_show_product_no_quantity) {
            return !$this->hasStock || $this->quantity > 0;
        }

        return true;
    }

    /** @return string название в карточке */
    public function getName()
    {
        return $this->infoModel->productName;
    }

    /** @return string собственное название товара: подсказка ссылки */
    public function getOwnName()
    {
        return $this->model->productName;
    }

    /** @return string */
    public function getUrl()
    {
        return $this->model->url;
    }

    /** @return CmsStorageFile|null главное фото */
    public function getImage()
    {
        return $this->infoModel->mainProductImage;
    }

    /** @return CmsStorageFile[] главное фото и за ним остальные; без главного — пусто, как в карточке */
    public function getImages()
    {
        if (!$image = $this->getImage()) {
            return [];
        }

        return $this->infoModel->images ? ArrayHelper::merge([$image], $this->infoModel->images) : [$image];
    }

    /** @return bool разрешают ли настройки магазина показать цену этого товара; сама цена может быть и нулевой */
    public function isPriceVisible()
    {
        return $this->isPriceVisible;
    }

    /** @return bool цена больше нуля */
    public function hasPrice()
    {
        return $this->isPricePositive;
    }

    /** @return bool цена покупателя отличается от базовой; целых процентов при этом может и не набраться */
    public function hasDiscount()
    {
        return $this->isDiscount;
    }

    /** @return bool рядом с ценой стоит старая */
    public function hasOldPrice()
    {
        return $this->isDiscount && $this->isPricePositive;
    }

    /** @return bool цена самого дешёвого предложения: «от» */
    public function isPriceFrom()
    {
        return $this->shopProduct->isOffersProduct;
    }

    /** @return Money цена покупателя; при печати переводится в валюту сайта и такой остаётся */
    public function getPriceMoney()
    {
        return $this->priceHelper->minMoney;
    }

    /** @return Money цена до скидки */
    public function getOldPriceMoney()
    {
        return $this->priceHelper->basePrice->money;
    }

    /** @return float|null размер скидки в целых процентах; виден в карточке и тогда, когда цена скрыта */
    public function getDiscountPercent()
    {
        return $this->isDiscount && $this->percent > 0 ? $this->percent : null;
    }

    /** @return string обозначение единицы */
    public function getMeasureSymbol()
    {
        return $this->shopProduct->measure->symbol;
    }

    /** @return CmsContentPropertyEnum[]|CmsContentPropertyEnum|string|null метки; у поля с одним значением — запись, а не список */
    public function getLabels()
    {
        $property = \Yii::$app->shop->cmsContentPropertyStiker;

        return $property ? $this->infoModel->relatedPropertiesModel->getEnumByAttribute($property->code) : null;
    }

    /** @return bool кнопку решает правило товара с нулевой ценой, а не остаток */
    public function isFreeCartAction()
    {
        return $this->isPriceZero && (bool)\Yii::$app->cms->cmsSite->shopSite->is_show_cart;
    }

    /** @return string ACTION_CART — «в корзину», ACTION_MORE — «подробнее» */
    public function getAction()
    {
        $settings = \Yii::$app->cms->cmsSite->shopSite;
        if ($this->shopProduct->isOffersProduct || !$settings->is_show_cart) {
            return self::ACTION_MORE;
        }
        $isAllowed = $this->isPriceZero ? \Yii::$app->skeeks->site->shopSite->is_show_button_no_price
            : !$this->hasStock || $this->quantity > 0 || $settings->is_show_product_no_quantity;

        return $isAllowed ? self::ACTION_CART : self::ACTION_MORE;
    }

    /** @return bool */
    public function isFavorite()
    {
        return $this->data ? $this->data->isFavorite($this->shopProduct->id)
            : \Yii::$app->shop->cart->getShopFavoriteProducts()->andWhere(['shop_product_id' => $this->shopProduct->id])->exists();
    }

    /** @return bool */
    public function isCompared()
    {
        return $this->data ? $this->data->isCompared($this->shopProduct->id)
            : \Yii::$app->shop->shopUser->getCmsCompareElements()->andWhere(['cms_content_element_id' => $this->shopProduct->id])->exists();
    }

    /**
     * Наличие по тому же остатку, что и кнопка, и без противоречия с ней: товар, который без остатка можно положить в корзину, — «под заказ».
     *
     * @return string|null null — сказать нечего: складов или строк остатка нет, либо наличие зависит от выбранного предложения
     */
    public function getAvailability()
    {
        if (!$this->hasStock || $this->shopProduct->isOffersProduct || !\Yii::$app->shop->allStores) {
            return null;
        }
        if ($this->quantity > 0) {
            return self::IN_STOCK;
        }

        $isOrder = $this->getAction() === self::ACTION_CART || \Yii::$app->cms->cmsSite->shopSite->is_show_product_no_quantity;

        return $isOrder ? self::ON_ORDER : self::OUT_OF_STOCK;
    }

    /**
     * Набор для своего шаблона карточки: всё готово к выводу, пусто — показывать нечего. Значения — обычный текст, при выводе в HTML экранировать.
     *
     * При скрытой цене пусты и старая цена, и скидка. Типа цены, закупочной цены, количества и складов здесь нет и быть не должно.
     * Избранное и сравнение личные и меняются отдельно от цены — getVisitorMarks().
     *
     * @param string[]|null $fields только эти поля; единицу и метки, которых здесь нет, набор не читает
     * @return array
     */
    public function getVisitorData($fields = null)
    {
        $isNeed = static function ($field) use ($fields) {
            return $fields === null || in_array($field, $fields, true);
        };
        $isPrice = $this->isPriceVisible && $this->isPricePositive;
        $isOldPrice = $isPrice && $this->isDiscount;
        $from = $isPrice && $this->isPriceFrom() ? \Yii::t('skeeks/shop/app', 'from').' ' : '';
        $percent = $isPrice ? $this->getDiscountPercent() : null;
        $availability = $this->getAvailability();
        $action = $this->getAction();
        $measure = $isNeed('unit') ? $this->shopProduct->measure : null;

        $data = [
            'id'                => (int)$this->shopProduct->id,
            'name'              => (string)$this->getName(),
            'url'               => $this->getUrl(),
            'price'             => $isPrice ? $from.self::format($this->getPriceMoney()) : null,
            'old_price'         => $isOldPrice ? $from.self::format($this->getOldPriceMoney()) : null,
            'discount'          => $percent ? '-'.$percent.'%' : null,
            'price_from'        => $from !== '',
            'unit'              => $measure ? (string)$measure->symbol : null,
            'availability'      => $availability ? self::availabilityName($availability) : null,
            'availability_code' => $availability,
            'action'            => $action,
            'action_text'       => $action === self::ACTION_CART ? \Yii::t('skeeks/shop/app', 'To cart') : \Yii::t('skeeks/shop/app', 'More details'),
            'labels'            => $isNeed('labels') ? $this->visitorLabels() : [],
        ];

        return $fields === null ? $data : array_intersect_key($data, array_flip($fields));
    }

    /**
     * Отметки этого посетителя.
     *
     * @return array ['is_favorite' => bool, 'is_compared' => bool]
     */
    public function getVisitorMarks()
    {
        return ['is_favorite' => $this->isFavorite(), 'is_compared' => $this->isCompared()];
    }

    /** Печатает копию: сама цена остаётся в своей валюте для карточки и повторного вызова. */
    private static function format(Money $money)
    {
        return (string)(clone $money);
    }

    private static function availabilityName($availability)
    {
        $names = [
            self::IN_STOCK     => \Yii::t('skeeks/shop/app', 'In stock'),
            self::ON_ORDER     => \Yii::t('skeeks/shop/app', 'On order'),
            self::OUT_OF_STOCK => \Yii::t('skeeks/shop/app', 'Out of stock'),
        ];

        return $names[$availability];
    }

    private function visitorLabels()
    {
        $labels = $this->getLabels() ?: [];
        $result = [];
        foreach (is_array($labels) ? $labels : [$labels] as $label) {
            $result[] = ['text' => (string)$label->value, 'code' => (string)$label->code, 'color' => $label->color ? (string)$label->color : null];
        }

        return $result;
    }
}
