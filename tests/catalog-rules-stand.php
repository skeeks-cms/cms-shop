<?php
/**
 * Правила каталога: какие товары показаны, сколько их, по какой цене и в каком порядке — одинаково в разделе, поиске, бренде, коллекции и на странице брендов.
 * Настоящие страницы двух своих магазинов стенда. Пишет в базу и чистит кеш сайта: только на одноразовом стенде.
 *
 *   CATALOG_RULES_TEST=disposable CATALOG_RULES_ROOT=/app/new CATALOG_RULES_SERVER=127.0.0.1:8011 php tests/catalog-rules-stand.php [испытание]
 *   CATALOG_RULES_HEADER='X-Old: 1' — с этим заголовком отвечает другая копия сайта
 */
if (getenv('CATALOG_RULES_TEST') !== 'disposable') {
    throw new RuntimeException('Set CATALOG_RULES_TEST=disposable.');
}
$db = new PDO(getenv('CATALOG_RULES_DSN') ?: 'mysql:host=db;dbname=skeeks_local;charset=utf8mb4', getenv('CATALOG_RULES_USER') ?: 'skeeks', getenv('CATALOG_RULES_PASSWORD') ?: 'skeeks', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$data = (require __DIR__.'/catalog-rules-seed.php')($db);
$p = $data['p'];
$site = $data['sites']['pravila'];
$server = getenv('CATALOG_RULES_SERVER') ?: '127.0.0.1:8011';
$root = getenv('CATALOG_RULES_ROOT') ?: '/app/new';

$flush = static fn () => exec('rm -rf '.escapeshellarg($root.'/frontend/runtime/cache').' 2>/dev/null');
$set = static function (array $values) use ($db, $site, $flush): void {
    $values += ['is_show_product_no_price' => 1, 'is_show_product_only_quantity' => 0, 'is_show_prices' => 1];
    $db->exec('UPDATE shop_site SET '.implode(', ', array_map(static fn ($name, $value) => "$name = ".(int)$value, array_keys($values), $values))." WHERE id = {$site['id']}");
    $flush();
};
$theme = static function (array $config) use ($db, $site, $flush): void {
    $db->prepare("UPDATE cms_theme SET config = ? WHERE cms_site_id = {$site['id']}")->execute([serialize(['logo' => ''] + $config)]);
    $flush();
};
$get = static function (string $url, string $pjax = '', string $host = 'pravila') use ($server): array {
    $headers = array_filter([getenv('CATALOG_RULES_HEADER')]);
    if ($pjax !== '') {
        array_push($headers, 'X-Requested-With: XMLHttpRequest', 'X-Pjax: true', "X-Pjax-Container: #$pjax");
    }
    $curl = curl_init("http://$host.localhost$url");
    curl_setopt_array($curl, [CURLOPT_CONNECT_TO => ["$host.localhost:80:$server"], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $headers, CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/140']);
    $html = (string)curl_exec($curl);

    return [curl_getinfo($curl, CURLINFO_HTTP_CODE), $html];
};
/** Номера товаров списка, по порядку. */
$list = static fn (string $html): array => preg_match_all('~class="[^"]*sx-product-card-wrapper[^"]*" data-key="(\d+)"~', $html, $m) ? array_map('intval', $m[1]) : [];
$names = static function (array $ids) use ($p): array {
    $names = array_map(static fn ($id) => array_search($id, $p, true) ?: $id, $ids);

    return $names;
};
$sorted = static function (array $names): array { sort($names); return $names; };
/** Число в скобках после заголовка. */
$number = static fn (string $html, string $word = 'товар'): ?int => preg_match('~\(\s*(нет|\d+)(?:&nbsp;|\s)+'.$word.'~u', $html, $m) ? (int)$m[1] : null;
$filter = static fn (array $values): string => 'f='.rawurlencode(base64_encode(json_encode($values)));
$slider = static fn (string $html): ?array => preg_match('~id="sx-filter-price".*?data-min="([\d.]+)".*?data-max="([\d.]+)"~s', $html, $m) ? [(float)$m[1], (float)$m[2]] : null;
$row = static fn (string $html, string $label): ?string => preg_match('~'.preg_quote($label).'\s*</span>\s*<span class="sx-properties--value">\s*(.*?)\s*</span>~su', $html, $m) ? trim(strip_tags($m[1])) : null;
/** Номер догружаемой части страницы: последняя из них — список с фильтрами. */
$pjaxOf = static function (string $url, string $host = 'pravila') use ($get): string {
    return preg_match_all('~<div id="([\w-]+)"[^>]*data-pjax-container~', $get($url, '', $host)[1], $m) ? end($m[1]) : '';
};
$brandUrl = static fn (string $code): string => "/pravila-$code-b".$data['brands'][$code];
$collectionUrl = static fn (string $code): string => "/pravila-$code-c".$data['collections'][$code];
/** Карточки страницы брендов: название => число товаров. */
$brandCards = static function (string $html): array {
    preg_match_all('~<div class="sx-title">\s*(.*?)\s*</div>.*?Товаров: ([\d\s]+)~su', $html, $m);

    return array_combine($m[1], array_map(static fn ($n) => (int)preg_replace('~\D~u', '', $n), $m[2]));
};
$same = static function ($expected, $got, string $what): void {
    if ($expected !== $got) {
        throw new RuntimeException("$what\n    ждали ".json_encode($expected, JSON_UNESCAPED_UNICODE)."\n    вышло ".json_encode($got, JSON_UNESCAPED_UNICODE));
    }
};
$only = $argv[1] ?? '';
$passed = $failed = 0;
$test = static function (string $name, callable $call) use (&$passed, &$failed, $only, $set, $theme): void {
    if ($only !== '' && $only !== $name) {
        return;
    }
    $theme([]);
    $set([]);
    try {
        $call();
        $passed++;
        echo "ok    $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo "FAIL  $name: ".$e->getMessage()."\n";
    }
};

/* 1. Фильтры выключены в теме. */
$test('filters.off', function () use ($get, $theme, $list, $same) {
    $theme(['is_allow_filters' => 0]);
    [$code, $html] = $get('/catalog/pravila?sx-catalog-view=product');
    $same(200, $code, 'раздел без фильтров');
    $same(true, count($list($html)) > 5, 'товары на месте');
});

/* 2, 5, 6, 8. Один набор на всех сочетаниях. Что показано при этих настройках: [раздел, Альфа, Бета, Эпсилон, коллекция main]. */
$shown = static function (int $noPrice, int $stock) use ($p): array {
    $all = ['dear' => 1, 'cheap' => 1, 'out' => $stock ? 0 : 1, 'zero' => $noPrice, 'none' => $noPrice, 'usd' => 1, 'varRub' => 1, 'varUsd' => 1, 'varNone' => $noPrice, 'varOut' => 1, 'varOwn' => 1, 'varOff' => $noPrice];

    return array_keys(array_filter($all));
};
$combos = [];
foreach ([1, 0] as $noPrice) {
    foreach ([0, 1] as $stock) {
        foreach ([1, 0] as $prices) {
            foreach ([1, 0] as $filters) {
                $combos[] = [$noPrice, $stock, $prices, $filters];
            }
        }
    }
}
$groups = ['alfa' => ['dear', 'cheap', 'out', 'zero'], 'beta' => ['usd', 'varRub', 'varUsd', 'varOut', 'varOwn'], 'epsilon' => ['none', 'varNone', 'varOff']];
$inCollection = ['dear', 'cheap', 'out', 'zero', 'none'];
$apply = static function (array $combo) use ($set, $theme): string {
    [$noPrice, $stock, $prices, $filters] = $combo;
    $theme(['is_allow_filters' => $filters]);
    $set(['is_show_product_no_price' => $noPrice, 'is_show_product_only_quantity' => $stock, 'is_show_prices' => $prices]);

    return "без цены $noPrice, только наличие $stock, цены $prices, фильтры $filters: ";
};
$test('set.section', function () use ($combos, $apply, $shown, $get, $list, $names, $sorted, $number, $same) {
    foreach ($combos as $combo) {
        $what = $apply($combo);
        $want = $sorted($shown($combo[0], $combo[1]));
        [$code, $html] = $get('/catalog/pravila?sx-catalog-view=product');
        $same([200, $want], [$code, $sorted($names($list($html)))], $what.'раздел');
        $same(count($want), $number($html), $what.'число в заголовке раздела');
    }
});
$test('set.brand', function () use ($combos, $apply, $shown, $groups, $get, $list, $names, $sorted, $number, $same, $brandUrl) {
    foreach ($combos as $combo) {
        $what = $apply($combo);
        foreach ($groups as $brand => $products) {
            $want = $sorted(array_values(array_intersect($products, $shown($combo[0], $combo[1]))));
            [$code, $html] = $get($brandUrl($brand).'?sx-catalog-view=product');
            $same([200, $want], [$code, $sorted($names($list($html)))], $what."бренд $brand");
            $same(count($want), $number($html), $what."число бренда $brand");
        }
    }
});
$test('set.collection', function () use ($combos, $apply, $shown, $inCollection, $get, $list, $names, $sorted, $row, $same, $collectionUrl, $pjaxOf) {
    foreach ($combos as $combo) {
        $what = $apply($combo);
        $want = $sorted(array_values(array_intersect($inCollection, $shown($combo[0], $combo[1]))));
        $url = $collectionUrl('main');
        [$code, $html] = $get($url);
        $same([200, count($want).' шт.'], [$code, $row($html, 'Всего товаров')], $what.'«Всего товаров» коллекции');
        $same($want, $sorted($names($list($html))), $what.'список коллекции до догрузки фильтров');
        $same($want, $sorted($names($list($get($url, $pjaxOf($url))[1]))), $what.'список коллекции');
    }
});
/* Поиск от наличия не зависит: переключателя «Все товары» в нём нет, а закончившийся товар покупатель должен найти. */
$test('search.stock', function () use ($set, $get, $list, $names, $same) {
    $find = static fn (string $text) => $names($list($get('/~search?q='.rawurlencode($text), 'sx-search-result-lazy')[1]));
    foreach ([0, 1, 2] as $stock) {
        $set(['is_show_product_no_price' => 0, 'is_show_product_only_quantity' => $stock]);
        $same([['out'], ['out'], []], [$find('Закончился'), $find('PRAVILA-77'), $find('Без строки цены')], "наличие $stock: закончившийся по названию и по артикулу, товар без цены");
    }
});

/* 8. Товары других сайтов: только у вида содержимого с «Показывать элементы на всех сайтах?», и каждая ссылка открывается. */
$test('collection.sites', function () use ($db, $data, $get, $list, $names, $sorted, $row, $same, $collectionUrl, $pjaxOf, $flush, $inCollection) {
    $was = (int)$db->query("SELECT is_show_on_all_sites FROM cms_content WHERE id = {$data['content']}")->fetchColumn();
    $check = static function (string $host, array $want, string $what) use ($get, $list, $names, $sorted, $row, $same, $collectionUrl, $pjaxOf, $flush) {
        $flush();
        $url = $collectionUrl('main');
        $first = $get($url, '', $host)[1];
        $html = $get($url, $pjaxOf($url, $host), $host)[1];
        $same([$sorted($want), $sorted($want)], [$sorted($names($list($first))), $sorted($names($list($html)))], "$what: список до догрузки фильтров и после");
        $same(count($want).' шт.', $row($first, 'Всего товаров'), "$what: «Всего товаров»");
        preg_match_all('~sx-product-card-wrapper[^"]*" data-key.*?<a href="([^"]+)"~s', $html, $m);
        $same(count($want), count($m[1]), "$what: ссылок");
        foreach ($m[1] as $link) {
            $to = parse_url($link, PHP_URL_HOST) ?: "$host.localhost";
            $same(200, $get(parse_url($link, PHP_URL_PATH), '', substr($to, 0, -10))[0], "$what: открывается $link");
        }
    };
    try {
        $db->exec("UPDATE cms_content SET is_show_on_all_sites = 0 WHERE id = {$data['content']}");
        $check('pravila', $inCollection, 'выключено, первый сайт');
        $check('pravila2', ['alien'], 'выключено, соседний сайт');
        $db->exec("UPDATE cms_content SET is_show_on_all_sites = 1 WHERE id = {$data['content']}");
        $check('pravila', [...$inCollection, 'alien'], 'включено, первый сайт');
        $check('pravila2', [...$inCollection, 'alien'], 'включено, соседний сайт');
        // Общий показ разрешён другому виду содержимого, а не товарам.
        $db->exec("UPDATE cms_content SET is_show_on_all_sites = 0 WHERE id = {$data['content']}");
        $other = (int)$db->query("SELECT id FROM cms_content WHERE id <> {$data['content']} AND is_show_on_all_sites = 0 ORDER BY id LIMIT 1")->fetchColumn();
        $db->exec("UPDATE cms_content SET is_show_on_all_sites = 1 WHERE id = $other");
        try {
            $check('pravila', $inCollection, 'включено у другого вида');
        } finally {
            $db->exec("UPDATE cms_content SET is_show_on_all_sites = 0 WHERE id = $other");
        }
    } finally {
        $db->exec("UPDATE cms_content SET is_show_on_all_sites = $was WHERE id = {$data['content']}");
        $flush();
    }
});
$test('set.search', function () use ($combos, $apply, $shown, $get, $list, $names, $sorted, $same) {
    foreach ($combos as $combo) {
        $what = $apply($combo);
        $want = array_values(array_intersect(['varRub', 'varUsd', 'varNone', 'varOut', 'varOwn', 'varOff'], $shown($combo[0], $combo[1])));
        [$code, $html] = $get('/~search?q='.rawurlencode('Варианты'), 'sx-search-result-lazy');
        $same([200, $sorted($want)], [$code, $sorted($names($list($html)))], $what.'поиск');
        $same(1, preg_match('~<h2[^>]*>'.(count($want) ?: 'нет').' ~u', $html), $what.'число в поиске');
    }
});
$test('set.brands', function () use ($combos, $apply, $shown, $groups, $get, $same, $brandCards) {
    $names = ['alfa' => 'Альфа правил', 'beta' => 'Бета правил', 'epsilon' => 'Эпсилон правил'];
    foreach ($combos as $combo) {
        $what = $apply($combo);
        $want = [];
        foreach ($groups as $brand => $products) {
            $count = count(array_intersect($products, $shown($combo[0], $combo[1])));
            $count and $want[$names[$brand]] = $count;
        }
        [$code, $html] = $get('/brands');
        $same([200, $want], [$code, $brandCards($html)], $what.'страница брендов');
        $same(1, preg_match('~\('.count($want).' бренд~u', $html), $what.'число брендов в заголовке');
    }
});

/* 3. Ползунок, фильтр и порядок считают цену одинаково: цена товара с вариантами — от самого дешёвого показанного, всё в валюте сайта. */
$course = $data['course'];
$prices = static fn (int $stock): array => ($stock ? [] : ['out' => 300.0]) + ['cheap' => 700.0, 'usd' => 20 * $course, 'varRub' => 2500.0, 'varOut' => $stock ? 3300.0 : 100.0, 'varUsd' => 100 * $course, 'dear' => 9000.0, 'varOwn' => 6100.0];
$test('price.slider', function () use ($set, $get, $slider, $same, $prices, $pjaxOf) {
    foreach ([0, 1] as $stock) {
        $set(['is_show_product_no_price' => 0, 'is_show_product_only_quantity' => $stock]);
        $url = '/catalog/pravila?sx-catalog-view=product';
        $html = $get($url, $pjaxOf($url))[1]; // фильтры страница догружает
        $all = $prices(0);
        $stock and $all['varOut'] = 3300.0; // границы ползунка — по всему разделу, а цена варианта — по наличию
        $same([min($all), max($all)], $slider($html), "ползунок, только наличие $stock");
    }
});
$test('price.filter', function () use ($set, $get, $filter, $site, $list, $names, $sorted, $same, $prices) {
    foreach ([0, 1] as $stock) {
        $set(['is_show_product_only_quantity' => $stock]);
        foreach ([[50, 650], [650, 2000], [2400, 3500], [7900, 9100], [6000, 6200]] as [$from, $to]) {
            $want = array_keys(array_filter($prices($stock), static fn ($price) => $price >= $from && $price <= $to));
            $html = $get('/catalog/pravila?sx-catalog-view=product&'.$filter(["p{$site['price']}" => ['f' => $from, 't' => $to]]))[1];
            $same($sorted($want), $sorted($names($list($html))), "цена от $from до $to, только наличие $stock");
        }
    }
});
$test('price.order', function () use ($set, $get, $filter, $list, $names, $same, $prices) {
    foreach ([0, 1] as $stock) {
        $set(['is_show_product_no_price' => 0, 'is_show_product_only_quantity' => $stock]);
        $all = $prices($stock);
        asort($all);
        $same(array_keys($all), $names($list($get('/catalog/pravila?sx-catalog-view=product&'.$filter(['s' => ['value' => 'price']]))[1])), "сначала дешёвые, только наличие $stock");
        $same(array_reverse(array_keys($all)), $names($list($get('/catalog/pravila?sx-catalog-view=product&'.$filter(['s' => ['value' => '-price']]))[1])), "сначала дорогие, только наличие $stock");
    }
});
/* 11. Порядок по цене не теряет товары без цены: они в конце. */
$test('price.order.all', function () use ($get, $filter, $list, $names, $sorted, $same, $shown) {
    foreach (['price', '-price'] as $order) {
        $got = $names($list($get('/catalog/pravila?sx-catalog-view=product&'.$filter(['s' => ['value' => $order]]))[1]));
        $same($sorted($shown(1, 0)), $sorted($got), "все товары раздела в порядке $order");
        $same(['none', 'varNone', 'varOff'], $sorted(array_slice($got, -3)), "без строки цены — в конце, $order");
    }
});

/* Список и карточка говорят одно: при скрытых товарах без цены у каждой карточки цена есть, а порядок «Сначала дешёвые» — это порядок цен в карточках. */
$test('price.cards', function () use ($set, $get, $filter, $list, $same, $prices, $names) {
    foreach ([0, 1] as $stock) {
        $set(['is_show_product_no_price' => 0, 'is_show_product_only_quantity' => $stock]);
        $html = $get('/catalog/pravila?sx-catalog-view=product&'.$filter(['s' => ['value' => 'price']]))[1];
        $got = [];
        foreach (array_slice(preg_split('~sx-product-card-wrapper[^"]*" data-key=~', $html), 1) as $card) {
            preg_match('~class="[^"]*sx-new-price[^"]*"[^>]*>(.*?)₽~s', $card, $m);
            $got[(int)ltrim($card, '"')] = isset($m[1]) ? (float)preg_replace('~\D~u', '', strip_tags($m[1])) : null;
        }
        $want = $prices($stock);
        asort($want);
        $same($want, array_combine($names(array_keys($got)), $got), "цены карточек по порядку, только наличие $stock");
    }
});

/* 4. Подгрузка при равных значениях: каждый товар ровно один раз. */
$test('order.pages', function () use ($get, $filter, $list, $data, $same) {
    foreach (['-popular', 'price', '-price', '-new', 'name'] as $order) {
        $all = [];
        for ($page = 1; $page <= 12; $page++) {
            $part = $list($get("/catalog/rovnye?page=$page&per-page=7&".$filter(['s' => ['value' => $order]]))[1]);
            $all = array_merge($all, $part);
            if (!$part || count($all) >= count($data['equal'])) {
                break;
            }
        }
        $same([count($data['equal']), count($data['equal'])], [count($all), count(array_unique($all))], "порядок $order: показано и разных");
        $same($order === 'name' ? $data['equal'] : array_reverse($data['equal']), $all, "порядок $order: при равных значениях — по номеру");
    }
});

/* 6, 7. Страница брендов: страна бренда, буквы. */
$test('brands.country', function () use ($get, $same, $brandCards) {
    $url = static fn (array $f) => '/brands?'.http_build_query(['f' => $f]);
    $same(['Альфа правил'], array_keys($brandCards($get($url(['country' => 'IT']))[1])), 'Италия — страна бренда');
    $same([], array_keys($brandCards($get($url(['country' => 'CN']))[1])), 'Китай — страна товаров, но не бренда');
    $same([], array_keys($brandCards($get($url(['country' => 'FR']))[1])), 'бренд соседнего магазина');
    $html = $get('/brands')[1];
    preg_match_all('~<li class="\s*(?:sx-active)?\s*(sx-inactive)?"><span>(.)</span>~u', $html, $m, PREG_SET_ORDER);
    $on = [];
    foreach ($m as [, $off, $letter]) {
        $off === '' and $on[] = $letter;
    }
    $same(['Б', 'Э'], array_values(array_diff($on, ['А', 'A'])), 'буквы: только у показанных брендов');
    $same(['Бета правил'], array_keys($brandCards($get($url(['letter' => 'Б']))[1])), 'буква Б');
    $same(['Эпсилон правил'], array_keys($brandCards($get($url(['q' => 'псил']))[1])), 'поиск');
});

/* 9. «Цена товара от» коллекции. */
$test('collection.price', function () use ($set, $get, $collectionUrl, $row, $same) {
    $digits = static fn (?string $text) => $text === null ? null : (int)preg_replace('~\D~u', '', $text);
    $set(['is_show_product_no_price' => 0]);
    $same(300, $digits($row($get($collectionUrl('main'))[1], 'Цена товара от')), 'наименьшая из показанных');
    $set(['is_show_product_only_quantity' => 1]);
    $same(700, $digits($row($get($collectionUrl('main'))[1], 'Цена товара от')), 'закончившийся не считается');
    $set(['is_show_prices' => 0]);
    $same(null, $row($get($collectionUrl('main'))[1], 'Цена товара от'), 'цены скрыты');
    $set([]);
    $same(1600, $digits($row($get($collectionUrl('usd'))[1], 'Цена товара от')), 'в валюте сайта');
});

/* Скидка может сделать самым дешёвым не первый по цене товар. */
$test('collection.discount', function () use ($db, $set, $get, $collectionUrl, $row, $same, $site, $p) {
    $set(['is_show_product_no_price' => 0]); // цены 300, 700 и 9000: самый дорогой загружается последним
    $rule = json_encode(['type' => 'group', 'condition' => 'equal', 'rules_type' => 'and', 'rules' => [['type' => 'rule', 'condition' => 'equal', 'field' => 'element.id', 'value' => [$p['dear']]]]]);
    $db->prepare("INSERT INTO shop_discount (cms_site_id, name, value, value_type, currency_code, is_active, is_last, priority, conditions) VALUES (?, 'Правила', 98, 'P', 'RUB', 1, 0, 10, ?)")->execute([$site['id'], $rule]);
    $discount = (int)$db->lastInsertId();
    $db->exec("INSERT INTO shop_discount2auth_item (shop_discount_id, auth_item_name) VALUES ($discount, 'guest')");
    try {
        $got = $row($get($collectionUrl('main'))[1], 'Цена товара от');
    } finally {
        $db->exec("DELETE FROM shop_discount WHERE id = $discount");
    }
    $same(180, (int)preg_replace('~\D~u', '', (string)$got), '9000 со скидкой 98 % дешевле 300');
});

/* Настройку переключили: число, посчитанное при прежней, из кеша не берётся. Проекты со своим шаблоном раздела выводят его в заголовке. */
$test('set.keep', function () use ($root, $site, $same) {
    $code = 'require getenv("TEST_APP_ROOT")."/vendor/skeeks/cms/tests/support/web-app.php"; $class = Yii::$app->skeeks->siteClass; Yii::$app->skeeks->site = $class::findOne('.$site['id'].'); Yii::$app->set("cache", new yii\caching\ArrayCache); foreach ([1, 0] as $no) { Yii::$app->skeeks->site->shopSite->is_show_product_no_price = $no;'
        .' $q = skeeks\cms\shop\models\ShopCmsContentElement::find()->cmsSite()->active()->innerJoinWith("shopProduct as shopProduct")->andWhere(["cms_content_element.tree_id" => '.$site['rules'].']); Yii::$app->shop->filterByPriceContentElementQuery($q);'
        .' echo "#", skeeks\cms\shop\components\ShopComponent::getAgregateCategoryData($q, skeeks\cms\models\CmsTree::findOne('.$site['rules'].'), [], 0)["offerCount"]; }';
    preg_match('~#(\d+)#(\d+)~', (string)shell_exec('ENV=dev TEST_APP_ROOT='.escapeshellarg($root).' php -r '.escapeshellarg($code).' 2>&1'), $m);
    $same([true, true], [($m[1] ?? 0) > 5, ($m[2] ?? 99) < ($m[1] ?? 0)], 'число после переключения настройки: '.json_encode($m));
});

/* 10. Ссылка «бренд + раздел», которую не удалось сохранить, не обрывает страницу. */
$test('brand.filter', function () use ($db, $data, $get, $brandUrl, $list, $same, $site) {
    $db->exec("DELETE FROM cms_saved_filter WHERE cms_site_id = {$site['id']}");
    // Сохранить нельзя: у такого раздела нет сайта, и проверка записи не проходит.
    $db->exec("CREATE TRIGGER catalog_rules BEFORE INSERT ON cms_saved_filter FOR EACH ROW BEGIN IF NEW.cms_tree_id = {$site['rules']} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test'; END IF; END");
    try {
        [$code, $html] = $get($brandUrl('alfa').'?sx-catalog-view=product');
    } finally {
        $db->exec('DROP TRIGGER catalog_rules');
    }
    $same([200, true, true], [$code, count($list($html)) > 0, str_contains($html, '</html>')], 'страница бренда целая');
});

echo "\nпройдено $passed, не прошло $failed\n";
exit($failed ? 1 : 0);
