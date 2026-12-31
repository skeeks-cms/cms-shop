<?php

namespace skeeks\cms\shop\blocks;

use skeeks\cms\shop\helpers\ListCards;
use skeeks\cms\shop\helpers\ProductCounts;
use skeeks\cms\shop\models\ShopBrand;
use skeeks\cms\shop\models\ShopCollection;
use skeeks\siteblocks\BlockError;
use skeeks\siteblocks\cache\DataTags;
use skeeks\siteblocks\source\CacheRule;
use skeeks\siteblocks\source\CheckedParams;
use skeeks\siteblocks\source\CountedSource;
use skeeks\siteblocks\source\Files;
use skeeks\siteblocks\source\ItemList;
use skeeks\siteblocks\source\Param;
use skeeks\siteblocks\source\RecordSource;
use skeeks\siteblocks\source\Sections;
use skeeks\siteblocks\source\SignedSource;
use skeeks\siteblocks\source\SourceContext;
use skeeks\siteblocks\source\SourceInterface;
use skeeks\siteblocks\template\Type;
use yii\base\Theme;
use yii\db\ActiveRecord;
use yii\db\Expression;
use yii\db\Query;

/**
 * Справочник магазина в блоке сайта: общее у брендов и коллекций.
 *
 * Справочники одни на все сайты установки, поэтому выводится только то, у чего на этом сайте есть показанные товары (ShownProducts), — и в списке,
 * и по номеру, и по связи. Числа товаров считаются заранее (ProductCounts) и отстают до десяти минут. Всё остальное сверяется при каждом показе: signature().
 */
abstract class ReferenceSource implements SourceInterface, CountedSource, CheckedParams, SignedSource, RecordSource
{
    /** @var array<string, string> справочник прямо сейчас, по одной сверке на страницу: directory() */
    private $directory = [];
    /** @var array<string, ProductCounts> */
    private $counts = [];
    private $isRefreshed = false;

    /** Модель справочника. */
    abstract protected function model(): string;

    /**
     * Столбцы, от которых зависят порядок и отбор блока с такими параметрами. Просмотров среди них быть не должно: они меняются при каждом показе страницы.
     *
     * @return string[]
     */
    abstract protected function directoryColumns(string $sort, array $params): array;

    /** @return array<string, array> порядок => ORDER BY; у popular и products порядок считается отдельно */
    abstract protected function orders(): array;

    /** Свой отбор источника. */
    abstract protected function filter(Query $query, array $params): void;

    /** Сколько показано товаров у каждой записи. @return array<int, int> */
    abstract protected function products(ProductCounts $counts): array;

    /** @return int[] записи, у которых показанный товар есть в разделе */
    abstract protected function inSection(ProductCounts $counts, int $sectionId): array;

    /** Всё, что шаблон выводит об этих записях, кроме чисел и просмотров. */
    abstract protected function content(array $ids, SourceContext $context): array;

    /**
     * @param string $path где запись стоит в шаблоне: '' — сама запись блока, props.brands[] — запись из дополнительного поля
     * @param array<int, ActiveRecord>|null $models эти же записи по номерам, если они уже прочитаны
     * @return array<int, array> номер => поля
     */
    abstract public function rows(array $ids, SourceContext $context, string $path = '', ?array $models = null): array;

    /** Поля одной записи. @return array<string, Type> */
    public function fields(SourceContext $context): array
    {
        return $this->type(null, $context)->fields();
    }

    /** Слова о записях для сообщений: [код ошибок, «Брендов», «Эти бренды»]. @return string[] */
    abstract protected function words(): array;

    /** @param string[] $sorts */
    protected function listParams(string $sort, array $sorts, string $has, string $hasTitle): array
    {
        return [
            'section' => Param::section('Только те, чьи товары есть в этом разделе каталога или его подразделах: код, путь, номер или current — открытый'),
            'ids' => Param::ids('Выбранные вручную: номера через запятую, порядок — как перечислены. Без показанных товаров не выйдут и они', 60),
            'exclude' => Param::ids('Кроме этих номеров; current — кроме открытой записи, а у брендов на странице коллекции — кроме её бренда', 60, true),
            'has' => Param::enum($hasTitle, [$has]),
            'min-products' => Param::int('Не меньше стольких показанных товаров. Без единого товара запись не выводится никогда', null, 1000000),
            'sort' => Param::enum($sort, $sorts),
            'limit' => Param::int('Сколько вывести, до 60', 12, 60),
            'skip' => Param::int('Пропустить первые N: они уже выведены другим блоком с тем же отбором и порядком', null, 1000, 0, 0),
        ];
    }

    public function check(array $params, SourceContext $context): array
    {
        // Открытой страницы ещё нет: отбор по ней сверяется при показе.
        $params = array_filter($params, fn ($value) => $value !== 'current');
        $this->all($params, $context);
        if (!isset($params['ids'])) {
            return [];
        }
        [$code, $many, $these] = $this->words();
        $known = (new Query)->select('id')->from($this->model()::tableName())->where(['id' => $params['ids']])->column(\Yii::$app->db);
        if ($unknown = array_diff($params['ids'], $known)) {
            throw new BlockError("$code.unknown", "$many с такими номерами нет: ".implode(', ', $unknown));
        }
        $hidden = array_diff($params['ids'], $this->all(['ids' => $params['ids']], $context));

        return $hidden ? [["$code.hidden", "$these сейчас не выводятся: ".implode(', ', $hidden).'. Запись выключена, или у неё нет товаров, которые магазин сейчас показывает на этом сайте']] : [];
    }

    /** Сколько записей подходит под параметры блока, без пределов limit и skip. */
    public function total(array $params, SourceContext $context): int
    {
        return count($this->all($params, $context));
    }

    public function load(array $params, SourceContext $context): ItemList
    {
        return $this->loadIds($this->ids($params, $context), $params, $context);
    }

    /** Записи, у которых на этом сайте есть показанные товары. @return int[] */
    public function shownIds(SourceContext $context): array
    {
        return array_keys(array_filter($this->products($this->counts($context))));
    }

    public function loadIds(array $ids, array $params, SourceContext $context): ItemList
    {
        return $this->listOf($ids, $context);
    }

    /** Включена ли запись и есть ли у неё товары, решил список темы: бренд без показанных товаров выйдет с числом 0. */
    public function loadRecords(array $models, SourceContext $context): ItemList
    {
        $this->refreshSettings(); // числа — те же, что в блоке
        $ids = array_map(fn ($model) => (int)$model->id, $models);

        return $this->listOf($ids, $context, array_combine($ids, $models));
    }

    public function listWarnings(?Theme $theme): array
    {
        return ListCards::warnings($this->words()[0], $theme);
    }

    private function listOf(array $ids, SourceContext $context, ?array $models = null): ItemList
    {
        $rows = $ids ? $this->rows($ids, $context, '', $models) : [];
        $rows = array_filter(array_map(fn ($id) => $rows[$id] ?? null, array_combine($ids, $ids)));
        $table = trim($this->model()::tableName(), '{}%');

        return new ItemList(array_values($rows), array_map(fn ($id) => "$table:$id", array_keys($rows)), $this->counts($context)->until());
    }

    public function ids(array $params, SourceContext $context): array
    {
        return array_slice($this->all($params, $context), $params['skip'] ?? 0, $params['limit']);
    }

    public function visible(array $ids, array $params, SourceContext $context): array
    {
        // Справочник короткий: весь нынешний список дешевле, чем сверка прежнего, и новый порядок виден сразу.
        return $this->ids($params, $context);
    }

    /** @return int[] все подходящие, по порядку */
    private function all(array $params, SourceContext $context): array
    {
        $counts = $this->counts($context);
        $context->expire($counts->until());
        $least = max(1, $params['min-products'] ?? 1);
        $products = array_filter($this->products($counts), fn ($count) => $count >= $least);
        if (isset($params['ids'])) {
            $products = array_intersect_key($products, array_flip($params['ids']));
        }
        if (isset($params['exclude'])) {
            // Исключать на этой странице нечего — список остаётся целым.
            $products = array_diff_key($products, array_flip(array_map(fn ($id) => $id === 'current' ? (int)ShownProducts::opened($this->words()[0], $context) : $id, $params['exclude'])));
        }
        if (isset($params['section'])) {
            $products = array_intersect_key($products, array_flip($this->inSection($counts, (int)Sections::find($params['section'], (int)$context->site->id)->id)));
        }
        $query = (new Query)->select('t.id')->from(['t' => $this->model()::tableName()])->where(['t.is_active' => 1]);
        $this->filter($query, $params);
        if (!$products) {
            return [];
        }
        // Номеров бывает и десять тысяч: параметрами запроса их не передать.
        $query->andWhere(new Expression('t.id IN ('.implode(',', array_keys($products)).')'));
        $sort = self::sort($params);
        $ids = array_map('intval', $query->orderBy($this->orders()[$sort] ?? ['t.id' => SORT_ASC])->column(\Yii::$app->db));
        // При равных числах порядок решает номер: иначе записи повторяются и пропадают.
        if ($sort === 'products') {
            usort($ids, fn ($a, $b) => [$products[$b], $a] <=> [$products[$a], $b]);
        } elseif ($sort === null) {
            $order = array_flip($params['ids']);
            usort($ids, fn ($a, $b) => $order[$a] <=> $order[$b]);
        }

        return $ids;
    }

    public function cache(array $params, SourceContext $context): ?CacheRule
    {
        $this->refreshSettings();
        $key = ShownProducts::key($context);
        if ($key === null) {
            return null;
        }

        return new CacheRule([DataTags::schema(), DataTags::tree((int)$context->site->id), DataTags::files(), (new ShopBrand)->getTableCacheTag(), (new ShopCollection)->getTableCacheTag()], md5(serialize($key)));
    }

    /** Настройки магазина ядро помнит часами: изменённые мимо модели, они разошлись бы с базой. От них зависят и числа товаров. */
    private function refreshSettings(): void
    {
        $this->isRefreshed = $this->isRefreshed || ProductSignature::refreshSettings();
    }

    public function prepare(array $params, SourceContext $context): void
    {
        // Перебор каталога — до снимка базы: внутри него ни считать надолго, ни сохранять в общий кеш нельзя.
        $this->counts = [];
        $this->counts($context)->until();
        isset($params['section']) && $this->inSection($this->counts($context), 0);
        $this->directory = [];
    }

    public function signature(array $ids, array $params, SourceContext $context): ?string
    {
        // У списка темы параметров нет: состав и порядок решила она, и сверять весь справочник незачем.
        return md5(serialize([$params ? $this->directory($params) : '', $ids, $ids ? $this->content($ids, $context) : []]));
    }

    private static function sort(array $params): ?string
    {
        return $params['sort'] ?? (isset($params['ids']) ? null : 'own');
    }

    /**
     * Действующий справочник несколькими суммами: выключили, переставили, переименовали, добавили — виден новый состав, а не только изменённая запись.
     * Сверка идёт при каждом показе по всей таблице, поэтому в ней только столбцы, от которых зависит этот блок, а множитель-номер отличает перестановку.
     */
    private function directory(array $params): string
    {
        $sums = ['COUNT(*)', 'SUM(id)', ...array_map(fn ($column) => 'SUM(id * '.($column === 'name' || str_ends_with($column, 'alpha2') ? "CRC32($column)" : $column).')', $this->directoryColumns((string)self::sort($params), $params))];

        return $this->directory[implode($sums)] ??= implode('-', (array)(new Query)->select(new Expression(implode(', ', $sums)))->from($this->model()::tableName())->where(['is_active' => 1])->createCommand(\Yii::$app->db)->queryOne(\PDO::FETCH_NUM));
    }

    public function counts(SourceContext $context): ProductCounts
    {
        return $this->counts[md5(serialize([(int)$context->site->id, ShownProducts::key($context)]))] ??= ShownProducts::counts($context);
    }

    public function placeScopes(array $params, SourceContext $context): array
    {
        return isset($params['section']) ? [['tree', (int)Sections::find($params['section'], (int)$context->site->id)->id]] : [];
    }

    /** Поля записи, на которую ссылаются: у товара и у коллекции одни. @return array<string, Type> */
    public static function linkFields(string $image): array
    {
        return ['id' => Type::int()->about('Номер'), 'code' => Type::string()->about('Код'), 'name' => Type::string()->about('Название'), 'url' => Type::url()->about('Адрес страницы'), 'image' => Type::image()->about($image)];
    }

    /** @param ShopBrand[]|ShopCollection[] $models @return array<int, array> */
    public static function links(array $models, string $field, string $image, SourceContext $context, bool $isLogo = false): array
    {
        $files = $context->uses("$field.image") ? Files::load(array_map(fn ($model) => $model->$image, $models)) : [];

        return array_map(fn ($model) => ['id' => (int)$model->id, 'code' => $model->code, 'name' => (string)$model->name, 'url' => (string)$model->getUrl(),
            'image' => $context->image($files[(int)$model->$image] ?? null, (string)$model->name, (string)$model->code, $isLogo)], $models);
    }

    /** @return array<string, string> код страны => название */
    protected static function countries(array $codes): array
    {
        $codes = array_values(array_unique(array_filter($codes)));

        return $codes ? (new Query)->select(['name', 'alpha2'])->from('{{%cms_country}}')->where(['alpha2' => $codes])->orderBy(['alpha2' => SORT_ASC])->indexBy('alpha2')->column(\Yii::$app->db) : [];
    }

    /** Строки справочника как есть: для подписи. */
    protected static function plain(string $table, array $columns, array $ids): array
    {
        return $ids ? (new Query)->select($columns)->from($table)->where(['id' => $ids])->orderBy(['id' => SORT_ASC])->all(\Yii::$app->db) : [];
    }
}
