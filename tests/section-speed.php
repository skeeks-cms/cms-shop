<?php
/**
 * Большой раздел каталога: числа разметки одним проходом (helpers\SectionSummary) и варианты фильтра (queryFilter\ShopEavQueryFilterHandler)
 * против прямого перебора сырых строк в PHP. База стенда только читается, свой сайт не нужен.
 *
 * SECTION_SPEED_TEST=local SX_HOST=магазин.localhost php -d short_open_tag=1 tests/section-speed.php [случайных]
 * (TEST_APP_ROOT — корень приложения, TEST_SHOP_SRC — другая папка src пакета, SECTION_MANY=0 — новый разбор фильтра и в маленьких разделах)
 */
if (getenv('SECTION_SPEED_TEST') !== 'local') {
    throw new RuntimeException('Set SECTION_SPEED_TEST=local.');
}
ini_set('memory_limit', '1G');
define('ROOT_DIR', getenv('TEST_APP_ROOT') ?: '/app');
$host = getenv('SX_HOST') ?: 'localhost';
$_SERVER = ['HTTP_HOST' => $host, 'SERVER_NAME' => $host, 'REQUEST_URI' => '/', 'REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/140', 'SCRIPT_FILENAME' => ROOT_DIR.'/frontend/web/index.php', 'SCRIPT_NAME' => '/index.php', 'PHP_SELF' => '/index.php'] + $_SERVER;
require ROOT_DIR.'/vendor/skeeks/cms/bootstrap.php';
$src = getenv('TEST_SHOP_SRC') ?: dirname(__DIR__).'/src';
$many = getenv('SECTION_MANY');
spl_autoload_register(static function ($class) use ($src, $many) {
    if (strpos($class, 'skeeks\\cms\\shop\\') === 0 && is_file($file = $src.'/'.str_replace('\\', '/', substr($class, 16)).'.php')) {
        if ($many !== false && substr($class, -24) === 'ShopEavQueryFilterHandler' || $many !== false && basename($file) === 'ShopEavQueryFilterHandler.php') {
            eval('?>'.preg_replace('~const MANY_PRODUCTS = \d+~', 'const MANY_PRODUCTS = '.(int)$many, file_get_contents($file)));
        } else {
            require $file;
        }
    }
}, true, true);
$config = new Yiisoft\Config\Config(new Yiisoft\Config\ConfigPaths(ROOT_DIR, 'config'), null, [Yiisoft\Config\Modifier\RecursiveMerge::groups('web', 'web-'.ENV, 'params', 'params-web-'.ENV)], 'params-web-'.ENV);
$c = $config->get($config->has('web-'.ENV) ? 'web-'.ENV : 'web');
$c['components']['user']['enableSession'] = false;
$c['components']['cache'] = ['class' => yii\caching\ArrayCache::class];
$c['components']['log'] = ['class' => yii\log\Dispatcher::class, 'targets' => []];
new yii\web\Application($c);
Yii::$app->errorHandler->unregister();
error_reporting(E_ALL & ~E_DEPRECATED & ~E_WARNING & ~E_NOTICE);

use skeeks\cms\models\{CmsContentElement, CmsTree};
use skeeks\cms\shop\components\ShopComponent;
use skeeks\cms\shop\helpers\SectionSummary;
use skeeks\cms\shop\models\ShopCmsContentElement;
use skeeks\cms\shop\queryFilter\{AvailabilityFiltersHandler, PriceFiltersHandler, ShopEavQueryFilterHandler};

$checks = $failed = 0;
$check = static function (bool $ok, string $what) use (&$checks, &$failed) { $checks++; if (!$ok) { $failed++; if ($failed < 9) { echo "FAIL $what\n"; } } };
$db = Yii::$app->db;
$pdo = static fn ($sql) => $db->createCommand($sql)->queryAll(PDO::FETCH_NUM);
$site = Yii::$app->skeeks->site; $shop = Yii::$app->shop; $settings = $site->shopSite; $base = (int)$shop->baseTypePrice->id;
$original = [(int)$settings->is_show_product_only_quantity, (int)$settings->is_show_product_no_price];

// Сырые данные сайта: дальше всё считает PHP
$goods = [];
foreach ($pdo("SELECT e.id, e.tree_id, p.product_type, p.rating_count, p.rating_value, p.offers_pid, p.brand_id FROM cms_content_element e JOIN shop_product p ON p.id=e.id WHERE e.active='Y' AND e.cms_site_id=".(int)$site->id) as [$id, $tree, $type, $count, $value, $parent, $brand]) {
    $goods[$id] = ['tree' => (int)$tree, 'type' => $type, 'count' => $count, 'value' => $value, 'parent' => (int)$parent, 'brand' => (int)$brand, 'prices' => [], 'base' => null, 'stock' => [0 => false, 1 => false, 2 => false]];
}
foreach ($pdo('SELECT product_id, type_price_id, price FROM shop_product_price') as [$id, $type, $price]) {
    if (isset($goods[$id])) { $price > 0 and $goods[$id]['prices'][] = $price; (int)$type === $base and $goods[$id]['base'] = $price; }
}
$own = array_map(static fn ($s) => (int)$s->id, $shop->stores ?: []); $suppliers = array_map('intval', array_values($shop->getSupplierStoreIds()));
$stock = [];
foreach ($pdo('SELECT shop_product_id, shop_store_id FROM shop_store_product WHERE quantity>0') as [$id, $store]) {
    in_array((int)$store, $own, true) and $stock[$id][1] = $stock[$id][2] = true; in_array((int)$store, $suppliers, true) and $stock[$id][2] = true;
}
$children = []; $active = $goods;
foreach ($pdo("SELECT p.id, p.offers_pid, e.active FROM shop_product p JOIN cms_content_element e ON e.id=p.id WHERE p.offers_pid>0") as [$id, $parent, $on]) { $children[$parent][] = [(int)$id, $on === 'Y']; }
$offerPrices = []; foreach ($pdo('SELECT DISTINCT r.product_id FROM shop_product_price r JOIN shop_product p ON p.id=r.product_id WHERE p.offers_pid>0 AND r.price>0') as [$id]) { $offerPrices[$id] = true; }
$trees = CmsTree::find()->where(['cms_site_id' => $site->id])->indexBy('id')->all(); $paths = array_map(static fn ($t) => array_map('intval', explode('/', (string)$t->pids)), $trees);

$wanted = static function (int $section, int $quantity, int $noPrice, int $brand) use ($goods, $stock, $children, $offerPrices, $paths): array {
    return array_filter($goods, static function ($g, $id) use ($section, $quantity, $noPrice, $brand, $stock, $children, $offerPrices, $paths) {
        if (!in_array($section, $paths[$g['tree']] ?? [], true) || ($brand && $g['brand'] !== $brand)) { return false; }
        if ($quantity) { $has = isset($stock[$id][$quantity]); foreach ($children[$id] ?? [] as [$child]) { $has = $has || isset($stock[$child][$quantity]); } if (!$has) { return false; } }
        if (!$noPrice && !$g['prices']) { if ($g['type'] !== 'offers') { return false; } foreach ($children[$id] ?? [] as [$child, $on]) { if ($on && isset($offerPrices[$child])) { return true; } } return false; }
        return true;
    }, ARRAY_FILTER_USE_BOTH);
};
$brute = static function (array $list): array {
    $offers = array_filter($list, static fn ($g) => in_array($g['type'], ['simple', 'offer'], true));
    if (!$offers) { return []; }
    $sum = static fn ($name) => array_sum(array_map('floatval', array_filter(array_column($offers, $name), 'is_numeric')));
    $bases = array_filter(array_column($list, 'base'), static fn ($p) => $p !== null); $paid = array_filter($bases, static fn ($p) => $p > 0); $values = array_filter(array_column($offers, 'value'), 'is_numeric');
    $r = ['offerCount' => count($offers), 'highPrice' => $bases ? (float)max($bases) : null, 'lowPrice' => $paid ? (float)min($paid) : null, 'reviewCount' => $sum('count')];
    if ($r['reviewCount'] > 0) { $r['ratingValue'] = round($sum('value') / $r['offerCount'], 4); }
    return $r + ['worsRating' => $values ? (float)min($values) : null, 'bestRating' => $values ? (float)max($values) : null];
};
$near = static fn ($a, $b) => $a === null || $b === null ? $a === $b : abs((float)$a - (float)$b) < 0.0002;
$query = static function (CmsTree $tree, int $quantity, int $noPrice, int $brand) use ($settings, $shop) {
    $settings->is_show_product_no_price = $noPrice;
    $q = ShopCmsContentElement::find()->cmsSite()->active()->select([ShopCmsContentElement::tableName().'.*'])->innerJoinWith('shopProduct')->with('image');
    $q->cmsTree($tree, true, false)->groupBy(ShopCmsContentElement::tableName().'.id');
    $plain = clone $q; $shop->filterByPriceContentElementQuery($q);
    $brand and $q->andWhere(['shopProduct.brand_id' => $brand]);
    $handler = new AvailabilityFiltersHandler(); $handler->value = $quantity; $handler->applyToQuery($q);

    return [$q, $plain];
};
$summary = static function (CmsTree $tree, int $quantity, int $noPrice, int $brand) use ($query, $wanted, $brute, $near, $check) {
    [$q] = $query($tree, $quantity, $noPrice, $brand);
    $list = $wanted((int)$tree->id, $quantity, $noPrice, $brand); $want = $brute($list); $where = "раздел $tree->id, наличие $quantity, без цены $noPrice, бренд $brand";
    Yii::$app->cache->flush();
    $got = ShopComponent::getAgregateCategoryData($q, $tree, [], "$quantity$brand");
    $check(array_keys($got) === array_keys($want), "$where: состав чисел ".json_encode($got));
    foreach ($want as $name => $value) { $check($near($got[$name] ?? null, $value), "$where: $name ".json_encode([$got[$name] ?? null, $value])); }
    $check(!$got || is_int($got['offerCount']), "$where: вид числа");
    $total = count(array_filter($list, static fn ($g) => $g['type'] !== 'offer'));
    $check(SectionSummary::totalOf($q) === $total, "$where: товаров в списке ".json_encode([SectionSummary::totalOf($q), $total]));
    [$again] = $query($tree, $quantity, $noPrice, $brand);
    if ($got) { // из кеша — те же числа, но без числа товаров: оно могло устареть
        $check(ShopComponent::getAgregateCategoryData($again, $tree, [], "$quantity$brand") === $got && SectionSummary::totalOf($again) === null, "$where: из кеша числа те же, число товаров не выдаётся");
    }
    $price = [mt_rand(0, 3) * 700, mt_rand(4, 30) * 700]; [$q] = $query($tree, $quantity, $noPrice, $brand); $handler = new PriceFiltersHandler(['baseQuery' => clone $q]); [$handler->f, $handler->t] = $price; $handler->applyToQuery($q);
    $got = ShopComponent::getAgregateCategoryData($q, $tree, ['x' => 1], $quantity); $count = clone $q; Yii::$app->shop->filterByTypeContentElementQuery($count); $select = [ShopCmsContentElement::tableName().'.id']; isset($count->select['realPrice']) and $select['realPrice'] = $count->select['realPrice'];
    $old = (int)$count->select($select)->limit(-1)->offset(-1)->orderBy([])->count('*');
    $check(array_keys($got) === ['offerCount'] && SectionSummary::totalOf($q) === $old, "$where, цена ".implode('–', $price).': товаров '.json_encode([SectionSummary::totalOf($q), $old]));

    return count($want);
};
$filter = static function (CmsTree $tree) use ($query, $wanted, $pdo, $check, $settings) {
    [, $plain] = $query($tree, 0, 1, 0);
    $handler = new ShopEavQueryFilterHandler(['baseQuery' => $plain]); $properties = $handler->getRPQuery(); $handler->initRPByQuery($properties); $list = $handler->getElementIds();
    $ids = array_flip(array_map('intval', is_array($list) ? $list : [])); $check(!array_diff_key($ids, $wanted((int)$tree->id, 0, 1, 0)) && count($ids) === count($wanted((int)$tree->id, 0, 1, 0)), "раздел $tree->id: товары фильтра");
    $has = $range = []; $types = [];
    foreach ($properties->all() as $property) { $types[(int)$property->id] = $property->property_type; }
    foreach ($ids ? $pdo('SELECT c.element_id, c.property_id, c.value_enum_id, c.value_enum, n.value FROM cms_content_element_property c LEFT JOIN cms_content_property_enum n ON n.id=c.value_enum_id AND n.property_id=c.property_id WHERE c.element_id BETWEEN '.min(array_keys($ids)).' AND '.max(array_keys($ids))) : [] as [$id, $property, $enum, $number, $label]) {
        if (!isset($ids[(int)$id])) { continue; }
        if (($types[$property] ?? '') === 'L' && $enum > 0 && $label !== null) { $has[$property][(int)$enum] = $label; }
        if (($types[$property] ?? '') === 'N' && $number !== null) { $range[$property][] = (float)$number; }
    }
    $n = 0;
    foreach ($properties->all() as $property) {
        if ($property->property_type === 'L') {
            $got = $handler->getOprionsByRp($property) ?: []; $want = $has[$property->id] ?? []; $n += count($want); $order = array_keys($got); ksort($got); ksort($want);
            $check($got === $want, "раздел $tree->id, характеристика $property->id: ".json_encode([array_diff_key($got, $want), array_diff_key($want, $got)], 256));
            $sorted = $order ? array_map('intval', array_column($pdo('SELECT id FROM cms_content_property_enum WHERE id IN ('.implode(',', $order).') ORDER BY value, id'), 0)) : [];
            $check(count($ids) < ShopEavQueryFilterHandler::MANY_PRODUCTS || $order === $sorted, "раздел $tree->id, характеристика $property->id: порядок");
        } elseif ($property->property_type === 'N' && isset($range[$property->id])) {
            $n++; $check((float)$handler->getMinValue($property) === min($range[$property->id]) && (float)$handler->getMaxValue($property) === max($range[$property->id]), "раздел $tree->id, число $property->id: границы ".json_encode([$handler->getMinValue($property), $handler->getMaxValue($property), min($range[$property->id]), max($range[$property->id])]));
        }
    }

    return $n;
};
mt_srand(20270101); $numbers = $values = 0; $brands = array_values(array_unique(array_filter(array_column($goods, 'brand'))));
$busy = array_values(array_filter($trees, static fn ($t) => $t->level > 0 && $wanted((int)$t->id, 0, 1, 0)));
usort($busy, static fn ($a, $b) => count($wanted((int)$b->id, 0, 1, 0)) <=> count($wanted((int)$a->id, 0, 1, 0))); $busy = array_slice($busy, 0, 24);
// Общий кеш: у другого наличия и у магазина, который показывает товары без цены, числа свои — в обоих порядках
foreach ([[0, 2], [2, 0]] as $order) {
    Yii::$app->cache->flush();
    foreach ($order as $quantity) { foreach ([0, 1] as $noPrice) { [$q] = $query($busy[0], $quantity, $noPrice, 0); $got = ShopComponent::getAgregateCategoryData($q, $busy[0], [], $quantity); $want = $brute($wanted((int)$busy[0]->id, $quantity, $noPrice, 0)); $check(($got['offerCount'] ?? null) === ($want['offerCount'] ?? null), "общий кеш, наличие $quantity, без цены $noPrice: ".json_encode([$got['offerCount'] ?? null, $want['offerCount'] ?? null])); } }
}
foreach ($busy as $tree) { $numbers += $summary($tree, $original[0], $original[1], 0); $values += $filter($tree); }
for ($i = (int)($argv[1] ?? 40); $i > 0; $i--) { $numbers += $summary($busy[array_rand($busy)], mt_rand(0, 2), mt_rand(0, 1), $brands && !mt_rand(0, 2) ? $brands[array_rand($brands)] : 0); }
// Нулевая цена — не цена «от». Своих таких товаров в магазине может не быть: на миг в транзакции с откатом
$list = array_filter($wanted((int)$busy[0]->id, $original[0], 1, 0), static fn ($g) => $g['base'] !== null && $g['type'] === 'simple');
if ($zero = array_slice(array_keys($list), 0, 3)) {
    $settings->is_show_product_no_price = 1; $transaction = $db->beginTransaction();
    $db->createCommand()->update('shop_product_price', ['price' => 0], ['product_id' => $zero, 'type_price_id' => $base])->execute();
    [$q] = $query($busy[0], $original[0], 1, 0); Yii::$app->cache->flush(); $got = ShopComponent::getAgregateCategoryData($q, $busy[0], [], $original[0]); $transaction->rollBack();
    $all = $wanted((int)$busy[0]->id, $original[0], 1, 0); foreach ($zero as $id) { $all[$id]['base'] = '0.00'; } $want = $brute($all);
    $check($near($got['lowPrice'] ?? null, $want['lowPrice'] ?? null) && $near($got['highPrice'] ?? null, $want['highPrice'] ?? null), 'нулевая цена: '.json_encode([$got, $want]));
}
echo ($failed ? 'FAIL' : 'OK').": $host, ".$db->createCommand('SELECT VERSION()')->queryScalar().", проверок $checks, не прошло $failed (разделов ".count($busy).", чисел $numbers, значений фильтра $values)\n";
exit($failed || $checks < 20 ? 1 : 0);
