<?php

namespace skeeks\cms\shop\blocks;

use skeeks\siteblocks\BlockError;
use skeeks\siteblocks\cache\DataTags;
use skeeks\siteblocks\source\CacheRule;
use skeeks\siteblocks\source\ContentRecords;
use skeeks\siteblocks\source\LinkSource;
use skeeks\siteblocks\source\SourceContext;
use yii\db\Expression;
use yii\db\Query;

/**
 * Дополнительное поле «Бренд» или «Коллекция» в шаблоне: item.props.brands[].name, те же поля, что у блока brand или collection.
 *
 * Поле заполнил автор, поэтому «есть показанные товары на этом сайте» здесь не требуется: дилер вправе назвать бренд, товаров которого нет.
 * Выключенного и удалённого бренда в блоке нет.
 */
abstract class ReferenceLinks implements LinkSource
{
    /** Поля, для которых пересчитывают товары сайта. */
    private const COUNTED = ['products_count', 'collections_count'];

    /** @var ReferenceSource|null */
    private $source;

    abstract protected function create(): ReferenceSource;

    /** Модель справочника. */
    abstract protected static function model(): string;

    /** Чья это страница: контроллер магазина. */
    abstract protected static function controller(): string;

    /** Слова для ошибок: «Бренда», «брендов», код ошибок. @return string[] */
    abstract protected static function words(): array;

    /** Поле шаблона => столбцы таблицы, от которых оно зависит. @return array<string, string[]> */
    abstract protected static function columns(): array;

    /**
     * Отпечаток связанных таблиц для полей, которые назвал шаблон.
     *
     * @param callable $uses fn (string $field): bool
     * @param Query $named номера записей, которые стоят в поле
     * @return string[]
     */
    abstract protected function more(callable $uses, Query $named): array;

    private function source(): ReferenceSource
    {
        return $this->source ??= $this->create();
    }

    public function fields(SourceContext $context): array
    {
        $fields = $this->source()->fields($context);

        return self::isShop($context) ? $fields : array_diff_key($fields, array_flip(self::COUNTED));
    }

    private static function isShop(SourceContext $context): bool
    {
        try {
            return (bool)ShownProducts::contentId($context);
        } catch (BlockError $e) { // товары на этом сайте не показывают, а бренды в поле назвать можно
            return false;
        }
    }

    /** Назвал ли шаблон поле, для которого нужны числа товаров. */
    private static function isCounted(SourceContext $context, string $path): bool
    {
        return (bool)array_filter(self::COUNTED, fn ($field) => $context->uses(ContentRecords::join($path, $field))) && self::isShop($context);
    }

    public function rows(array $ids, SourceContext $context, string $path): array
    {
        $ids = $this->visible($ids, $context);
        if ($ids && self::isCounted($context, $path)) {
            $context->expire($this->source()->counts($context)->until());
        }

        return $ids ? $this->source()->rows($ids, $context, $path) : [];
    }

    /**
     * Обмен и импорт меняют справочник мимо моделей, поэтому одних меток мало: в ключ блока входит отпечаток строк справочника, которые стоят в этом поле, по
     * столбцам, которые нужны шаблону. Это один короткий запрос на показ; числа товаров в нём не участвуют, у них свой срок.
     */
    public function rule(SourceContext $context, string $path, Query $named): ?CacheRule
    {
        $uses = fn (string $field) => $context->uses(ContentRecords::join($path, $field));
        $marks = [self::sum(static::model()::tableName(), ['id' => $named], ['is_active', 'code', 'name', ...array_merge(...array_values(array_filter(static::columns(), $uses, ARRAY_FILTER_USE_KEY)))]), ...$this->more($uses, $named)];
        if (self::isCounted($context, $path)) {
            ProductSignature::refreshSettings();
            $key = ShownProducts::key($context);
            if ($key === null) {
                return null;
            }
            $marks[] = serialize($key);
        }

        return new CacheRule([DataTags::files()], static::name().':'.md5(implode(';', $marks)));
    }

    /** Содержимое строк одним числом. Номер стоит внутри, поэтому перестановка значений между строками видна тоже. */
    protected static function sum(string $table, array $where, array $columns): string
    {
        $row = (new Query)->select(new Expression("COUNT(*), SUM(CRC32(CONCAT_WS('|', id, ".implode(', ', array_map(fn ($column) => "IFNULL([[$column]], '-')", array_unique($columns))).')))'))->from($table)->where($where)->createCommand(\Yii::$app->db)->queryOne(\PDO::FETCH_NUM);

        return implode('-', $row);
    }

    public function ids(array $refs, SourceContext $context): array
    {
        [$whose, $many, $code] = static::words();

        return array_map(fn ($ref) => ShownProducts::find(static::model(), $ref, $whose, $many, $code), $refs);
    }

    public function visible(array $ids, SourceContext $context): array
    {
        $found = $ids ? array_map('intval', (new Query)->select('id')->from(static::model()::tableName())->where(['id' => $ids, 'is_active' => 1])->column(\Yii::$app->db)) : [];

        return array_values(array_intersect($ids, $found));
    }

    public function current(SourceContext $context): ?int
    {
        $controller = \Yii::$app->controller;
        $class = static::controller();
        $model = $controller instanceof $class && $controller->action && $controller->action->id === 'view' ? $controller->getModel() : null;

        return $model && $model->is_active ? (int)$model->id : null;
    }
}
