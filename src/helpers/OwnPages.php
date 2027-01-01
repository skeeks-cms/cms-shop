<?php

namespace skeeks\cms\shop\helpers;

use skeeks\cms\shop\controllers\BrandController;
use skeeks\cms\shop\controllers\CollectionController;
use skeeks\siteblocks\SiteBlocks;
use yii\base\Theme;
use yii\db\ActiveRecord;

/**
 * Своя страница бренда или коллекции: вид — шаблон, назначенный месту «страница» пакета skeeks/cms-site-blocks. Без пакета, без назначения и при любой ошибке ответ — null, и
 * тема выводит штатную.
 *
 * Каталог, крошки, заголовок и разметку даёт класс темы: params['siteBlocks']['shopPages'][brand|collection]. Им же пользуется штатная страница.
 */
class OwnPages
{
    const BRAND = 'brand';
    const COLLECTION = 'collection';

    private const VIEWS = [self::BRAND => 'modules/shop/brand', self::COLLECTION => 'modules/shop/collection'];

    /**
     * Спрашивают контроллеры, когда активность, адрес, счётчик и метаданные уже решены.
     *
     * @param string $source BRAND или COLLECTION
     */
    public static function of(string $source, ActiveRecord $model): ?string
    {
        if (!\Yii::$app->has('siteBlocks') || !method_exists(SiteBlocks::class, 'sourcePage') || !SiteBlocks::arePagesEnabled()) {
            return null;
        }
        self::answerFilters($source, $model);

        return SiteBlocks::sourcePage($source, $model);
    }

    /** Бренд или коллекция, чья страница сейчас открыта; null — открыта другая. Выключенная запись — ответ 404, её страницы нет. */
    public static function opened(string $source): ?ActiveRecord
    {
        $class = [self::BRAND => BrandController::class, self::COLLECTION => CollectionController::class][$source];
        $controller = \Yii::$app->controller;

        $model = $controller instanceof $class && $controller->action && $controller->action->id === 'view' ? $controller->getModel() : null;

        return $model && $model->is_active ? $model : null;
    }

    /**
     * Фильтры приходят на страницу вторым запросом, и нужен от неё один каталог. Поэтому ни шаблон, ни его блоки здесь не собираются. Запрос узнаётся по контейнеру,
     * который бывает только на своей странице; шаблон не спрашивается: из просмотра черновика отбор уходит на обычный адрес, где этого шаблона ещё нет.
     */
    private static function answerFilters(string $source, ActiveRecord $model): void
    {
        $class = self::pageClass($source);
        $request = \Yii::$app->request;
        // Подгрузка после фильтров приходит без заголовка X-Pjax, а контейнер называет в адресе: PjaxLazyLoad::requiresPjax()
        $box = $request->headers->get('X-Pjax') ? $request->headers->get('X-Pjax-Container') : ($request->isAjax ? $request->get('_pjax') : '');
        if (!$class || !is_string($box) || explode(' ', $box)[0] !== '#'.$class::OWN_PJAX) {
            return;
        }
        if ($page = self::themePage($source, $model)) {
            $page->head();
            $page->catalog(); // отвечает сам и заканчивает запрос
        }
    }

    /** Помощник темы для этой страницы; null — тема без него. */
    public static function themePage(string $source, ActiveRecord $model)
    {
        if (self::whyNoCatalog($source, \Yii::$app->view->theme) !== null) {
            return null;
        }
        $class = self::pageClass($source);

        return $class::own($model, \Yii::$app->view);
    }

    /** @return class-string|null RecordPage темы магазина */
    public static function pageClass(string $source): ?string
    {
        $class = \Yii::$app->params['siteBlocks']['shopPages'][$source] ?? null;

        return $class && class_exists($class) ? $class : null;
    }

    /**
     * Почему на этом сайте нет готового каталога; null — есть.
     *
     * @param Theme|null $theme тема, с которой посетитель видит страницы сайта
     */
    public static function whyNoCatalog(string $source, ?Theme $theme): ?string
    {
        if (self::file('products/product-list', $theme) === null) {
            return 'на этом сайте не тема магазина';
        }

        return self::pageClass($source) && self::file(self::VIEWS[$source].'/_catalog', $theme) !== null ? null : 'установленная тема магазина его ещё не умеет, обновите skeeks/theme-unify-shop до 2.2.1.41 или новее';
    }

    /**
     * Файл проекта, который сейчас выводит страницу вместо темы; null — её выводит тема.
     *
     * @param string $part view — вся штатная страница, _catalog — часть «catalog»
     */
    public static function projectView(string $source, ?Theme $theme, string $part = 'view'): ?string
    {
        $file = self::file(self::VIEWS[$source].'/'.$part, $theme);
        $path = $file === null ? '' : str_replace('\\', '/', (string)realpath($file));

        return $path === '' || strpos($path, '/theme-unify-shop') !== false ? null : ltrim(str_replace([str_replace('\\', '/', ROOT_DIR)], [''], str_replace('\\', '/', $file)), '/');
    }

    /** Класс проекта, который выводит страницу сам; null — её выводит контроллер магазина. */
    public static function projectController(string $source): ?string
    {
        $standard = 'skeeks\cms\shop\controllers\\'.ucfirst($source).'Controller';
        try {
            $module = \Yii::$app->getModule('shop');
            $class = $module && isset($module->controllerMap[$source]) ? $module->controllerMap[$source] : $standard;
            $class = is_array($class) ? $class['class'] ?? $class['__class'] ?? '' : $class;
            $owner = (new \ReflectionMethod($class, 'actionView'))->getDeclaringClass()->getName();
        } catch (\Throwable $e) {
            return 'его не удалось прочитать';
        }

        return $owner === $standard ? null : $owner;
    }

    private static function file(string $view, ?Theme $theme): ?string
    {
        $path = \Yii::getAlias('@app/views')."/$view.php";
        $path = $theme ? $theme->applyTo($path) : $path;

        return is_file($path) ? $path : null;
    }
}
