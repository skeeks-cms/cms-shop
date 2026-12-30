<?php

namespace skeeks\cms\shop\properties;

use skeeks\cms\backend\BackendComponent;
use skeeks\cms\relatedProperties\models\RelatedPropertiesModel;
use skeeks\cms\relatedProperties\PropertyType;
use skeeks\cms\widgets\AjaxSelect;
use yii\base\UserException;
use yii\db\Query;
use yii\helpers\ArrayHelper;
use yii\helpers\Html;
use yii\helpers\Inflector;
use yii\web\Application;
use yii\widgets\ActiveForm;

/**
 * Поле-ссылка на справочник магазина: бренд, коллекция. Одно значение или список, порядок списка сохраняется.
 *
 * В базе лежит номер записи справочника. Буква вида своя, а не E, T или L: по ней фильтры каталога, админка, импорт и обмен решают, чей это номер,
 * и номер бренда ни один из них не примет за номер записи, раздела или варианта списка.
 *
 * Поле заполняет автор, поэтому товаров на этом сайте у бренда может и не быть. Выключенный бренд остаётся в поле, но посетителю не показывается.
 */
abstract class ReferencePropertyType extends PropertyType
{
    const FIELD_ELEMENT_SELECT = 'select';
    const FIELD_ELEMENT_SELECT_MULTI = 'selectMulti';

    /** @var string одно значение или список; имена — как у «Привязки к элементу» */
    public $fieldElement = self::FIELD_ELEMENT_SELECT;

    /** Из скольких записей ищутся похожие. */
    private const NEIGHBORS = 20000;

    /** Модель справочника. */
    abstract public static function modelClass(): string;

    /** Слова для сообщений: «Бренд», «бренд», «Брендов», «не найден», инструмент API со списком. @return string[] */
    abstract protected static function words(): array;

    /** Подписи записей для выбора и просмотра. @param int[] $ids @return array<int, string> */
    abstract protected static function captions(array $ids): array;

    public function init()
    {
        parent::init();
        $this->name = $this->name ?: static::words()[0].' магазина';
    }

    public static function fieldElements()
    {
        return [
            self::FIELD_ELEMENT_SELECT => \Yii::t('skeeks/cms', 'Выпадающий список'),
            self::FIELD_ELEMENT_SELECT_MULTI => \Yii::t('skeeks/cms', 'Выпадающий список (возможность выбора нескольких значений)'),
        ];
    }

    public function getIsMultiple()
    {
        return $this->fieldElement === self::FIELD_ELEMENT_SELECT_MULTI;
    }

    public function attributeLabels()
    {
        return array_merge(parent::attributeLabels(), ['fieldElement' => \Yii::t('skeeks/cms', 'Form element type')]);
    }

    public function rules()
    {
        return ArrayHelper::merge(parent::rules(), [
            ['fieldElement', 'in', 'range' => array_keys(static::fieldElements())],
        ]);
    }

    public function renderConfigFormFields(ActiveForm $activeForm)
    {
        return $activeForm->fieldSelect($this, 'fieldElement', static::fieldElements());
    }

    // ---------- значение ----------

    /** @return int[]|int|null */
    public function initValue($valueFromDb)
    {
        if ($this->isMultiple) {
            $values = (array)$valueFromDb;
            // Ключ — номер строки: в таком порядке список и сохраняли.
            ksort($values);

            return self::numbers($values);
        }

        return self::numbers([$valueFromDb])[0] ?? null;
    }

    public function beforeSaveValue($value)
    {
        $ids = self::numbers((array)$value);

        return $this->isMultiple ? $ids : ($ids[0] ?? null);
    }

    /** @return int[] без пустых и повторов, порядок прежний */
    private static function numbers(array $values): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($value) => is_scalar($value) ? (int)$value : 0, $values), fn ($id) => $id > 0)));
    }

    public function addRules(RelatedPropertiesModel $relatedPropertiesModel)
    {
        // Проверку Yii привязывает к модели: $this внутри неё — уже не обработчик.
        $handler = $this;
        $relatedPropertiesModel->addRule($this->property->code, function ($attribute) use ($relatedPropertiesModel, $handler) {
            $value = $relatedPropertiesModel->$attribute;
            try {
                // Удалённый бренд, который уже стоял в поле, не мешает сохранить остальное: ни форме, ни загрузке.
                $relatedPropertiesModel->$attribute = $handler->read($value, $relatedPropertiesModel->getOldAttribute($attribute));
            } catch (UserException $e) {
                $relatedPropertiesModel->addError($attribute, 'Поле «'.$handler->property->name.'»: '.$e->getMessage());
            }
        });
        if ($this->property->isRequired) {
            $relatedPropertiesModel->addRule($this->property->code, 'required');
        }

        return $this;
    }

    /**
     * Форма и загрузка файлом: число — номер, остальное — код или точное название. Выгрузка пишет названия через запятую, их же понимает и загрузка.
     *
     * @param int[]|int|null $old что в поле уже стояло
     * @return int[]|int|null
     * @throws UserException
     */
    public function read($value, $old = null)
    {
        $known = self::numbers((array)$old);
        $refs = [];
        foreach (is_array($value) ? $value : [$value] as $one) {
            if ($one !== null && !is_scalar($one)) {
                throw new UserException('ожидается '.static::words()[1].': номер или код');
            }
            $one = trim(Html::decode((string)$one));
            $one === '' || $one === '0' or $refs[] = $one;
        }
        if ($this->isMultiple && !is_array($value) && $refs && !self::find($refs)) {
            $refs = array_values(array_filter(array_map('trim', explode(',', $refs[0])), fn ($ref) => $ref !== ''));
        }
        $rows = self::find($refs);
        $ids = [];
        foreach ($refs as $ref) {
            $number = ctype_digit($ref) ? (int)$ref : 0;
            $ids[] = $number && (isset($rows[$number]) || in_array($number, $known, true)) ? $number : $this->one($ref, self::matches($rows, 'code', $ref) ?: self::matches($rows, 'name', $ref));
        }

        $ids = $this->fit($ids);

        return $this->isMultiple ? $ids : ($ids[0] ?? null);
    }

    /**
     * Значение из API: номер числом или код. Код из одних цифр, который совпал с чужим номером, — отказ, а не догадка.
     *
     * @return int[]|int|null
     * @throws UserException
     */
    public function fromApi($value)
    {
        // Ноль и пустая строка — «не заполнено», как в форме.
        $refs = array_values(array_filter(is_array($value) ? $value : [$value], fn ($one) => !in_array($one, [null, '', 0, '0'], true)));
        foreach ($refs as $ref) {
            if (!is_int($ref) && !is_string($ref) && !(is_float($ref) && floor($ref) === $ref)) {
                throw new UserException('ожидается '.static::words()[1].': номер числом или код строкой'.($this->isMultiple ? ', несколько — массивом' : ''));
            }
        }
        $rows = self::find(array_map(fn ($ref) => trim((string)$ref), $refs));
        $ids = [];
        foreach ($refs as $ref) {
            $text = trim((string)$ref);
            $byNumber = ctype_digit($text) && isset($rows[(int)$text]) ? [(int)$text] : [];
            $byCode = is_string($ref) ? self::matches($rows, 'code', $text) : [];
            $ids[] = $this->one($text, array_values(array_unique([...$byNumber, ...$byCode])));
        }
        $ids = $this->fit($ids);

        return $this->isMultiple ? $ids : ($ids[0] ?? null);
    }

    /** Что это за поле и как его заполнить — одной фразой для API. */
    public function getApiHint(): string
    {
        [$one, , , , $tool] = static::words();
        $hint = $one.' магазина: номер числом или код строкой, список — '.$tool;
        if (!$this->property) {
            return $hint.'. Несколько значений — component_settings {"fieldElement": "selectMulti"}. В шаблоне поле отдаёт саму запись: item.props.<код>.name, .url и другие';
        }

        return $hint.($this->isMultiple ? ', несколько — массивом, порядок сохраняется' : '');
    }

    /** @param int[] $found */
    private function one(string $ref, array $found): int
    {
        [$one, , $many, $missing] = static::words();
        if (count($found) > 1) {
            throw new UserException("$many с кодом «{$ref}» — несколько, укажите номер числом: ".self::listed($found));
        }

        return $found[0] ?? throw new UserException("$one «{$ref}» в магазине $missing. ".$this->similar($ref));
    }

    /** @param int[] $ids @return int[] */
    private function fit(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if (!$this->isMultiple && count($ids) > 1) {
            throw new UserException('в поле одно значение, а передано '.count($ids).'. Несколько — настройка поля «возможность выбора нескольких значений»: component_settings {"fieldElement": "selectMulti"}');
        }

        return $ids;
    }

    /** @param string[] $refs @return array<int, array> записи с такими номерами, кодами или названиями */
    private static function find(array $refs): array
    {
        if (!$refs) {
            return [];
        }
        $numbers = array_values(array_filter($refs, fn ($ref) => ctype_digit($ref) && strlen($ref) < 11));

        return (new Query)->select(['id', 'code', 'name', 'is_active'])->from(static::modelClass()::tableName())
            ->andWhere(['or', ['id' => array_map('intval', $numbers)], ['code' => $refs], ['name' => $refs]])->orderBy(['id' => SORT_ASC])->indexBy('id')->limit(1000)->all(static::modelClass()::getDb());
    }

    /** Действующая запись важнее выключенной с тем же кодом. @return int[] */
    private static function matches(array $rows, string $column, string $ref): array
    {
        $found = array_filter($rows, fn ($row) => mb_strtolower(trim((string)$row[$column])) === mb_strtolower($ref));

        return array_map('intval', array_keys(array_filter($found, fn ($row) => $row['is_active']) ?: $found));
    }

    private function similar(string $ref): string
    {
        $tool = static::words()[4];
        $key = fn ($text) => preg_replace('~[^a-z0-9\n]+~', '', strtolower(Inflector::transliterate(mb_strtolower((string)$text))));
        $wanted = mb_substr(str_replace("\n", '', $key($ref)), 0, 100);
        $rows = strlen($wanted) < 2 ? [] : (new Query)->select(['id', 'code', 'name'])->from(static::modelClass()::tableName())->where(['is_active' => 1])->orderBy(['id' => SORT_ASC])->limit(self::NEIGHBORS)->all(static::modelClass()::getDb());
        $scores = [];
        foreach (['code', 'name'] as $column) {
            // Переводится весь столбец сразу: по одному названию тысяча брендов занимала бы секунды.
            $texts = explode("\n", $key(implode("\n", array_map(fn ($row) => strtr((string)$row[$column], "\r\n", '  '), $rows))));
            foreach ($rows as $i => $row) {
                $text = $texts[$i] ?? '';
                if (strlen($text) < 2) {
                    continue;
                }
                $isPart = min(strlen($text), strlen($wanted)) > 2 && (str_contains($text, $wanted) || str_contains($wanted, $text));
                similar_text($wanted, $text, $percent);
                $percent = $isPart ? max($percent, 75) : $percent;
                $percent >= 60 and $scores[(int)$row['id']] = max($percent, $scores[(int)$row['id']] ?? 0);
            }
        }
        arsort($scores);

        return $scores ? 'Похожие: '.self::listed(array_slice(array_keys($scores), 0, 5)).". Полный список — $tool" : "Список — $tool";
    }

    /** @param int[] $ids */
    private static function listed(array $ids): string
    {
        $rows = (new Query)->select(['id', 'code', 'name'])->from(static::modelClass()::tableName())->where(['id' => $ids])->indexBy('id')->all(static::modelClass()::getDb());

        return implode('; ', array_map(fn ($id) => "$id — {$rows[$id]['code']} «{$rows[$id]['name']}»", $ids));
    }

    // ---------- вывод ----------

    /** Названия через запятую, в порядке поля. */
    public function getAsText(RelatedPropertiesModel $relatedPropertiesModel)
    {
        $ids = self::numbers((array)$relatedPropertiesModel->getAttribute($this->property->code));
        // Посетителю выключенное не показывают, а сотрудник и выгрузка видят, что в поле стоит.
        $isVisitor = \Yii::$app instanceof Application && !BackendComponent::getCurrent();
        $names = $ids ? (new Query)->select(['name', 'id'])->from(static::modelClass()::tableName())->where(['id' => $ids] + ($isVisitor ? ['is_active' => 1] : []))->indexBy('id')->column(static::modelClass()::getDb()) : [];

        return implode(', ', array_filter(array_map(fn ($id) => $names[$id] ?? null, $ids), fn ($name) => $name !== null));
    }

    public function getAsHtml(RelatedPropertiesModel $relatedPropertiesModel)
    {
        return Html::encode($this->getAsText($relatedPropertiesModel));
    }

    public function renderForActiveForm(RelatedPropertiesModel $relatedPropertiesModel)
    {
        $field = parent::renderForActiveForm($relatedPropertiesModel);

        return $field ? $field->widget(AjaxSelect::class, [
            'multiple' => $this->isMultiple,
            // Выбранное заново встаёт в конец списка: форма отправляет значения в том порядке, в каком стоят пункты.
            'pluginEvents' => $this->isMultiple ? ['select2:select' => 'function (e) { var id = String(e.params.data.id), list = jQuery(this); list.append(list.children("option").filter(function () { return this.value === id; }).last()).trigger("change.select2"); }'] : [],
            'dataCallback' => fn ($word = '') => array_map(fn ($id, $text) => ['id' => $id, 'text' => $text], array_keys($found = $this->search((string)$word)), $found),
            'valueCallback' => fn ($value) => $this->ordered(self::numbers((array)$value)),
        ]) : '';
    }

    /** @return array<int, string> действующие по названию, коду или номеру */
    private function search(string $word): array
    {
        $class = static::modelClass();
        $query = (new Query)->select('id')->from($class::tableName())->where(['is_active' => 1])->orderBy(['priority' => SORT_ASC, 'name' => SORT_ASC, 'id' => SORT_ASC])->limit(25);
        $word = trim($word);
        $word === '' or $query->andWhere(['or', ['like', 'name', $word], ['like', 'code', $word], ctype_digit($word) ? ['id' => (int)$word] : '0=1']);

        return $this->ordered(array_map('intval', $query->column($class::getDb())));
    }

    /** @param int[] $ids @return array<int, string> подписи в том же порядке; удалённых нет */
    private function ordered(array $ids): array
    {
        $captions = $ids ? static::captions($ids) : [];

        return array_filter(array_map(fn ($id) => $captions[$id] ?? null, array_combine($ids, $ids)), fn ($caption) => $caption !== null);
    }
}
