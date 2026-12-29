<?php
namespace skeeks\cms\shop\helpers;

use skeeks\cms\shop\models\ShopStoreProduct;
use yii\helpers\ArrayHelper;

/**
 * Snapshot for one rendered list, using the current shop/user/store context.
 * Never store this object in a shared cache or reuse it after a cart mutation.
 */
class ProductCardData
{
    /** Parts for load(): MARKS are the visitor's favorite and comparison flags. */
    const PRICE = 'price';
    const LABELS = 'labels';
    const IMAGES = 'images';
    const MARKS = 'marks';

    private $products = [];
    private $storeProducts = [];
    private $favorites = [];
    private $comparisons = [];

    /**
     * @param \skeeks\cms\shop\models\ShopCmsContentElement[] $models Current page only.
     * @param \skeeks\cms\shop\components\ShopComponent $shop
     * @param string[]|null $need Null: everything a standard card shows. Otherwise the parts the template prints; a card must not ask for the rest.
     * @return static
     */
    public static function load(array $models, $shop, $need = null)
    {
        $data = new static();
        foreach ($models as $model) {
            if ($model->shopProduct) {
                $data->products[$model->shopProduct->id] = true;
            }
        }
        if (!$data->products) {
            return $data;
        }

        ProductCardRelations::load($models, $shop, $need);

        $ids = array_keys($data->products);
        if ($need === null || in_array(self::PRICE, $need, true)) {
            $data->loadStock($ids, $shop);
        }
        if ($need === null || in_array(self::MARKS, $need, true)) {
            $data->loadMarks($ids, $shop);
        }

        return $data;
    }

    private function loadStock(array $ids, $shop)
    {
        $stores = $shop->allStores;
        $query = ShopStoreProduct::find()->andWhere(['shop_product_id' => $ids]);
        // Match ShopProduct::getShopStoreProducts(): an empty store list adds no filter.
        if ($stores) {
            $query->andWhere(['shop_store_id' => ArrayHelper::map($stores, 'id', 'id')]);
        }
        foreach ($query->all() as $storeProduct) {
            $this->storeProducts[$storeProduct->shop_product_id][] = $storeProduct;
        }
    }

    private function loadMarks(array $ids, $shop)
    {
        // Keep the original owner relations; a guest never reads another user's flags.
        $this->favorites = array_fill_keys(self::favoriteQuery($shop->cart)->andWhere(['shop_product_id' => $ids])->column(), true);
        $this->comparisons = array_fill_keys(self::compareQuery($shop->shopUser)->andWhere(['cms_content_element_id' => $ids])->column(), true);
    }

    /**
     * All marks of the current visitor, for buttons placed outside a loaded list. A visitor without a shop record has none:
     * nothing is queried or created.
     *
     * @param \skeeks\cms\shop\components\ShopComponent $shop
     * @return array ['favorite' => [product id => true], 'compare' => [product id => true]]
     */
    public static function visitorMarks($shop)
    {
        $shopUser = $shop->findShopUser();

        return [
            'favorite' => $shopUser ? array_fill_keys(self::favoriteQuery($shopUser)->column(), true) : [],
            'compare'  => $shopUser ? array_fill_keys(self::compareQuery($shopUser)->column(), true) : [],
        ];
    }

    private static function favoriteQuery($shopUser)
    {
        return $shopUser->getShopFavoriteProducts()->select('shop_product_id');
    }

    private static function compareQuery($shopUser)
    {
        return $shopUser->getCmsCompareElements()->select('cms_content_element_id');
    }

    public function hasProduct($id)
    {
        return isset($this->products[$id]);
    }

    public function getStoreProducts($id)
    {
        return $this->storeProducts[$id] ?? [];
    }

    public function isFavorite($id)
    {
        return isset($this->favorites[$id]);
    }

    public function isCompared($id)
    {
        return isset($this->comparisons[$id]);
    }
}
