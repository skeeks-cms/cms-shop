<?php

namespace skeeks\cms\shop\helpers;

use skeeks\cms\shop\models\ShopCmsContentElement;
use skeeks\siteblocks\SiteBlocks;
use yii\base\Theme;

/**
 * Своя карточка товара в списках темы: каталог, поиск, избранное, слайдеры. Какие товары показать, решает список, а вид карточки — шаблон,
 * назначенный месту «список» пакета skeeks/cms-site-blocks. Без пакета и без назначения ответ — null, и тема выводит штатную.
 */
class ProductListCards
{
    /** Страницы, чей список одинаков у всех: раздел, бренд, коллекция. У поиска и избранного сочетаний слишком много, чтобы их хранить. */
    private const KEPT = ['cms/tree/view', 'shop/brand/view', 'shop/collection/view', 'cms/saved-filter/view'];

    /** Что бывает в адресе такой страницы без фильтра и порядка. */
    private const PAGE = ['id', 'page'];
    /** Дальше заходят редко, а поисковые роботы — по одному разу на каждую: хранить их незачем. */
    private const DEEP = 5;

    /** Страницы, которые проект заменяет чаще всего, и общий вид, через который они выводят товары. */
    private const PAGES = [
        'modules/cms/tree/catalogs/left-col' => 'раздел каталога', 'modules/cms/tree/catalogs/no-col' => 'раздел каталога без фильтра сбоку', 'modules/shop/brand/view' => 'страницу бренда',
        'modules/shop/collection/view' => 'страницу коллекции', 'modules/cmsSearch/result/index' => 'поиск', 'modules/shop/favorite/index' => 'избранное',
    ];
    private const WIDGETS = 'widgets/ContentElementsCmsWidget';

    /**
     * @param ShopCmsContentElement[] $models товары списка по порядку
     * @param string $cardFile штатная карточка темы. Проект заменил её своей — работает его файл
     * @return array<int, string>|null номер товара => HTML
     */
    public static function of(array $models, string $cardFile): ?array
    {
        if (!$models || !\Yii::$app->has('siteBlocks') || !method_exists(SiteBlocks::class, 'listCards') || !self::isStandard($cardFile)) {
            return null;
        }
        foreach ($models as $model) {
            if (!$model instanceof ShopCmsContentElement || !$model->shopProduct) {
                return null;
            }
        }

        return SiteBlocks::listCards('product', array_values($models), self::isKept());
    }

    /** Штатную карточку этой страницы выводит файл темы, а не проекта. */
    private static function isStandard(string $cardFile): bool
    {
        $file = \Yii::getAlias('@app/views/products/product-list-item.php');
        $theme = \Yii::$app->view->theme;

        return realpath($theme instanceof Theme ? $theme->applyTo($file) : $file) === realpath($cardFile);
    }

    /**
     * Где назначенная карточка не подействует из-за файлов проекта: ProductSource::listWarnings().
     *
     * @param Theme|null $theme тема, с которой посетитель видит страницы сайта
     * @return array{off: string|null, partly: string[]}
     */
    public static function warnings(?Theme $theme): array
    {
        $root = \Yii::getAlias('@app/views');
        $file = static function ($view) use ($theme, $root) {
            $path = $theme ? $theme->applyTo("$root/$view.php") : "$root/$view.php";

            return is_file($path) ? $path : null;
        };
        $isOwn = static function ($path) {
            return strpos(str_replace('\\', '/', (string)realpath($path)), '/theme-unify-shop') === false;
        };
        $own = static function ($view) use ($file, $isOwn) {
            $path = $file($view);

            return $path !== null && $isOwn($path) ? $path : null;
        };
        $name = static function ($path) {
            return ltrim(str_replace([str_replace('\\', '/', ROOT_DIR), '\\'], ['', '/'], str_replace('\\', '/', $path)), '/');
        };
        $calls = static function ($path, $text) {
            // Без комментариев: упомянуть вид — ещё не вывести его.
            return strpos(php_strip_whitespace($path), $text) !== false;
        };
        if ($file('products/product-list-item') === null) {
            return ['off' => 'на этом сайте не тема магазина', 'partly' => []];
        }
        if ($path = $own('products/product-list-item')) {
            return ['off' => 'карточку товара выводит файл проекта '.$name($path).', он главнее', 'partly' => []];
        }
        $partly = [];
        $class = 'ProductListCards';
        if (($path = $own('products/product-list')) && !$calls($path, $class)) {
            $partly[] = 'Каталог, бренды, коллекции, поиск и избранное выводит файл проекта '.$name($path).': там останется карточка темы';
        } else {
            foreach (self::PAGES as $view => $title) {
                if (($path = $own($view)) && !$calls($path, 'products/product-list') && !$calls($path, $class)) {
                    $partly[] = 'Список товаров на странице «'.$title.'» выводит файл проекта '.$name($path).': там останется прежний вид';
                }
            }
        }
        if (($path = $own(self::WIDGETS.'/products-stick')) && !$calls($path, $class)) {
            $partly[] = 'Слайдеры товаров выводит файл проекта '.$name($path).': в них останется карточка темы';
        }
        // Свои слайдеры проекта называет как угодно, а карточку темы они зовут напрямую.
        foreach ((array)($theme->pathMap['@app/views'] ?? []) as $path) {
            foreach (glob(\Yii::getAlias($path).'/'.self::WIDGETS.'/*.php') ?: [] as $rail) {
                if (basename($rail) !== 'products-stick.php' && $isOwn($rail) && $calls($rail, 'products/product-list-item') && !$calls($rail, $class)) {
                    $partly[] = 'Слайдер '.$name($rail).' зовёт карточку темы напрямую: в нём останется она';
                }
            }
        }

        return ['off' => null, 'partly' => $partly];
    }

    private static function isKept(): bool
    {
        $request = \Yii::$app->request;
        $route = \Yii::$app->controller ? \Yii::$app->controller->route : '';

        return $request->isGet && !$request->isAjax && in_array($route, self::KEPT, true) && !array_diff(array_keys($request->get()), self::PAGE) && (int)$request->get('page', 1) <= self::DEEP;
    }
}
