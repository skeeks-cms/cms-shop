<?php

namespace skeeks\cms\shop\blocks;

use skeeks\cms\measure\models\CmsMeasure;
use skeeks\cms\models\CmsContentPropertyEnum;
use skeeks\cms\money\models\MoneyCurrency;
use skeeks\cms\shop\components\ShopComponent;
use skeeks\cms\shop\models\ShopBrand;
use skeeks\cms\shop\models\ShopCmsContentElement;
use skeeks\cms\shop\models\ShopDiscount;
use skeeks\cms\shop\models\ShopProduct;
use skeeks\cms\shop\models\ShopProductPrice;
use skeeks\cms\shop\models\ShopStoreProduct;
use yii\caching\TagDependency;
use yii\db\Query;
use yii\helpers\Json;

/**
 * Подпись товаров блока: содержимое всего, от чего зависят цена, наличие и кнопка карточки. Сверяется при каждом показе, поэтому правка мимо моделей —
 * обмен, прямой запрос, консоль — видна сразу.
 *
 * Настройки, типы цен, скидки и курс берутся из памяти запроса, той же, что прочтёт расчёт. Строки товаров, цен и остатков — из базы:
 * при сборке подпись и расчёт читают их на одном снимке.
 */
final class ProductSignature
{
    /** Поля записи, которых карточка не показывает и которые меняются сами. Условие скидки по такому полю подписать нечем. */
    private const SKIP = [
        'updated_at', 'updated_by', 'show_counter', 'show_counter_start', 'description_short', 'description_full', 'description_short_type', 'description_full_type',
        'meta_title', 'meta_description', 'meta_keywords', 'supplier_external_jsondata', 'measure_matches_jsondata',
    ];

    private string $common;
    private bool $isTrees = false;
    /** @var array<string, true> валюты, в которые переводит сам расчёт */
    private array $codes;

    /** Почему подписать нельзя ни один список этого посетителя. */
    private ?string $why = null;

    public function __construct(private ShopComponent $shop, PriceSet $set)
    {
        $money = \Yii::$app->money;
        $formatter = \Yii::$app->formatter;
        $this->codes = [(string)$money->currencyCode => true];
        $discounts = [];
        foreach ($set->discounts as $discount) {
            $discounts[] = [array_diff_key($discount->attributes, array_flip(self::SKIP)), array_map(fn ($type) => (int)$type->id, $discount->typePrices)];
            $discount->value_type == ShopDiscount::VALUE_TYPE_F && $this->codes['RUB'] = true;
            if ($discount->conditions && !$this->isConditionSigned($discount->conditions)) {
                $this->why = 'условие скидки смотрит на то, чего нет в подписи';
            }
        }
        $this->common = serialize([
            array_map(fn ($site) => $site->shopSite->attributes, [\Yii::$app->skeeks->site, \Yii::$app->cms->cmsSite]),
            $money->currency_symbol, $formatter->locale, $formatter->numberFormatterSymbols, array_keys($this->codes),
            $shop->baseTypePrice ? (int)$shop->baseTypePrice->id : null, $discounts,
        ]);
    }

    /**
     * Ядро помнит настройки магазина до восьми часов. Изменённые мимо модели, они разошлись бы с базой: память обновляется до расчёта.
     */
    public static function refreshSettings(): bool
    {
        // Раз на страницу, сколько бы блоков магазина на ней ни стояло: страница — это компонент siteBlocks.
        static $seen = null;
        $page = \Yii::$app->get('siteBlocks', false);
        if ($page && $seen && $seen->get() === $page) {
            return true;
        }
        $seen = $page ? \WeakReference::create($page) : null;
        $row = false;
        $sites = [\Yii::$app->skeeks->site, \Yii::$app->cms->cmsSite];
        foreach ($sites[0] === $sites[1] ? [$sites[0]] : $sites as $site) {
            if (!$settings = $site->shopSite) {
                continue;
            }
            $row = $row ?: (new Query)->from($settings::tableName())->where(['id' => $settings->id])->one($settings::getDb());
            foreach ($row ?: [] as $name => $value) {
                if ($settings->hasAttribute($name) && (string)($old = $settings->getOldAttribute($name)) !== (string)$value && (string)$old !== (string)$settings::getTableSchema()->getColumn($name)->phpTypecast($value)) {
                    $settings->refresh();
                    \Yii::$app->cache && TagDependency::invalidate(\Yii::$app->cache, [$settings->getTableCacheTag()]);
                    break;
                }
            }
        }

        return true;
    }

    /**
     * @param int[] $ids
     * @param bool $isLabels показывает ли шаблон метки
     * @param bool $isBrand и бренд
     * @param int[] $named названные в блоке номера: среди них могут быть и те, что сейчас не показаны
     * @param string|null $why почему подписи нет
     */
    public function of(array $ids, bool $isLabels, bool $isBrand, array $named, ?string &$why): ?string
    {
        $all = array_values(array_unique(array_merge($ids, $named)));
        if (($why = $this->why) !== null) {
            return null;
        }
        if (!$all) {
            return md5($this->common);
        }
        $rows = $this->rows($all, true);
        $shown = array_flip($ids);
        foreach ($rows as $row) {
            if ($row['is_adult'] && isset($shown[$row['id']])) {
                $why = 'в списке товар 18+';

                return null;
            }
        }
        $products = array_values(array_unique(array_map('intval', array_merge($all, array_column($rows, 'id')))));
        $chain = $this->chain($rows, $shown);
        $db = ShopProduct::getDb();
        $prices = $db->createCommand('SELECT product_id, type_price_id, price, currency_code, c.course FROM '.ShopProductPrice::tableName().' p LEFT JOIN '.MoneyCurrency::tableName()
            .' c ON c.code = currency_code WHERE product_id IN ('.implode(',', $products).') ORDER BY product_id, p.id')->queryAll(\PDO::FETCH_NUM);
        $stock = $db->createCommand('SELECT shop_product_id, shop_store_id, quantity FROM '.ShopStoreProduct::tableName().' WHERE shop_product_id IN ('.implode(',', $products).') ORDER BY shop_product_id, id')->queryAll(\PDO::FETCH_NUM);
        $codes = $this->codes + array_fill_keys(array_column($prices, 3), true);
        ksort($codes);
        // Курс — дважды: дешёвый вариант выбирает запрос, а сумму переводит память. Они могли прочесть его в разное время.
        // Валюта одна — память ничего не переводит.
        $parts = [$this->common, $ids, $rows, $chain, $prices, $stock, count($codes) > 1 ? array_map(fn ($code) => MoneyCurrency::getByCode((string)$code)?->course, array_keys($codes)) : null];
        $elements = array_merge($products, array_column($chain, 'id'));
        if ($this->isTrees) {
            $parts[] = (new Query)->select(['element_id', 'tree_id'])->from('{{%cms_content_element_tree}}')->where(['element_id' => $elements])->orderBy(['id' => SORT_ASC])->all($db);
        }
        if ($isLabels && ($label = $this->shop->cmsContentPropertyStiker)) {
            $parts[] = [(int)$label->id, $label->code];
            $parts[] = (new Query)->select(['v.element_id', 'v.value', 'v.value_enum', 'e.value AS text', 'e.code', 'e.color', 'e.priority'])->from(['v' => '{{%cms_content_element_property}}'])
                ->leftJoin(['e' => CmsContentPropertyEnum::tableName()], 'e.id = v.value_enum')
                ->where(['v.element_id' => $elements, 'v.property_id' => $label->id])->orderBy(['v.id' => SORT_ASC])->all($db);
        }
        if ($isBrand && ($brands = array_unique(array_filter(array_column($rows, 'brand_id'))))) {
            $parts[] = (new Query)->select(['id', 'name', 'code', 'is_active', 'logo_image_id'])->from(ShopBrand::tableName())->where(['id' => $brands])->orderBy(['id' => SORT_ASC])->all($db);
        }

        return md5(serialize($parts));
    }

    /** Записи вместе с товаром и единицей; с вариантами — одним запросом. */
    private function rows(array $ids, bool $isOffers): array
    {
        static $columns = [];
        $columns[0] ??= implode(', ', [
            ...array_map(fn ($name) => "e.`$name`", self::columns(ShopCmsContentElement::class)),
            ...array_map(fn ($name) => "p.`$name`", array_diff(self::columns(ShopProduct::class), self::columns(ShopCmsContentElement::class))), 'm.symbol',
        ]);
        $list = implode(',', array_map('intval', $ids));
        $from = "SELECT {$columns[0]} FROM ".ShopCmsContentElement::tableName().' e LEFT JOIN '.ShopProduct::tableName().' p ON p.id = e.id LEFT JOIN '.CmsMeasure::tableName().' m ON m.code = p.measure_code WHERE ';
        $rows = ShopProduct::getDb()->createCommand($isOffers ? "($from e.id IN ($list)) UNION ALL ($from p.offers_pid IN ($list))" : "$from e.id IN ($list)")->queryAll();
        // Порядок строк у базы свой, а подписи он безразличен.
        usort($rows, fn ($a, $b) => $a['id'] <=> $b['id']);

        return $rows;
    }

    /** Чьи название, фото и метки показывает карточка: главный товар, товар главного варианта и главный уже у него. */
    private function chain(array $rows, array $shown): array
    {
        $chain = [];
        $known = array_fill_keys(array_column($rows, 'id'), true);
        $level = array_filter($rows, fn ($row) => isset($shown[$row['id']]));
        for ($depth = 0; $depth < 4 && $level; $depth++) {
            $next = [];
            foreach ($level as $row) {
                foreach ([$row['main_cce_id'], $row['product_type'] === ShopProduct::TYPE_OFFER ? $row['offers_pid'] : null] as $id) {
                    $id && !isset($known[$id]) && $next[(int)$id] = $known[$id] = true;
                }
            }
            $level = $next ? $this->rows(array_keys($next), false) : [];
            $chain = array_merge($chain, $level);
        }

        return $chain;
    }

    /** @return string[] */
    private static function columns(string $class): array
    {
        return array_values(array_diff($class::getTableSchema()->getColumnNames(), self::SKIP));
    }

    /** Поля, на которые смотрит условие скидки: подписаны только столбцы записи и товара и дополнительные разделы. */
    private function isConditionSigned(string $conditions): bool
    {
        try {
            $rules = [Json::decode($conditions)];
        } catch (\Exception $e) {
            return true; // Расчёт такое условие тоже не читает.
        }
        while ($rules) {
            $rule = array_pop($rules);
            if (!is_array($rule)) {
                return false;
            }
            array_push($rules, ...array_values((array)($rule['rules'] ?? [])));
            $field = $rule['field'] ?? '';
            if (!is_string($field)) {
                return false;
            }
            foreach (['element.' => ShopCmsContentElement::class, 'shop.' => ShopProduct::class] as $prefix => $class) {
                if (str_contains($field, $prefix)) {
                    $name = str_replace($prefix, '', $field);
                    if ($class === ShopCmsContentElement::class && $name === 'treeIds') {
                        $this->isTrees = true;
                    } elseif (!in_array($name, self::columns($class), true)) {
                        return false;
                    }
                    break;
                }
            }
        }

        return true;
    }
}
