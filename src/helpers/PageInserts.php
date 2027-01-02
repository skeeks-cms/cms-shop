<?php

namespace skeeks\cms\shop\helpers;

use skeeks\cms\controllers\SavedFilterController;
use skeeks\cms\shop\models\ShopCmsContentElement;
use skeeks\siteblocks\SiteBlocks;
use yii\base\Theme;
use yii\helpers\Html;

/**
 * Вставки в штатные страницы темы: своё под ценой товара, над списком, карточкой внутри сетки. Что и где показать, решает место пакета skeeks/cms-site-blocks; тема только
 * называет точку. Без пакета и без назначения ответ пустой и ничего не стоит.
 */
class PageInserts
{
    const PRODUCT_PRICE = 'product-price';
    const PRODUCT_TEXT = 'product-text';
    const PRODUCT_END = 'product-end';
    const CATALOG_TOP = 'catalog-top';
    const CATALOG_BOTTOM = 'catalog-bottom';
    const CATALOG_AD = 'catalog-ad';
    const SEARCH_EMPTY = 'search-empty';
    const NOT_FOUND = 'not-found';

    /** Колонка сетки со вставкой. Карточкой товара она не считается: ни в числах, ни в подгрузке, ни в событиях. */
    const AD_CLASS = 'sx-insert-card';

    /** Страницы-каталоги: у поиска, избранного и сравнения сетка та же, а вставок в ней нет. */
    private const CATALOGS = ['cms/tree/view', 'cms/saved-filter/view', 'shop/brand/view', 'shop/collection/view'];

    /** Файл темы, в котором стоит точка места: по нему видно, что страницу выводит проект. */
    const FILES = [
        self::PRODUCT_PRICE  => ['modules/cms/content-element/product/default', 'modules/cms/content-element/product/minimal', 'modules/cms/content-element/product/mobile'],
        self::PRODUCT_TEXT   => ['modules/cms/content-element/product/default', 'modules/cms/content-element/product/minimal', 'modules/cms/content-element/product/mobile'],
        self::PRODUCT_END    => ['modules/cms/content-element/product/default', 'modules/cms/content-element/product/minimal', 'modules/cms/content-element/product/mobile'],
        self::CATALOG_TOP    => ['products/product-list', 'collections/collection-list'],
        self::CATALOG_BOTTOM => ['products/product-list', 'collections/collection-list'],
        self::CATALOG_AD     => ['products/product-list', 'collections/collection-list'],
        self::SEARCH_EMPTY   => ['modules/cmsSearch/result/index'],
        self::NOT_FOUND      => ['modules/cms/error/error'],
    ];

    /** Вставки места подряд. @param ShopCmsContentElement|null $model товар страницы вместе с выбранным вариантом */
    public static function html(string $place, $model = null): string
    {
        return self::isOn() ? implode("\n", array_column(SiteBlocks::inserts($place, $model), 'html')) : '';
    }

    /** То же в ширину страницы: место стоит вне контейнера темы. */
    public static function wide(string $place, $model = null): string
    {
        $html = self::html($place, $model);

        return $html === '' ? '' : '<div class="container sx-container">'.$html.'</div>';
    }

    /**
     * Вставки вокруг сетки и внутри неё. Одни на страницу: у первого списка каталога.
     *
     * @param \yii\web\View $view
     * @param \yii\data\BaseDataProvider $dataProvider список, который сейчас выводится
     * @param string $columns классы колонки сетки
     * @return array{top: string, bottom: string, after: \Closure|null} after — для ListView::$afterItem
     */
    public static function around($view, $dataProvider, string $columns): array
    {
        $none = ['top' => '', 'bottom' => '', 'after' => null];
        $controller = \Yii::$app->controller;
        if (!self::isOn() || !$controller || !in_array($controller->route, self::CATALOGS, true) || isset($view->params['sxInserts'])) {
            return $none;
        }
        $view->params['sxInserts'] = true;
        $count = count($dataProvider->getModels());
        $request = \Yii::$app->request;
        $isFirst = !$dataProvider->pagination || $dataProvider->pagination->getPage() === 0;
        // Список пуст — сказать об этом дело темы. Подгрузка берёт из ответа одни карточки.
        if (!$count || (!$isFirst && $request->isAjax)) {
            return $none;
        }
        $ads = [];
        foreach ($isFirst ? SiteBlocks::inserts(self::CATALOG_AD, null, self::isFiltered()) : [] as $insert) {
            // Карточек меньше, чем номер места, — последней.
            $ads[min($insert['after'], $count) - 1][] = Html::tag('div', $insert['html'], ['class' => trim($columns.' '.self::AD_CLASS)]);
        }

        return ['top' => self::html(self::CATALOG_TOP), 'bottom' => self::html(self::CATALOG_BOTTOM), 'after' => $ads ? function ($model, $key, $index) use ($ads) {
            return isset($ads[$index]) ? "\n".implode("\n", $ads[$index]) : null;
        } : null];
    }

    /** Посетитель отобрал список. Подборка — тоже отбор: выбор одного значения ведёт именно на неё. Порядок и «в наличии» списка не сужают. */
    public static function isFiltered(): bool
    {
        if (\Yii::$app->controller instanceof SavedFilterController) {
            return true;
        }
        $request = \Yii::$app->request;
        $text = $request->get('f');
        $data = is_string($text) ? json_decode((string)base64_decode(str_replace(' ', '+', $text)), true) : [];
        $data = is_array($data) ? $data + (array)$request->post() : (array)$request->post();
        foreach (array_diff_key($data, ['s' => 1, 'a' => 1, 'sx-catalog-view' => 1, $request->csrfParam => 1]) as $values) {
            $isSet = false;
            $values = is_array($values) ? $values : [$values];
            array_walk_recursive($values, function ($value) use (&$isSet) { $isSet = $isSet || ($value !== null && $value !== '' && $value !== false); });
            if ($isSet) {
                return true;
            }
        }

        return false;
    }

    private static function isOn(): bool
    {
        return \Yii::$app->has('siteBlocks') && method_exists(SiteBlocks::class, 'inserts');
    }

    /**
     * Где вставка не покажется из-за файлов проекта.
     *
     * @param Theme|null $theme тема, с которой посетитель видит страницы сайта
     * @return array{off: string|null, partly: string[]}
     */
    public static function warnings(string $place, ?Theme $theme): array
    {
        $root = \Yii::getAlias('@app/views');
        $own = [];
        $known = 0;
        foreach (self::FILES[$place] ?? [] as $view) {
            $path = $theme ? $theme->applyTo("$root/$view.php") : "$root/$view.php";
            if (!is_file($path)) {
                continue;
            }
            // Без комментариев: упомянуть вставки — ещё не вывести их.
            if (strpos(php_strip_whitespace($path), 'PageInserts') !== false) {
                $known++;
                continue;
            }
            $own[$view] = strpos(str_replace('\\', '/', (string)realpath($path)), '/theme-unify-shop') === false ? ListCards::shortName($path) : null;
        }
        if (!$known) {
            $files = array_filter($own);

            return ['off' => $files ? 'страницу выводит файл проекта '.implode(', ', $files) : ($own ? 'установленная тема магазина вставок ещё не выводит, обновите skeeks/theme-unify-shop' : 'на этом сайте не тема магазина'), 'partly' => []];
        }
        $partly = [];
        $names = ['modules/cms/content-element/product/mobile' => 'На телефоне', 'products/product-list' => 'В списке товаров', 'collections/collection-list' => 'В списке коллекций'];
        foreach (array_filter($own) as $view => $file) {
            // Другой вид страницы товара на сайте не выбран — и файл его не важен.
            if (isset($names[$view]) || ($theme->product_page_view_file ?? 'default') === basename($view)) {
                $partly[] = ($names[$view] ?? 'На компьютере')." вставки не будет: страницу выводит файл проекта $file";
            }
        }
        foreach (strpos($place, 'catalog-') === 0 ? ['modules/cms/tree/catalogs/left-col' => 'раздел каталога', 'modules/cms/tree/catalogs/no-col' => 'раздел каталога без фильтра сбоку', 'modules/cms/tree/catalog' => 'раздел каталога', 'modules/shop/brand/view' => 'страницу бренда', 'modules/shop/collection/view' => 'страницу коллекции'] : ['modules/cms/content-element/product' => 'страницу товара'] as $view => $title) {
            $path = $theme ? $theme->applyTo("$root/$view.php") : "$root/$view.php";
            if (strpos($place, 'catalog-') !== 0 && strpos($place, 'product-') !== 0 || !is_file($path) || strpos(str_replace('\\', '/', (string)realpath($path)), '/theme-unify-shop') !== false) {
                continue;
            }
            $code = php_strip_whitespace($path);
            if (!preg_match('~PageInserts|products/product-list(?![\w-])|collections/collection-list(?![\w-])|catalogs/|content-element/product/|RecordPage|BrandPage|CollectionPage~', $code)) {
                $partly[] = mb_strtoupper(mb_substr($title, 0, 1)).mb_substr($title, 1)." целиком выводит файл проекта ".ListCards::shortName($path).': вставки там не будет';
            }
        }

        return ['off' => null, 'partly' => $partly];
    }
}
