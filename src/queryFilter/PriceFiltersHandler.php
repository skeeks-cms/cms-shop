<?php
/**
 * @author Semenov Alexander <semenov@skeeks.com>
 * @link https://skeeks.com/
 * @copyright (c) 2010 SkeekS
 * @date 13.11.2017
 */

namespace skeeks\cms\shop\queryFilter;

use backend\models\cont\Feature;
use backend\models\cont\FeatureValue;
use common\models\V3pFeature;
use common\models\V3pFeatureValue;
use common\models\V3pFtSoption;
use common\models\V3pProduct;
use skeeks\cms\shop\models\ShopProduct;
use skeeks\yii2\queryfilter\IQueryFilterHandler;
use v3p\aff\models\V3pShopCmsContentElement;
use v3project\yii2\productfilter\EavFiltersHandler;
use v3project\yii2\productfilter\IFiltersHandler;
use yii\base\InvalidConfigException;
use yii\base\Model;
use yii\data\DataProviderInterface;
use yii\db\ActiveQuery;
use yii\db\Expression;
use yii\db\Query;
use yii\db\QueryInterface;
use yii\helpers\ArrayHelper;
use yii\widgets\ActiveForm;

/**
 * @property float       $minValue
 * @property float       $maxValue
 * @property ActiveQuery $baseQuery
 *
 * Class AvailabilityFiltersHandler
 * @package skeeks\cms\shop\queryFilter
 */
class PriceFiltersHandler extends Model
    implements IQueryFilterHandler
{

    public $viewFile = '@skeeks/cms/shop/queryFilter/views/price-filter-hidden';
    public $viewFileVisible = '@skeeks/cms/shop/queryFilter/views/price-filter';

    /**
     * @var int
     */
    public $type_price_id;
    public $cms_content_element_ids = [];
    public $f;
    public $t;
    public $formName = 'p';
    /**
     * @var ActiveQuery
     */
    protected $_baseQuery;
    protected $_min_max_data = null;
    public function formName()
    {
        return $this->formName.$this->type_price_id;
    }
    public function init()
    {
        parent::init();

        if (!$this->type_price_id) {
            $typePrice = \Yii::$app->shop->baseTypePrice;
            if ($typePrice) {
                $this->type_price_id = $typePrice->id;
            }
        }

        if (!$this->type_price_id) {
            throw new InvalidConfigException('Need parametr price_type_id');
        }
    }
    /**
     * @return ActiveQuery
     */
    public function getBaseQuery()
    {
        return $this->_baseQuery;
    }
    /**
     * @param QueryInterface $baseQuery
     * @return $this
     */
    public function setBaseQuery(QueryInterface $baseQuery)
    {
        $this->_baseQuery = clone $baseQuery;
        return $this;
    }
    /**
     * @return array
     */
    public function attributeLabels()
    {
        return [
            'f' => 'Цена от',
            't' => 'Цена до',
        ];
    }
    public function rules()
    {
        return [
            [['f'], 'number'],
            [['t'], 'number'],
        ];
    }
    public function getMinValue()
    {
        $data = $this->_getMinMaxPriceFromQuery();
        if (isset($data[0])) {
            return $data[0];
        }

        return 0;
    }


    protected $_applied = [];
    protected $_appliedResult = null;

    /**
     * @return array
     */
    public function getApplied()
    {
        $result = [];

        if ($this->_appliedResult !== null) {
            return (array) $this->_appliedResult;
        }

        if ($this->f || $this->t) {

            $priceTitle = "";
            $priceTitleData = [];
            if ($this->f) {
                $f = \Yii::$app->formatter->asDecimal($this->f);
                $priceTitleData[] = "от <b>{$f}</b>";
            }
            if ($this->t) {
                $t = \Yii::$app->formatter->asDecimal($this->t);
                $priceTitleData[] = "до <b>{$t}</b>";
            }
            $priceTitleData[] = \Yii::$app->money->currency_symbol;
            $priceTitle = implode(" ", $priceTitleData);

            $rowData = [
                'name' => "по цене " . $priceTitle,
                'type' => "",
                'property_id' => "price",
                'value' => "",
            ];

            $result[] = $rowData;
        }

        $this->_appliedResult = $result;
        return $result;
    }

    /**
     * @return array
     */
    protected function _getMinMaxPriceFromQuery()
    {

        if ($this->_min_max_data !== null) {
            return $this->_min_max_data;
        }

        $query = clone $this->baseQuery;
        $query->orderBy = [];
        $query->groupBy = [];
        $query->with = [];
        $query->select([]);

        //Цена та же, что у фильтра и порядка. Варианты — не отдельные карточки, их цена уже в цене товара.
        self::addSelectRealPrice($query, $this->type_price_id);
        $query->andWhere(['!=', 'shopProduct.product_type', ShopProduct::TYPE_OFFER]);

        $outerQuery = (new Query())->from(['inner' => $query])->select([
            'min' => 'min(realPrice)',
            'max' => 'max(realPrice)',
        ]);
        if (!\Yii::$app->skeeks->site->shopSite->is_show_product_no_price) {
            $outerQuery->andWhere(['>', 'realPrice', 0]);
        }
        //echo $outerQuery->createCommand()->rawSql;die;
        //echo $query->createCommand()->rawSql;die;
        $data = $outerQuery->createCommand()->queryOne();

        $this->_min_max_data = [
            round((float)ArrayHelper::getValue($data, 'min'), 2),
            round((float)ArrayHelper::getValue($data, 'max'), 2),
        ];

        return $this->_min_max_data;
    }
    public function getMaxValue()
    {
        $data = $this->_getMinMaxPriceFromQuery();
        if (isset($data[1])) {
            return $data[1];
        }

        return 0;
    }
    /**
     * @param DataProviderInterface $dataProvider
     * @return $this
     */
    public function applyToDataProvider(DataProviderInterface $dataProvider)
    {
        return $this->applyToQuery($dataProvider->query);
    }

    /**
     * Цена товара в валюте сайта — realPrice: одна для фильтра, границ ползунка и порядка. У товара с вариантами это цена самого дешёвого из тех,
     * что показаны, а если у вариантов цены нет — его собственная: так же считает карточка (helpers\CheapestOffers, ShopOrder::getProductPriceHelper()).
     * Цены нет — null, товар из списка не пропадает.
     *
     * @param ActiveQuery $query
     * @param int|null $type_price_id
     * @return ActiveQuery
     */
    static public function addSelectRealPrice($query, $type_price_id = null)
    {
        if (!$type_price_id) {
            $type_price_id = \Yii::$app->shop->baseTypePrice->id;
        }

        if (!isset($query->select['realPrice'])) {
            $query->innerJoinWith('shopProduct as shopProduct');
            $query->leftJoin(['prices' => 'shop_product_price'], [
                'prices.product_id'    => new Expression('shopProduct.id'),
                'prices.type_price_id' => $type_price_id,
            ]);
            $query->leftJoin(['currency' => 'money_currency'], ['currency.code' => new Expression('prices.currency_code')]);

            $offers = self::offersPriceSql([$type_price_id]);
            $query->addSelect([
                'realPrice' => "IF(shopProduct.product_type != 'offers', (currency.course * prices.price), COALESCE({$offers}, currency.course * prices.price))",
            ]);
        }

        return $query;
    }

    /**
     * Наименьшая цена товара по нескольким типам цен, без скидок. Товар — shopProduct.
     *
     * @param int[] $typePriceIds
     * @return string
     */
    static public function lowestPriceSql(array $typePriceIds)
    {
        $types = implode(',', array_map('intval', $typePriceIds)) ?: '0';
        $offers = self::offersPriceSql($typePriceIds);

        $own = "(
            SELECT MIN(NULLIF(ownPrice.price, 0) * ownCurrency.course) FROM shop_product_price ownPrice
            INNER JOIN money_currency ownCurrency ON ownCurrency.code = ownPrice.currency_code
            WHERE ownPrice.product_id = shopProduct.id AND ownPrice.type_price_id IN ({$types})
        )";

        return "IF(shopProduct.product_type != 'offers', {$own}, COALESCE({$offers}, {$own}))";
    }

    /** Самый дешёвый вариант: включённый, с ценой, а если магазин показывает только наличие — ещё и в наличии на складах сайта. */
    static protected function offersPriceSql(array $typePriceIds)
    {
        $types = implode(',', array_map('intval', $typePriceIds)) ?: '0';
        $stockSql = '';
        if ($mode = (int)\Yii::$app->skeeks->site->shopSite->is_show_product_only_quantity) {
            $stores = ArrayHelper::map(\Yii::$app->shop->stores ?: [], 'id', 'id');
            if ($mode === 2) {
                $stores = array_merge($stores, \Yii::$app->shop->getSupplierStoreIds());
            }
            $stores = implode(',', array_map('intval', $stores)) ?: '0';
            $stockSql = "AND EXISTS (SELECT 1 FROM shop_store_product offerStock WHERE offerStock.shop_product_id = offer.id AND offerStock.quantity > 0 AND offerStock.shop_store_id IN ({$stores}))";
        }

        return "(
            SELECT MIN(offerPrice.price * offerCurrency.course) FROM shop_product offer
            INNER JOIN cms_content_element offerElement ON offerElement.id = offer.id AND offerElement.active = 'Y'
            INNER JOIN shop_product_price offerPrice ON offerPrice.product_id = offer.id AND offerPrice.type_price_id IN ({$types}) AND offerPrice.price > 0
            INNER JOIN money_currency offerCurrency ON offerCurrency.code = offerPrice.currency_code
            WHERE offer.offers_pid = shopProduct.id {$stockSql}
        )";
    }

    /**
     * @param QueryInterface $activeQuery
     * @return $this
     */
    public function applyToQuery(QueryInterface $activeQuery)
    {
        $query = $activeQuery;

        if ($this->type_price_id) {

            

            if ($this->t || $this->f) {

                self::addSelectRealPrice($activeQuery, $this->type_price_id);

            }

            if ($this->t) {
                $query->andHaving(['<=', 'realPrice', (float)$this->t]);
            }
            if ($this->f) {
                $query->andHaving(['>=', 'realPrice', (float)$this->f]);
            }
        }

        return $this;
    }

    public function render(ActiveForm $form)
    {
        return \Yii::$app->view->render($this->viewFile, [
            'form'    => $form,
            'handler' => $this,
        ]);
    }

    public function renderVisible(ActiveForm $form = null)
    {
        return \Yii::$app->view->render($this->viewFileVisible, [
            'form'    => $form,
            'handler' => $this,
        ]);
    }
}
