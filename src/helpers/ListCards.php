<?php

namespace skeeks\cms\shop\helpers;

use skeeks\cms\models\CmsTree;
use skeeks\cms\shop\models\ShopBrand;
use skeeks\cms\shop\models\ShopCmsContentElement;
use skeeks\cms\shop\models\ShopCollection;
use skeeks\siteblocks\SiteBlocks;
use yii\base\Theme;

/**
 * Своя карточка в списках темы: товары, бренды, коллекции и разделы. Какие записи показать, решает список, а вид карточки — шаблон, назначенный месту
 * «список» пакета skeeks/cms-site-blocks. Без пакета и без назначения ответ — null, и тема выводит штатную.
 */
class ListCards
{
    const PRODUCT = 'product';
    const BRAND = 'brand';
    const COLLECTION = 'collection';
    const SECTION = 'section';

    private const MODELS = [self::PRODUCT => ShopCmsContentElement::class, self::BRAND => ShopBrand::class, self::COLLECTION => ShopCollection::class, self::SECTION => CmsTree::class];

    /** Страницы, чей список одинаков у всех: раздел, бренд, коллекция. У поиска и избранного сочетаний слишком много, чтобы их хранить. */
    private const KEPT = ['cms/tree/view', 'shop/brand/view', 'shop/collection/view', 'cms/saved-filter/view'];

    /** Что бывает в адресе такой страницы без фильтра и порядка. */
    private const PAGE = ['id', 'page', 'sx-catalog-view'];
    /** Дальше заходят редко, а поисковые роботы — по одному разу на каждую: хранить их незачем. */
    private const DEEP = 5;

    private const CATALOG = ['modules/cms/tree/catalogs/left-col' => 'раздел каталога', 'modules/cms/tree/catalogs/no-col' => 'раздел каталога без фильтра сбоку', 'modules/shop/brand/view' => 'страницу бренда'];
    private const WIDGETS = 'widgets/ContentElementsCmsWidget';

    /**
     * Назначена ли этим спискам открытой страницы своя карточка: спросить до beginCache() и до загрузки того, что нужно только штатной.
     * Показать её может и не выйти: тогда of() ответит null.
     *
     * @param string $source PRODUCT, BRAND, COLLECTION или SECTION
     * @param string $cardFile файл темы со штатной карточкой. Проект заменил его своим — работает файл проекта
     */
    public static function has(string $source, string $cardFile): bool
    {
        return \Yii::$app->has('siteBlocks') && method_exists(SiteBlocks::class, 'hasListCard') && self::isStandard($cardFile) && SiteBlocks::hasListCard($source);
    }

    /**
     * @param string $source PRODUCT, BRAND, COLLECTION или SECTION
     * @param \yii\db\ActiveRecord[] $models записи списка по порядку
     * @param string $cardFile файл темы со штатной карточкой. Проект заменил его своим — работает файл проекта
     * @return array<int, string>|null номер записи => HTML
     */
    public static function of(string $source, array $models, string $cardFile): ?array
    {
        if (!$models || !\Yii::$app->has('siteBlocks') || !method_exists(SiteBlocks::class, 'hasListCard') || !self::isStandard($cardFile)) {
            return null;
        }
        $class = self::MODELS[$source];
        foreach ($models as $model) {
            if (!$model instanceof $class || ($source === self::PRODUCT && !$model->shopProduct)) {
                return null;
            }
        }

        return SiteBlocks::listCards($source, array_values($models), self::isKept());
    }

    /** Штатную карточку этой страницы выводит файл темы, а не проекта. */
    private static function isStandard(string $cardFile): bool
    {
        $cardFile = str_replace('\\', '/', $cardFile);
        $file = \Yii::getAlias('@app/views/'.substr($cardFile, strrpos($cardFile, '/views/') + 7));
        $theme = \Yii::$app->view->theme;

        return realpath($theme instanceof Theme ? $theme->applyTo($file) : $file) === realpath($cardFile);
    }

    private static function isKept(): bool
    {
        $request = \Yii::$app->request;
        $route = \Yii::$app->controller ? \Yii::$app->controller->route : '';

        return $request->isGet && !$request->isAjax && in_array($route, self::KEPT, true) && !array_diff(array_keys($request->get()), self::PAGE) && (int)$request->get('page', 1) <= self::DEEP;
    }

    /**
     * Где назначенная карточка не подействует из-за файлов проекта: listWarnings() источников.
     *
     * @param Theme|null $theme тема, с которой посетитель видит страницы сайта
     * @return array{off: string|null, partly: string[]}
     */
    public static function warnings(string $source, ?Theme $theme): array
    {
        $root = \Yii::getAlias('@app/views');
        $file = static function ($view) use ($theme, $root) {
            $path = $theme ? $theme->applyTo("$root/$view.php") : "$root/$view.php";

            return is_file($path) ? $path : null;
        };
        $isOwn = static function ($path) {
            return strpos(str_replace('\\', '/', (string)realpath($path)), '/theme-unify-shop') === false;
        };
        // Файл проекта, который сам ListCards не спрашивает и общий вид списка $through не зовёт.
        $own = static function ($view, $through = null) use ($file, $isOwn) {
            $path = $file($view);
            if ($path === null || !$isOwn($path)) {
                return null;
            }
            // Без комментариев: упомянуть вид — ещё не вывести его.
            $code = php_strip_whitespace($path);
            $isAsking = strpos($code, 'ListCards') !== false || ($through !== null && preg_match('~'.preg_quote($through, '~').'(?![\w-])~', $code));

            return $isAsking ? null : self::shortName($path);
        };
        if ($file('products/product-list-item') === null) {
            return ['off' => 'на этом сайте не тема магазина', 'partly' => []];
        }
        // Магазин обновили, а тему нет: её списки о своих карточках не спрашивают.
        if (($path = $file('products/product-list')) !== null && !$isOwn($path) && strpos(php_strip_whitespace($path), 'ListCards') === false) {
            return ['off' => 'установленная тема магазина своих карточек в списках ещё не выводит, обновите skeeks/theme-unify-shop до 2.2.1.39 или новее', 'partly' => []];
        }
        // Карточка проекта главнее, даже если его список спрашивает о своей.
        $card = [self::PRODUCT => ['products/product-list-item', 'товара'], self::BRAND => ['brands/brand-item', 'бренда'], self::COLLECTION => ['collections/collection-list-item', 'коллекции']][$source] ?? null;
        if ($card && ($path = $file($card[0])) !== null && $isOwn($path)) {
            return ['off' => "карточку {$card[1]} выводит файл проекта ".self::shortName($path).', он главнее', 'partly' => []];
        }
        if ($source === self::BRAND) {
            $name = $own('modules/cms/tree/brands');

            return ['off' => $name ? "страницу всех брендов выводит файл проекта $name" : null, 'partly' => []];
        }
        $partly = [];
        $pages = static function (array $views, string $what, $through) use ($own, &$partly) {
            foreach ($views as $view => $title) {
                if ($name = $own($view, $through)) {
                    $partly[] = "$what на странице «{$title}» выводит файл проекта $name: там останется прежний вид";
                }
            }
        };
        if ($source === self::PRODUCT) {
            if ($name = $own('products/product-list')) {
                $partly[] = "Каталог, бренды, коллекции, поиск и избранное выводит файл проекта $name: там останется карточка темы";
            } else {
                $pages(self::CATALOG + ['modules/shop/collection/view' => 'страницу коллекции', 'modules/cmsSearch/result/index' => 'поиск', 'modules/shop/favorite/index' => 'избранное'], 'Список товаров', 'products/product-list');
            }
            if ($name = $own('modules/shop/compare/index')) {
                $partly[] = "Сравнение выводит файл проекта $name: там останется прежний вид";
            }
            if ($name = $own(self::WIDGETS.'/products-stick')) {
                $partly[] = "Слайдеры товаров выводит файл проекта $name: в них останется карточка темы";
            }
            // Свои слайдеры проекта называет как угодно, а карточку темы они зовут напрямую.
            foreach ((array)($theme->pathMap['@app/views'] ?? []) as $path) {
                foreach (glob(\Yii::getAlias($path).'/'.self::WIDGETS.'/*.php') ?: [] as $rail) {
                    $code = basename($rail) !== 'products-stick.php' && $isOwn($rail) ? php_strip_whitespace($rail) : '';
                    if (strpos($code, 'products/product-list-item') !== false && strpos($code, 'ListCards') === false) {
                        $partly[] = 'Слайдер '.self::shortName($rail).' зовёт карточку темы напрямую: в нём останется она';
                    }
                }
            }
        } elseif ($source === self::COLLECTION) {
            if ($name = $own('collections/collection-list')) {
                $partly[] = "Коллекции в разделах и на страницах брендов выводит файл проекта $name: там останется карточка темы";
            } else {
                $pages(array_diff_key(self::CATALOG, ['modules/cms/tree/catalogs/no-col' => 1]), 'Список коллекций', 'collections/collection-list');
            }
            $pages(['modules/cms/tree/home' => 'главная'], 'Коллекции', null);
        } else {
            $views = ['modules/cms/tree/_sub-catalog' => 'страница подразделов', 'modules/cms/tree/_main-catalog' => 'главная каталога', 'widgets/TreeCmsWidget/home-catalog' => 'главная'];
            $pages($views, 'Разделы', null);
            $pages(['modules/cms/tree/sub-catalog' => 'страница подразделов'], 'Разделы', '_sub-catalog');
            $pages(['modules/cms/tree/main-catalog' => 'главная каталога'], 'Разделы', '_main-catalog');
            $pages(['modules/cms/tree/home' => 'главная'], 'Разделы', 'TreeCmsWidget/home-catalog');
            if ($name = $own('widgets/TreeCmsWidget/_one-home-catalog')) {
                $partly[] = "Плитку раздела на странице «главная» выводит файл проекта $name: там останется прежний вид";
            }
        }

        return ['off' => null, 'partly' => $partly];
    }

    private static function shortName(string $path): string
    {
        return ltrim(str_replace([str_replace('\\', '/', ROOT_DIR), '\\'], ['', '/'], str_replace('\\', '/', $path)), '/');
    }
}
