<?php

namespace skeeks\cms\shop\helpers;

use skeeks\cms\shop\models\ShopCmsContentElement;
use skeeks\cms\shop\models\ShopProduct;

/**
 * Загружает разом то, что карточки одного списка читают у каждого товара по отдельности: единицу, родителя предложения,
 * главный товар с картинками, значения полей, предложения с ценами. Результат лежит в обычных связях моделей этого списка,
 * поэтому им пользуются и карточки проектов. Уже загруженное не перечитывается, отфильтрованного в связях нет.
 */
class ProductCardRelations
{
    /**
     * @param ShopCmsContentElement[] $models товары страницы
     * @param \skeeks\cms\shop\components\ShopComponent $shop
     * @param string[]|null $need что нужно карточкам: константы ProductCardData; null — всё
     */
    public static function load(array $models, $shop, $need = null)
    {
        $isNeed = static function ($part) use ($need) {
            return $need === null || in_array($part, $need, true);
        };
        $models = array_values(array_filter($models, static function ($model) {
            return $model instanceof ShopCmsContentElement && $model->shopProduct instanceof ShopProduct;
        }));
        if (!$models) {
            return;
        }
        $products = self::products($models);
        if ($isNeed(ProductCardData::PRICE)) {
            self::attach($products, 'measure', 'measure_code');
            self::attach($products, 'baseProductPrice', 'id');
            self::attach($products, 'shopProductPrices', 'id');
        }

        // Чьи название и фото показывает карточка: главный товар, родитель предложения, главный товар родителя.
        $elements = $models;
        $level = $models;
        for ($depth = 0; $depth < 3 && $level; $depth++) {
            $mains = self::attach(self::having($level, 'main_cce_id'), 'mainCmsContentElement', 'main_cce_id');
            self::attach($mains, 'shopProduct', 'id');
            $offers = array_filter(self::products(array_merge($level, $mains)), static function ($product) {
                return $product->isOfferProduct;
            });
            $parents = self::attach($offers, 'shopProductWhithOffers', 'offers_pid');
            $parentElements = self::attach($parents, 'cmsContentElement', 'id');
            self::attach($parentElements, 'shopProduct', 'id');
            $level = array_merge($mains, $parentElements);
            if ($isNeed(ProductCardData::IMAGES)) {
                self::attach($level, 'image', 'image_id');
            }
            $elements = array_merge($elements, $level);
        }
        if ($isNeed(ProductCardData::IMAGES)) {
            self::attach(array_slice($elements, count($models)), 'images', 'id');
        }

        // Поля: метки и названия предложений.
        $shared = new \ArrayObject();
        foreach ($elements as $element) {
            $element->shareCardProperties($shared);
        }
        self::attach($isNeed(ProductCardData::LABELS) && $shop->cmsContentPropertyStiker ? $elements : array_filter($elements, static function ($element) {
            return $element->shopProduct && $element->shopProduct->isOfferProduct;
        }), 'relatedElementProperties', 'id');

        $withOffers = !$isNeed(ProductCardData::PRICE) ? [] : array_filter($products, static function ($product) {
            return $product->isOffersProduct;
        });
        if ($withOffers && $shop->shopUser && ($order = $shop->shopUser->shopOrder)) {
            try {
                CheapestOffers::load($withOffers, \yii\helpers\ArrayHelper::map($order->buyTypePrices, 'id', 'id'));
            } catch (\yii\db\Exception $e) {
                // Загрузка заранее не роняет список: карточка, которой нужна цена, выполнит прежний запрос сама.
                \Yii::warning($e->getMessage(), __METHOD__);
            }
        }
    }

    private static function products(array $elements)
    {
        $result = [];
        foreach ($elements as $element) {
            if ($element->shopProduct) {
                $result[] = $element->shopProduct;
            }
        }

        return $result;
    }

    private static function having(array $models, $attribute)
    {
        return array_filter($models, static function ($model) use ($attribute) {
            return (bool)$model->{$attribute};
        });
    }

    /**
     * Заполняет связь у моделей, где её ещё не читали, одним запросом на список.
     *
     * @return \yii\db\ActiveRecord[] связанные записи всех моделей
     */
    private static function attach(array $models, $relation, $key)
    {
        $todo = [];
        foreach ($models as $model) {
            if ($model->isRelationPopulated($relation)) {
                continue;
            }
            if ($model->{$key} === null) {
                $model->populateRelation($relation, null);
                continue;
            }
            $todo[get_class($model)][spl_object_id($model)] = $model;
        }
        foreach ($todo as $class => $same) {
            $same = array_values($same);
            $class::find()->findWith([$relation], $same);
        }
        $result = [];
        foreach ($models as $model) {
            $related = $model->{$relation};
            foreach (is_array($related) ? $related : ($related ? [$related] : []) as $one) {
                $result[spl_object_id($one)] = $one;
            }
        }

        return array_values($result);
    }
}
