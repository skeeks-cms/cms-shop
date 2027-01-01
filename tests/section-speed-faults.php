<?php
/**
 * Намеренные поломки ускорения каталога: каждую обязано заметить своё испытание, а контрольный прогон без поломки — пройти.
 * SECTION_SPEED_TEST=local TEST_APP_ROOT=/app SX_HOSTS=большой.localhost,с-вариантами.localhost [SX_ROOTS=/app,/app] php tests/section-speed-faults.php
 * Второй магазин — для поломок, видимых только у товаров с вариантами.
 */
if (getenv('SECTION_SPEED_TEST') !== 'local') {
    throw new RuntimeException('Set SECTION_SPEED_TEST=local.');
}
$S = 'helpers/SectionSummary.php'; $F = 'queryFilter/ShopEavQueryFilterHandler.php'; $T = 'helpers/TopProductsDataProvider.php';
$faults = [
    ['контроль, большой', 0, $S, 'class', 'class'], ['контроль, варианты', 1, $S, 'class', 'class'], ['контроль, слайдер', 2, $T, 'class', 'class'],
    ['товар посчитан по строкам соединений', 0, $S, "->groupBy(['shopProduct.id'])", "->groupBy(['shopProduct.id', 'ownPriceFilter.id'])"],
    ['нулевая цена стала ценой «от»', 0, $S, '[[base]].[[price]] > 0 THEN', '[[base]].[[price]] >= 0 THEN'],
    ['цена «от» — наибольшая', 0, $S, "'MIN(CASE WHEN [[base]]", "'MAX(CASE WHEN [[base]]"],
    ['цены любого вида', 0, $S, ", ['base.type_price_id' => \$typePriceId]]", ']'],
    ['товар-обёртка считается предложением', 1, $S, "IN ('\".ShopProduct::TYPE_SIMPLE", "IN ('offers', '\".ShopProduct::TYPE_SIMPLE"],
    ['варианты попали в число товаров', 1, $S, "SUM([[type]] <> '\".ShopProduct::TYPE_OFFER.\"')\",\n            'offers'", "COUNT(*) + 1\",\n            'offers'"],
    ['оценки: худшая и лучшая местами', 0, $S, "'worst'        => self::ofOffers('[[rating_value]]', 'MIN')", "'worst'        => self::ofOffers('[[rating_value]]', 'MAX')"],
    ['средняя оценка без округления', 0, $S, "round(\$row['rating'] / \$offers, 4)", "round(\$row['rating'] / \$offers, 1)"],
    ['отбор по цене забыт', 0, $S, "if (\$products->having && isset(\$products->select['realPrice'])) {", 'if ($products->having = null) {'],
    ['число товаров из кеша чисел', 0, 'components/ShopComponent.php', "if (\$result = \\Yii::\$app->cache->get(\$cacheName)) {", "if (\$result = \\Yii::\$app->cache->get(\$cacheName)) { SectionSummary::counts(\$q);"],
    ['забыта зависимость кеша: наличие', 0, 'components/ShopComponent.php', '$model->id."_".\\Yii::$app->id."_".$availableFilter', '$model->id."_".\\Yii::$app->id'],
    ['варианты со всех разделов', 0, $F, "->andWhere('ccep.property_id = enum.property_id')\n                ->andWhere(['ccep.element_id' => \$ids])", "->andWhere('ccep.property_id = enum.property_id')"],
    ['варианты по номеру, а не по алфавиту', 0, $F, "orderBy(['enum.value' => SORT_ASC, ", 'orderBy(['],
    ['не все товары раздела', 0, $F, "array_map('intval', \$ids) : null", "array_slice(array_map('intval', \$ids), 0, 300) : null"],
    ['границы чисел местами', 0, $F, "'max' => new Expression('MAX(", "'max' => new Expression('MIN("],
    ['границы чисел по всему каталогу', 0, $F, "->andWhere(['ccep.element_id' => \$ids])->andWhere(['ccep.property_id' => \$properties])", "->andWhere(['ccep.property_id' => \$properties])"],
    ['слайдер: равные по убыванию номера', 2, $T, '(int)$query->limit, SORT_ASC', '(int)$query->limit, SORT_DESC'],
    ['слайдер: граница забыта', 2, $T, "[[\$name => \$border], [", "[[\$name => -1], ["],
    ['слайдер: пустые раньше непустых', 2, $T, "\$border === null ? ['not', [\$name => null]]", "\$border === null ? [\$name => null]"],
    ['слайдер: порядок выбранных потерян', 2, $T, "return \$place[\$a->id] <=> \$place[\$b->id];", "return \$a->id <=> \$b->id;"],
    ['слайдер: чужие товары с границы', 2, $T, '(clone $query)->select($select)', '(new \\skeeks\\cms\\query\\CmsContentElementActiveQuery(ShopCmsContentElement::class))->select($select)'],
];
[$big, $offers] = explode(',', getenv('SX_HOSTS') ?: 'localhost,localhost'); $src = dirname(__DIR__).'/src'; $root = sys_get_temp_dir().'/section-faults-'.getmypid(); $roots = explode(',', getenv('SX_ROOTS') ?: str_repeat((getenv('TEST_APP_ROOT') ?: '/app').',', 2)); $jobs = []; $missed = $n = 0;
foreach ($faults as $i => [$name, $kind, $file, $from, $to]) {
    if (($only = getenv('SX_ONLY')) && !preg_match("~$only~u", $name)) { continue; }
    $code = file_get_contents("$src/$file"); $code = str_replace("\r\n", "\n", $code);
    if (substr_count($code, $from) < 1) { echo "НЕТ МЕСТА $name\n"; $missed++; continue; }
    exec('mkdir -p '.escapeshellarg("$root/$i").' && cp -r '.escapeshellarg($src).' '.escapeshellarg("$root/$i/src"));
    $at = strpos($code, $from); file_put_contents("$root/$i/src/$file", substr_replace($code, $to, $at, strlen($from)));
    $jobs[] = [$name, $from === $to, [$kind === 2 ? 'product-card-relations.php' : 'section-speed.php 12', $kind === 1 ? $offers : $big, "$root/$i/src", $roots[$kind === 1 ? 1 : 0]]];
}
foreach (array_chunk($jobs, (int)(getenv('SX_PARALLEL') ?: 6)) as $part) {
    $run = [];
    foreach ($part as [$name, $control, [$test, $host, $dir, $app]]) {
        $env = ['SECTION_SPEED_TEST' => 'local', 'PRODUCT_CARD_TEST' => 'local', 'SX_HOST' => $host, 'TEST_SHOP_SRC' => $dir, 'TEST_APP_ROOT' => $app] + getenv();
        $run[] = [$name, $control, proc_open('php -d short_open_tag=1 '.__DIR__."/$test 2>&1", [1 => ['file', "$dir.log", 'w']], $pipes, null, $env), "$dir.log"];
    }
    foreach ($run as [$name, $control, $process, $log]) {
        $code = proc_close($process); $text = file_get_contents($log); preg_match('~^(FAIL|.*(?:Error|Exception|RuntimeException)).*$~m', $text, $m); $n++;
        $named = (bool)preg_match('~^FAIL |RuntimeException|слайдер, ~m', $text);
        $good = $control ? $code === 0 : $code !== 0 && $named; $good or $missed++;
        echo $good ? ($control ? 'верно    ' : 'ЗАМЕЧЕНО ') : 'НЕ ЗАМЕЧЕНО ', $name, ' -> ', mb_substr(trim($m[0] ?? substr($text, -160)), 0, 220), "\n";
    }
}
exec('rm -rf '.escapeshellarg($root)); echo "прогонов $n, не так $missed\n"; exit($missed ? 1 : 0);
