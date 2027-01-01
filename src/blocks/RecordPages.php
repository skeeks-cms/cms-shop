<?php

namespace skeeks\cms\shop\blocks;

use skeeks\cms\models\CmsSite;
use skeeks\cms\shop\helpers\OwnPages;
use skeeks\siteblocks\BlockError;
use skeeks\siteblocks\cache\DataTags;
use skeeks\siteblocks\page\OpenedPage;
use skeeks\siteblocks\source\PageSource;
use skeeks\siteblocks\source\SourceContext;
use skeeks\siteblocks\template\CheckResult;
use skeeks\siteblocks\template\Issue;
use skeeks\siteblocks\template\liquid\element\RecordPartTag;
use skeeks\siteblocks\template\Type;
use yii\base\Theme;
use yii\db\ActiveQuery;
use yii\db\ActiveRecord;
use yii\db\Expression;
use yii\db\Query;

/**
 * Страница бренда или коллекции своим шаблоном: params['siteBlocks']['pageSources'] пакета skeeks/cms-site-blocks. Данные item — те же, что у карточки (ReferenceSource),
 * а каталог, крошки, заголовок и разметку даёт тема, тем же кодом, что и штатной странице (OwnPages::themePage()).
 */
abstract class RecordPages implements PageSource
{
    /** Код источника блоков: brand, collection. */
    abstract protected function code(): string;

    /** Модель справочника. @return class-string<ActiveRecord> */
    abstract protected function model(): string;

    /** Слова для сообщений: [«бренд», «Бренд», «страницу бренда», «Бренда», «брендов»]. @return string[] */
    abstract protected function words(): array;

    /** Что есть у штатной страницы сверх карточки. @return array<string, Type> */
    abstract protected function more(): array;

    /** Значения этих полей: каждое считается, только если шаблон его назвал. @return array<string, callable(): mixed> */
    abstract protected function moreValues(ActiveRecord $record, SourceContext $context, bool $isShown): array;

    /** Чего посетитель и поисковик лишатся без поля: поле => текст совета. @return array<string, string> */
    abstract protected function moreAdvice(): array;

    /** Подсказки к полям, которых нет. @return array<string, string> */
    abstract protected function moreHints(): array;

    public function partTag(): string
    {
        return RecordPartTag::class;
    }

    public function kindOf(ActiveRecord $record): ?int
    {
        return null;
    }

    public function pageType(?int $kind, SourceContext $context): Type
    {
        $card = $this->source()->type(null, $context);

        return Type::object($card->name, fn () => $card->fields() + $this->more() + ['text' => Type::html()->about('Полное описание, очищенное: без блоков, форм и скриптов. Как на штатной странице, с видео и блоками, — часть {% part "text" %}; а поле годится, чтобы спросить, есть ли описание: {% if item.text %}')])
            ->about($card->title)->hints(['description' => 'Полное описание — {% part "text" %}, краткое — item.intro', 'description_full' => 'Полное описание — {% part "text" %}'] + $this->moreHints() + array_diff_key($card->hints, ['text' => 1] + $this->more()));
    }

    public function pageItem(ActiveRecord $record, SourceContext $context, bool $isShown): array
    {
        // Показать запись решил контроллер: у бренда без товаров на этом сайте страница тоже есть, с числом 0.
        $item = $this->source()->loadRecords([$record], $context)->items[0] + ['text' => $context->uses('text') ? $context->html($record->description_full) : null];
        foreach ($this->moreValues($record, $context, $isShown) as $name => $value) {
            $item[$name] = $context->uses($name) ? $value() : null;
        }

        return $item;
    }

    public function pageText(ActiveRecord $record): string
    {
        return (string)$record->description_full;
    }

    public function pageTags(ActiveRecord $record, CmsSite $site): array
    {
        return [DataTags::tree((int)$site->id), $record->getTableCacheTag()];
    }

    public function openPage(ActiveRecord $record): OpenedPage
    {
        return new ThemePage($this->code(), $record);
    }

    public function pageProblems(CheckResult $check, ?Theme $theme): array
    {
        return in_array('catalog', $check->parts, true) && ($why = OwnPages::whyNoCatalog($this->code(), $theme)) !== null
            ? [new Issue('part.catalog', "Часть «catalog» на этом сайте не выйдет: $why", 'item')] : [];
    }

    public function pageAdvice(CheckResult $check): array
    {
        if (!$check->parsed) {
            return [];
        }
        $advice = [];
        if (!in_array('catalog', $check->parts, true)) {
            $advice[] = new Issue('page.catalog', 'Товаров с фильтром, порядком и подгрузкой на странице не будет: их выводит {% part "catalog" %}', 'item');
        }
        if (!in_array('schema', $check->parts, true)) {
            $advice[] = new Issue('page.schema', 'Поисковики не узнают из микроразметки, что это страница-каталог и какие в ней товары. Поставьте {% part "schema" %}: место любое, посетителю её не видно', 'item');
        }
        if (!array_filter($check->samples, fn ($sample) => stripos($sample, '<h1') !== false)) {
            $advice[] = new Issue('page.h1', 'На странице не будет заголовка h1, а у штатной он есть: поисковики узнают из него, о чём страница. Поставьте <h1>{{ item.name }}</h1>', 'item');
        }

        foreach ($this->moreAdvice() as $name => $text) {
            if (!array_filter($check->uses, fn ($use) => preg_match("~^item\\.$name\\b~", $use))) {
                $advice[] = new Issue("page.$name", $text, 'item');
            }
        }

        return $advice;
    }

    public function pageWarnings(?int $kind, ?ActiveRecord $record, ?Theme $theme, SourceContext $context): array
    {
        [$one, , $page] = $this->words();
        $result = [];
        if ($record && !$record->is_active) {
            $result[] = "Запись «{$record->name}» ($one) выключена: её страница отвечает 404, и с шаблоном тоже";
        } elseif ($record && !$this->pageQuery(null, $context)->andWhere([$record::tableName().'.id' => $record->id])->exists()) {
            $result[] = "У записи «{$record->name}» ($one) на этом сайте нет показанных товаров: каталог на её странице будет пустым";
        }
        if (($why = OwnPages::whyNoCatalog($this->code(), $theme)) !== null) {
            $result[] = "Части «catalog» и «schema», крошки и заголовок окна штатной страницы не выйдут: $why";
        }
        if (($file = OwnPages::projectView($this->code(), $theme)) !== null) {
            $result[] = "Сейчас $page выводит файл проекта $file. Там, где назначен шаблон, этот файл не работает: то, чего в шаблоне нет, со страницы пропадёт";
        }
        if (($file = OwnPages::projectView($this->code(), $theme, '_catalog')) !== null) {
            $result[] = "Часть «catalog» выводит файл проекта $file: её вид и поведение — его, а не темы";
        }
        if (($owner = OwnPages::projectController($this->code())) !== null) {
            $result[] = "Сейчас $page выводит свой код проекта ($owner): назначенный шаблон может не действовать";
        }

        return $result;
    }

    /** Справочник один на все сайты установки, поэтому страницы этого сайта — те, у чьих записей здесь есть показанные товары: на остальные ссылок нет. */
    public function pageQuery(?int $kind, SourceContext $context): ActiveQuery
    {
        $ids = $this->source()->shownIds($context);
        $table = $this->model()::tableName();

        // Номеров бывает и десять тысяч: параметрами запроса их не передать.
        return $this->model()::find()->andWhere(["$table.is_active" => 1])->andWhere($ids ? new Expression("$table.id IN (".implode(',', $ids).')') : '0=1');
    }

    public function findRecord(string $ref): ActiveRecord
    {
        [, $title, , $whose, $many] = $this->words();
        $rows = (new Query())->select(['id', 'code'])->from($this->model()::tableName())->andWhere(ctype_digit($ref) ? ['or', ['code' => $ref], ['id' => (int)$ref]] : ['code' => $ref])
            ->orderBy(['id' => SORT_ASC])->limit(20)->all(\Yii::$app->db);
        // Код, который случайно совпал с чужим номером, — это код.
        $found = array_values(array_filter($rows, fn ($row) => mb_strtolower((string)$row['code']) === mb_strtolower($ref))) ?: $rows;
        if (count($found) > 1) {
            throw new BlockError('record.ambiguous', "$many с кодом «{$ref}» несколько, укажите номер: ".implode(', ', array_column($found, 'id')));
        }

        return ($found ? $this->recordById((int)$found[0]['id']) : null) ?? throw new BlockError('record.unknown', "$whose «".mb_substr(mb_scrub($ref), 0, 64).'» в магазине нет. Нужен код или номер из справочника магазина');
    }

    public function recordById(int $id): ?ActiveRecord
    {
        return $this->model()::findOne($id);
    }

    public function openedRecord(): ?ActiveRecord
    {
        return OwnPages::opened($this->code());
    }

    public function currentId(string $source, ActiveRecord $record): ?int
    {
        return $source === $this->code() ? (int)$record->id : null;
    }

    private function source(): ReferenceSource
    {
        return \Yii::$app->get('siteBlocks')->source($this->code());
    }
}
