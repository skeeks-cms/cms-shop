<?php
/**
 * Два своих магазина в базе стенда: «Правила» и соседний, с общими брендами и коллекциями. Товаров немного, и про каждый известно, показан ли он.
 * Прежние с теми же адресами удаляются. Подключается из catalog-rules-stand.php.
 */
return static function (PDO $db): array {
    $one = static fn ($sql) => $db->query($sql)->fetchColumn();
    $add = static function (string $table, array $row) use ($db): int {
        $db->prepare("INSERT INTO `$table` (`".implode('`,`', array_keys($row)).'`) VALUES ('.implode(',', array_fill(0, count($row), '?')).')')->execute(array_values($row));

        return (int)$db->lastInsertId();
    };
    $types = $db->query('SELECT code, id FROM cms_tree_type')->fetchAll(PDO::FETCH_KEY_PAIR);
    $content = (int)$one("SELECT id FROM cms_content WHERE code = 'product' ORDER BY id LIMIT 1");
    $db->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach (['pravila.localhost', 'pravila2.localhost'] as $host) {
        if ($old = (int)$one("SELECT cms_site_id FROM cms_site_domain WHERE domain = '$host'")) {
            $elements = "SELECT id FROM cms_content_element WHERE cms_site_id = $old";
            foreach (['shop_product_price' => 'product_id', 'shop_store_product' => 'shop_product_id', 'shop_product2collection' => 'shop_product_id', 'shop_product' => 'id'] as $table => $column) {
                $db->exec("DELETE FROM $table WHERE $column IN ($elements)");
            }
            foreach (['cms_saved_filter', 'cms_content_element', 'cms_tree', 'cms_theme', 'cms_site_domain', 'shop_store', 'shop_type_price', 'shop_discount', 'shop_user', 'shop_order', 'cms_user'] as $table) {
                $db->exec("DELETE FROM $table WHERE cms_site_id = $old");
            }
            $db->exec("DELETE FROM shop_site WHERE id = $old");
            $db->exec("DELETE FROM cms_site WHERE id = $old");
        }
    }
    $db->exec("DELETE FROM shop_collection WHERE code LIKE 'pravila-%'");
    $db->exec("DELETE FROM shop_brand WHERE code LIKE 'pravila-%'");

    $brands = [];
    foreach (['alfa' => ['Альфа правил', 'IT'], 'beta' => ['Бета правил', null], 'gamma' => ['Гамма правил', 'FR'], 'delta' => ['Дельта правил', 'DE'], 'epsilon' => ['Эпсилон правил', 'ES']] as $code => [$name, $country]) {
        $brands[$code] = $add('shop_brand', ['name' => $name, 'code' => "pravila-$code", 'is_active' => 1, 'priority' => 100, 'country_alpha2' => $country, 'description_short' => '']);
    }
    $brands['zeta'] = $add('shop_brand', ['name' => 'Дзета правил', 'code' => 'pravila-zeta', 'is_active' => 0, 'priority' => 100, 'country_alpha2' => 'IT', 'description_short' => '']);
    $collections = [];
    foreach (['main' => 'alfa', 'empty' => 'alfa', 'usd' => 'beta'] as $code => $brand) {
        $collections[$code] = $add('shop_collection', ['name' => "Коллекция правил $code", 'code' => "pravila-$code", 'is_active' => 1, 'priority' => 100, 'show_counter' => 0, 'shop_brand_id' => $brands[$brand]]);
    }

    $sites = [];
    foreach (['pravila' => 'Правила', 'pravila2' => 'Соседний'] as $host => $title) {
        $site = $add('cms_site', ['name' => $title, 'is_active' => 1]);
        $add('cms_site_domain', ['cms_site_id' => $site, 'domain' => "$host.localhost"]);
        $add('cms_theme', ['cms_site_id' => $site, 'code' => 'unify_shop', 'is_active' => 1, 'config' => serialize(['logo' => ''])]);
        $tree = static function (?int $pid, string $code, string $name, string $type, array $more = []) use ($add, $db, $site, $types): int {
            $parent = $pid ? $db->query("SELECT pids, level, dir FROM cms_tree WHERE id = $pid")->fetch(PDO::FETCH_ASSOC) : null;
            $id = $add('cms_tree', $more + ['cms_site_id' => $site, 'name' => $name, 'code' => $code ?: null, 'dir' => $code ? ltrim(($parent['dir'] ?? '')."/$code", '/') : null, 'pid' => $pid,
                'level' => $parent ? $parent['level'] + 1 : 0, 'active' => 'Y', 'seo_h1' => '', 'priority' => 100, 'tree_type_id' => $types[$type]]);
            $db->exec("UPDATE cms_tree SET pids = '".($parent ? $parent['pids'].'/' : '')."$id' WHERE id = $id");

            return $id;
        };
        $root = $tree(null, '', 'Главная', 'main', ['view_file' => 'home']);
        $catalog = $tree($root, 'catalog', 'Каталог', 'catalog');
        $sites[$host] = ['id' => $site, 'catalog' => $catalog, 'rules' => $tree($catalog, 'pravila', 'Правила', 'catalog', ['shop_has_collections' => 1]), 'equal' => $tree($catalog, 'rovnye', 'Ровные', 'catalog')];
        $tree($root, 'brands', 'Бренды', 'text', ['view_file' => 'brands', 'priority' => 300]);
        $add('shop_site', ['id' => $site, 'catalog_cms_tree_id' => $catalog, 'is_show_product_only_quantity' => 0, 'is_show_product_no_price' => 1, 'is_show_prices' => 1]);
        $sites[$host]['store'] = $add('shop_store', ['cms_site_id' => $site, 'name' => 'Склад']);
        $sites[$host]['price'] = $add('shop_type_price', ['cms_site_id' => $site, 'name' => 'Розничная', 'is_default' => 1]);
    }

    /* Товар: магазин, раздел, название, цена (null — строки цены нет) и валюта, остаток; остальное — в $more. */
    $product = static function (string $host, string $section, string $name, ?array $cost, int $stock, array $more = []) use ($add, $sites, $content, $brands, $collections): int {
        $site = $sites[$host];
        $type = $more['type'] ?? 'simple';
        $id = $add('cms_content_element', ['content_id' => $content, 'cms_site_id' => $site['id'], 'tree_id' => $site[$section], 'code' => 'pravila-'.md5($name.$host), 'name' => $more['title'] ?? $name, 'active' => $more['active'] ?? 'Y',
            'priority' => 500, 'published_at' => 1766000000, 'show_counter' => $more['views'] ?? 0, 'meta_title' => '', 'seo_h1' => '', 'parent_content_element_id' => $more['parent'] ?? null]);
        $add('shop_product', ['id' => $id, 'quantity' => $stock, 'measure_code' => '796', 'product_type' => $type, 'offers_pid' => $more['parent'] ?? null, 'brand_id' => isset($more['brand']) ? $brands[$more['brand']] : null, 'country_alpha2' => $more['country'] ?? null]);
        if ($cost) {
            $add('shop_product_price', ['product_id' => $id, 'type_price_id' => $site['price'], 'price' => $cost[0], 'currency_code' => $cost[1] ?? 'RUB']);
        }
        if ($type !== 'offers' && empty($more['nostore'])) {
            $add('shop_store_product', ['shop_store_id' => $site['store'], 'shop_product_id' => $id, 'quantity' => $stock, 'name' => $name, 'external_id' => "x$id"]);
        }
        foreach ($more['collections'] ?? [] as $code) {
            $add('shop_product2collection', ['shop_product_id' => $id, 'shop_collection_id' => $collections[$code]]);
        }

        return $id;
    };
    $variants = static function (string $name, array $costs, array $more) use ($product): int {
        $id = $product('pravila', 'rules', $name, null, 0, ['type' => 'offers'] + $more);
        foreach ($costs as $i => $cost) {
            $product('pravila', 'rules', "$name, вариант $i", $cost, $more['stock'][$i] ?? 5, ['type' => 'offer', 'parent' => $id] + ($more['offer'] ?? []));
        }

        return $id;
    };
    $rub = static fn ($price) => [$price, 'RUB'];
    // Доллар на стенде стоит $course рублей.
    $course = (float)$one("SELECT course FROM money_currency WHERE code = 'USD'");
    $p = [];
    $p['dear'] = $product('pravila', 'rules', 'Дорогой', $rub(9000), 5, ['brand' => 'alfa', 'country' => 'CN', 'collections' => ['main'], 'views' => 9]);
    $p['cheap'] = $product('pravila', 'rules', 'Дешёвый', $rub(700), 5, ['brand' => 'alfa', 'country' => 'CN', 'collections' => ['main'], 'views' => 8]);
    $p['out'] = $product('pravila', 'rules', 'Закончился', $rub(300), 0, ['brand' => 'alfa', 'country' => 'CN', 'collections' => ['main'], 'views' => 7]);
    $db->exec("UPDATE shop_product SET brand_sku = 'PRAVILA-77' WHERE id = {$p['out']}");
    $p['zero'] = $product('pravila', 'rules', 'Нулевая цена', $rub(0), 5, ['brand' => 'alfa', 'collections' => ['main'], 'views' => 6]);
    $p['none'] = $product('pravila', 'rules', 'Без строки цены', null, 5, ['brand' => 'epsilon', 'collections' => ['main'], 'views' => 5]);
    $p['usd'] = $product('pravila', 'rules', 'За доллары', [20, 'USD'], 5, ['brand' => 'beta', 'collections' => ['usd'], 'views' => 4]);
    $p['varRub'] = $variants('Варианты в рублях', [$rub(4000), $rub(2500)], ['brand' => 'beta', 'views' => 3]);
    $p['varUsd'] = $variants('Варианты в долларах', [[150, 'USD'], [100, 'USD']], ['brand' => 'beta', 'collections' => ['usd'], 'views' => 2]);
    $p['varNone'] = $variants('Варианты без цены', [null, null], ['brand' => 'epsilon', 'views' => 1]);
    // Самый дешёвый вариант закончился: при показе только наличия цена — от другого.
    $p['varOut'] = $variants('Варианты, дешёвого нет', [$rub(100), $rub(3300)], ['brand' => 'beta', 'stock' => [0, 5]]);
    // У вариантов цены нет, а у самого товара есть: карточка пишет его цену. Цена только у выключенного варианта: карточка без цены.
    $p['varOwn'] = $variants('Варианты, цена у товара', [null, null], ['brand' => 'beta']);
    $add('shop_product_price', ['product_id' => $p['varOwn'], 'type_price_id' => $sites['pravila']['price'], 'price' => 6100, 'currency_code' => 'RUB']);
    $p['varOff'] = $variants('Варианты, цена у выключенного', [null], ['brand' => 'epsilon']);
    $db->exec("UPDATE cms_content_element SET active = 'N' WHERE id = ".$product('pravila', 'rules', 'Варианты, цена у выключенного, он сам', $rub(80), 5, ['type' => 'offer', 'parent' => $p['varOff']]));
    // Приманки: выключенный вариант дешевле всех, бесплатный — без цены, закончившийся лежит на складе соседнего магазина.
    $db->exec("UPDATE cms_content_element SET active = 'N' WHERE id = ".$product('pravila', 'rules', 'Варианты в рублях, выключенный', $rub(60), 5, ['type' => 'offer', 'parent' => $p['varRub']]));
    $product('pravila', 'rules', 'Варианты в рублях, бесплатный', $rub(0), 5, ['type' => 'offer', 'parent' => $p['varRub']]);
    $alien = (int)$one("SELECT id FROM shop_product WHERE offers_pid = {$p['varOut']} ORDER BY id LIMIT 1");
    $add('shop_store_product', ['shop_store_id' => $sites['pravila2']['store'], 'shop_product_id' => $alien, 'quantity' => 9, 'name' => 'чужой склад', 'external_id' => "y$alien"]);
    $p['off'] = $product('pravila', 'rules', 'Выключенный', $rub(10), 5, ['brand' => 'delta', 'active' => 'N', 'collections' => ['main', 'empty']]);
    $p['alien'] = $product('pravila2', 'rules', 'Чужой', $rub(20), 5, ['brand' => 'gamma', 'country' => 'FR', 'collections' => ['main']]);
    $product('pravila', 'catalog', 'Товар выключенного бренда', $rub(5000), 5, ['brand' => 'zeta']);
    $p['alien2'] = $product('pravila2', 'rules', 'Чужой той же Альфы', $rub(30), 5, ['brand' => 'alfa']);
    $equal = [];
    for ($i = 0; $i < 60; $i++) {
        $equal[] = $product('pravila', 'equal', "Ровный $i", $rub(1000), 5, ['title' => 'Ровный']);
    }
    $db->exec('SET FOREIGN_KEY_CHECKS = 1');

    return ['content' => $content, 'sites' => $sites, 'p' => $p, 'equal' => $equal, 'brands' => $brands, 'collections' => $collections, 'course' => $course];
};
