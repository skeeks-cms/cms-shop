<?php

namespace skeeks\cms\shop\helpers;

use skeeks\cms\shop\components\ShopComponent;
use skeeks\cms\shop\models\ShopProduct;
use yii\db\ActiveQuery;
use yii\db\Query;

/**
 * Числа раздела каталога одним проходом по его товарам: сколько их в списке, сколько предложений, цены «от» и «до», оценки.
 *
 * Раньше каждое число считалось отдельным запросом, и каждый заново перебирал весь раздел. Ответы те же до последнего знака: данные лежат в кеше
 * сутками, и прежние с новыми обязаны сочетаться. Запрос, который сложнее условий и соединений (отбор по цене, DISTINCT, UNION), сводкой не считается.
 */
final class SectionSummary
{
    /** @var \WeakMap<ActiveQuery, int>|null товаров в списке по запросам этой страницы */
    private static ?\WeakMap $totals = null;

    /** @var array<string, mixed> числа для разметки и шаблонов SEO — в том же порядке и того же вида, что у getAgregateCategoryData() */
    public array $data = [];

    /**
     * Сколько товаров в списке и сколько предложений. Отбор по цене (HAVING по realPrice) допустим.
     *
     * @return array{0: int, 1: int}|null null — запрос не разобран, считайте по-прежнему
     */
    public static function counts(ActiveQuery $q): ?array
    {
        if (!self::isPlain($q)) {
            return null;
        }
        $row = (new Query())->select(['total' => "SUM([[type]] <> '".ShopProduct::TYPE_OFFER."')", 'offers' => self::ofOffers('1')])
            ->from(['p' => self::products($q, [])])->one($q->modelClass::getDb());

        self::remember($q, $row);

        return [(int)$row['total'], (int)$row['offers']];
    }

    /** Все числа раздела. @return self|null null — считайте по-прежнему */
    public static function of(ActiveQuery $q, int $typePriceId): ?self
    {
        if ($q->having || !self::isPlain($q)) {
            return null;
        }
        $row = (new Query())->select([
            'total'        => "SUM([[type]] <> '".ShopProduct::TYPE_OFFER."')",
            'offers'       => self::ofOffers('1'),
            'high'         => 'MAX([[base]].[[price]])',
            'low'          => 'MIN(CASE WHEN [[base]].[[price]] > 0 THEN [[base]].[[price]] END)',
            'reviews'      => self::ofOffers('[[rating_count]]'),
            'rating'       => self::ofOffers('[[rating_value]]'),
            'worst'        => self::ofOffers('[[rating_value]]', 'MIN'),
            'best'         => self::ofOffers('[[rating_value]]', 'MAX'),
        ])
            ->from(['p' => self::products($q, ['rating_count' => 'shopProduct.rating_count', 'rating_value' => 'shopProduct.rating_value'])])
            // Цена этого вида у товара одна: unique_product_priceType. Строк больше не становится, суммы верны.
            ->leftJoin(['base' => '{{%shop_product_price}}'], ['and', '[[base]].[[product_id]] = [[p]].[[id]]', ['base.type_price_id' => $typePriceId]])
            ->one($q->modelClass::getDb());

        $result = new self();
        self::remember($q, $row);
        $offers = (int)$row['offers'];
        if (!$offers) {
            return $result;
        }
        $result->data = ['offerCount' => $offers, 'highPrice' => $row['high'], 'lowPrice' => $row['low'], 'reviewCount' => $row['reviews']];
        if ($row['reviews'] > 0) {
            $result->data['ratingValue'] = round($row['rating'] / $offers, 4);
        }
        $result->data += ['worsRating' => $row['worst'], 'bestRating' => $row['best']];

        return $result;
    }

    /** По одной строке на товар: соединения с ценами и складами размножают строки. */
    private static function products(ActiveQuery $q, array $columns): ActiveQuery
    {
        $products = clone $q;
        $products->with = [];
        $select = ['id' => 'shopProduct.id', 'type' => 'shopProduct.product_type'] + $columns;
        if ($products->having && isset($products->select['realPrice'])) {
            $select['realPrice'] = $products->select['realPrice'];
        }

        return $products->select($select)->groupBy(['shopProduct.id'])->orderBy([])->limit(-1)->offset(-1);
    }

    /** Свёртка только по тем, у кого своя цена: простые товары и варианты, но не товар-обёртка. */
    private static function ofOffers(string $what, string $how = 'SUM'): string
    {
        return "$how(CASE WHEN [[type]] IN ('".ShopProduct::TYPE_SIMPLE."', '".ShopProduct::TYPE_OFFER."') THEN $what END)";
    }

    private static function isPlain(ActiveQuery $q): bool
    {
        return !$q->distinct && !$q->union && !$q->withQueries && !$q->sql && !$q->emulateExecution && $q->primaryModel === null && !($q->having && !isset($q->select['realPrice']));
    }

    /**
     * Сколько товаров покажет список по этому запросу, если числа раздела только что посчитаны: второй раз раздел не перебирается.
     * Взятые из кеша числа сюда не попадают — они могут быть вчерашними. Спрашивать до filterByTypeContentElementQuery().
     *
     * @return int|null null — посчитайте сами
     */
    public static function totalOf(ActiveQuery $q): ?int
    {
        $isOurs = (new \ReflectionMethod(\Yii::$app->shop, 'filterByTypeContentElementQuery'))->getDeclaringClass()->getName() === ShopComponent::class;

        return $isOurs ? self::$totals[$q] ?? null : null;
    }

    private static function remember(ActiveQuery $q, array $row): void
    {
        self::$totals ??= new \WeakMap();
        self::$totals[$q] = (int)$row['total'];
    }
}
