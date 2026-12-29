<?php
/**
 * Товарные блоки не берут готовый HTML из общего кеша, блоки других записей хранятся как раньше.
 * php -d short_open_tag=1 tests/product-widget-cache.php <vendor/autoload.php> [папка src проверяемой версии]
 * Настоящий виджет ядра, кеш в памяти, вместо базы — пустая SQLite.
 */
namespace {
    defined('YII_DEBUG') or define('YII_DEBUG', true);
    require $argv[1];
    require dirname($argv[1]).'/yiisoft/yii2/Yii.php';
    require ($argv[2] ?? dirname(__DIR__).'/src').'/helpers/ProductWidgetCache.php';

    use skeeks\cms\cmsWidgets\contentElements\ContentElementsCmsWidget;
    use skeeks\cms\models\CmsContentElement;
    use skeeks\cms\shop\helpers\ProductWidgetCache;
    use skeeks\cms\shop\models\ShopCmsContentElement;

    /** Виджет без запросов к базе; сохранённые настройки — из испытания. */
    class CacheTestWidget extends ContentElementsCmsWidget
    {
        public static $stored = [];
        public function initActiveQuery() { return $this; }
        public function render($view, $params = []) { return $GLOBALS['visitor']; }
        public function getSettings($useCache = true) { return self::$stored; }
    }
    class CacheTestSite extends \skeeks\cms\models\CmsSite
    {
        public $id = 1;
        public $cacheTag = 'site-1';
        public function __construct() {}
    }
    class CacheTestProduct extends ShopCmsContentElement {}

    function check($value, $message) { if (!$value) { fwrite(STDERR, "FAIL $message\n"); exit(1); } }

    error_reporting(E_ALL & ~E_DEPRECATED);
    new \yii\console\Application(['id' => 'product-widget-cache', 'basePath' => __DIR__, 'components' => [
        'db' => ['class' => \yii\db\Connection::class, 'dsn' => 'sqlite::memory:'],
        'cache' => ['class' => \yii\caching\ArrayCache::class],
        'cms' => static function () { return new class extends \yii\base\Component { public $element_max_code_length = 64; }; },
        'skeeks' => static function () { return new class extends \yii\base\Component { public $site; }; },
        'i18n' => ['translations' => ['skeeks/*' => ['class' => \yii\i18n\PhpMessageSource::class]]],
    ]]);
    // Модели записи нужна только своя таблица; строк в ней нет.
    \Yii::$app->db->createCommand('CREATE TABLE cms_content_element (id INTEGER PRIMARY KEY, cms_site_id INTEGER)')->execute();
    \Yii::$app->skeeks->site = new CacheTestSite();
    \Yii::setAlias('@webroot', __DIR__);

    $config = static function ($class, $flags) {
        return $flags + ['namespace' => 'test', 'contentElementClass' => $class];
    };
    /** Показ посетителю: через widget() или begin()/end(), между ними — действие шаблона. */
    $show = static function ($visitor, $config, $between = null) {
        $GLOBALS['visitor'] = $visitor;
        if (!$between) {
            return CacheTestWidget::widget($config);
        }
        ob_start();
        $widget = CacheTestWidget::begin($config);
        $between($widget);
        CacheTestWidget::end();

        return ob_get_clean();
    };
    $on = [
        'enabledRunCache' => ['enabledRunCache' => 'Y'],
        'is_cache'        => ['is_cache' => true, 'is_cache_unique_for_user' => false],
        'is_cache строкой' => ['is_cache' => '1', 'is_cache_unique_for_user' => '0'],
        'is_cache null'   => ['is_cache' => null, 'is_cache_unique_for_user' => false],
        'оба'             => ['enabledRunCache' => 'Y', 'is_cache' => true, 'is_cache_unique_for_user' => false],
    ];
    $products = [ShopCmsContentElement::class, '\\'.ShopCmsContentElement::class, CacheTestProduct::class];

    // До подключения кеш общий: иначе испытание ничего не доказывает. Записи прежней версии остаются в кеше.
    foreach ($on as $name => $flags) {
        foreach ($products as $class) {
            check($show('прежний', $config($class, $flags)) === 'прежний' && $show('другой', $config($class, $flags)) === 'прежний', "$name: без исправления блок берётся из кеша");
        }
    }
    ProductWidgetCache::register();

    foreach ($on as $name => $flags) {
        foreach ($products as $class) {
            $c = $config($class, $flags);
            check($show('А', $c) === 'А', "$name, $class: запись прежней версии не показана");
            check($show('Б', $c) === 'Б', "$name, $class: второй посетитель видит своё");
            check($show('В', $c, static function ($w) {}) === 'В', "$name, $class: begin/end");
            check($show('Г', $c, static function ($w) { $w->refresh(); }) === 'Г', "$name, $class: после refresh()");
        }
        // Включено не шаблоном, а сохранёнными настройками; потом ещё раз — их повторной загрузкой.
        CacheTestWidget::$stored = $flags;
        $c = $config(ShopCmsContentElement::class, []);
        $show('А', $c);
        check($show('Б', $c) === 'Б', "$name: сохранённые настройки");
        check($show('В', $c, static function ($w) { $w->refresh(); }) === 'В', "$name: сохранённые настройки после refresh()");
        CacheTestWidget::$stored = [];
        check($show('Г', $c, static function ($w) use ($flags) { \Yii::configure($w, $flags); }) === 'Г', "$name: включено в шаблоне после создания");
    }

    // Новости и статьи: кеш работает как раньше.
    foreach (['enabledRunCache', 'is_cache', 'оба'] as $name) {
        $c = $config(CmsContentElement::class, $on[$name]);
        \Yii::$app->cache->flush();
        $show('первый', $c);
        check($show('второй', $c) === 'первый', "$name: блок не товаров хранится");
        $show('первый', $c + ['label' => 'x'], static function ($w) {});
        check($show('второй', $c + ['label' => 'x'], static function ($w) {}) === 'первый', "$name: блок не товаров хранится, begin/end");
    }
    // Записанное товарным блоком не читает и версия без исправления: откат пакета не покажет чужое.
    \Yii::$app->cache->flush();
    foreach ($on as $name => $flags) {
        $show('новая версия', $config(ShopCmsContentElement::class, $flags));
    }
    \yii\base\Event::offAll();
    foreach ($on as $name => $flags) {
        check(strpos($show('прежняя '.$name, $config(ShopCmsContentElement::class, $flags)), 'прежняя') === 0, "$name: запись новой версии прежняя не читает");
    }
    echo "OK\n";
}
