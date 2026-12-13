<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\shop\contract;

use skeeks\cms\models\CmsDeal;
use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\shop\models\ShopDocument;
use yii\helpers\ArrayHelper;

/**
 * Договоры счёта и документа. Своей ссылки на договор у счёта нет: договор строки —
 * это договор её услуги (`ShopBillItem.cms_deal_id`), а у строки без услуги — договор
 * единственной услуги счёта (так же делит оплату PaymentAllocator::dealShares());
 * если услуг несколько, но договор у них один и тот же — он.
 *
 * Основанием («Договор №… от …» в счёте, акте, УПД, накладной и XML) печатается
 * только договор, который действует и подтверждённо подписан ({@see isBasis()}).
 * Счёт без такого договора печатается как раньше.
 *
 * Основание записывается в счёт при выставлении ({@see fix()}, колонка
 * `shop_bill.contract_basis`) и дальше печатается из записи ({@see billBasis()}):
 * отказ, расторжение, замена, возврат договора в работу или смена договора у услуги
 * текст выставленного счёта не меняют. Пересчитывают запись только то, от чего
 * основание зависит ({@see signature()}: клиент счёта, услуги счёта, услуга строки), и
 * действие «Обновить основание» ({@see refresh()}); правка названия, количества, цены,
 * суммы, товара строки и строки без услуги запись не трогают (решение владельца
 * 11.12.2026). Счёт без записи (выставлен раньше) считается по текущему состоянию
 * договоров.
 *
 * Колонка `cms_deal.cms_contract_id` и модель договора появились в skeeks/cms
 * позже этого кода: со старым ядром служба отвечает «договоров нет».
 */
class BillContracts
{
    const KIND_NONE = 'none';
    /** У всех строк счёта один и тот же договор-основание. */
    const KIND_ONE = 'one';
    /** Договоров несколько либо договор есть не у всех строк: основание — перечень. */
    const KIND_MANY = 'many';

    const CONTRACT_CLASS = '\skeeks\cms\models\CmsContract';
    const BASE_NAME = 'Договор';

    /**
     * Строки счёта с услугой и договором.
     *
     * @param ShopBill $bill
     * @return array[] item (ShopBillItem|null — у счёта без строк), deal (CmsDeal|null),
     *                 contract (договор услуги в любом состоянии|null), basis (он же, если годится основанием|null)
     */
    public static function rows(ShopBill $bill)
    {
        // Только услуги клиента счёта: услуга другого клиента (привязанная к счёту или
        // названная строкой) договора строке не даёт — иначе счёт одной компании получил
        // бы основанием договор другой.
        $deals = [];
        foreach ((array)$bill->deals as $one) {
            if (static::dealOfClient($one, $bill)) {
                $deals[$one->id] = $one;
            }
        }
        $single = count($deals) == 1 ? reset($deals) : null;
        // Строка без услуги: договор единственной услуги счёта либо общий договор всех его услуг.
        $common = array_unique(array_map([static::class, 'contractId'], array_values($deals)));
        $common = count($common) == 1 ? (int)reset($common) : 0;

        $rows = [];
        foreach ((array)$bill->billItems as $item) {
            $deal = null;
            // Строка названа услугой другого клиента: у неё нет ни услуги, ни договора.
            $foreign = false;
            if ($item->cms_deal_id) {
                $deal = $deals[$item->cms_deal_id] ?? null;
                if (!$deal) {
                    $found = CmsDeal::findOne((int)$item->cms_deal_id);
                    $deal = static::dealOfClient($found, $bill) ? $found : null;
                    $foreign = !$deal;
                }
            }
            $rows[] = [
                'item' => $item,
                'deal' => $deal ?: ($foreign ? null : $single),
                'contractId' => $deal ? static::contractId($deal) : ($foreign ? 0 : $common),
            ];
        }
        if (!$rows) {
            // Старый счёт без строк печатается одной строкой.
            $rows[] = ['item' => null, 'deal' => $single, 'contractId' => $common];
        }

        return static::withContracts($rows, $bill);
    }

    /**
     * Услуга принадлежит клиенту счёта или документа: та же компания, а у записи без
     * компании — тот же человек и услуга без компании (как сторона услуги для договора,
     * CmsDeal::contractSide()). Запись без клиента услуг не имеет.
     *
     * @param CmsDeal|null $deal
     * @param ShopBill|ShopDocument $record
     * @return bool
     */
    public static function dealOfClient($deal, $record)
    {
        return $deal && static::sameClient($deal, $record);
    }

    /**
     * Счёт принадлежит клиенту документа: основание документа берётся только из его
     * счетов. Счёт другой компании, оказавшийся в связях документа, основания не даёт —
     * иначе в документ одной компании попал бы договор другой.
     *
     * @param ShopBill|null $bill
     * @param ShopDocument $document
     * @return bool
     */
    public static function billOfClient($bill, $document)
    {
        return $bill && static::sameClient($bill, $document);
    }

    /**
     * Счета документа, которые относятся к его клиенту.
     *
     * @param ShopDocument $document
     * @return ShopBill[]
     */
    public static function documentBills(ShopDocument $document)
    {
        $bills = [];
        foreach ((array)$document->bills as $bill) {
            if (static::billOfClient($bill, $document)) {
                $bills[] = $bill;
            }
        }

        return $bills;
    }

    /**
     * @param object $owned  услуга, договор или счёт: cms_company_id, cms_user_id
     * @param object $record счёт или документ
     * @return bool
     */
    protected static function sameClient($owned, $record)
    {
        if ($record->cms_company_id) {
            return (int)$owned->cms_company_id === (int)$record->cms_company_id;
        }

        return $record->cms_user_id && !$owned->cms_company_id && (int)$owned->cms_user_id === (int)$record->cms_user_id;
    }

    /**
     * Строки документа: строки его счетов; у документа без счетов — его услуги.
     *
     * @param ShopDocument $document
     * @return array[] как {@see rows()}
     */
    public static function documentRows(ShopDocument $document)
    {
        $rows = [];
        // Только счета клиента документа. Документ, у которого есть счета, но все чужие,
        // строк не имеет: к его услугам такой документ не откатывается.
        $linked = (array)$document->bills;
        $bills = static::documentBills($document);
        foreach ($bills as $bill) {
            $rows = array_merge($rows, static::rows($bill));
        }
        if (!$linked) {
            $deals = [];
            foreach ((array)$document->deals as $deal) {
                if (static::dealOfClient($deal, $document)) {
                    $deals[] = ['item' => null, 'deal' => $deal, 'contractId' => static::contractId($deal)];
                }
            }
            $rows = static::withContracts($deals, $document);
        }

        return $rows;
    }

    /**
     * Договоры-основания по порядку строк, без повторов.
     *
     * @param array[] $rows {@see rows()}
     * @return array id => CmsContract
     */
    public static function basis(array $rows)
    {
        $result = [];
        foreach ($rows as $row) {
            if ($row['basis']) {
                $result[(int)$row['basis']->id] = $row['basis'];
            }
        }

        return $result;
    }

    /**
     * @param array[] $rows {@see rows()}
     * @return string KIND_*
     */
    public static function kind(array $rows)
    {
        $basis = static::basis($rows);
        if (!$basis) {
            return self::KIND_NONE;
        }
        if (count($basis) > 1) {
            return self::KIND_MANY;
        }
        foreach ($rows as $row) {
            if (!$row['basis']) {
                return self::KIND_MANY;
            }
        }

        return self::KIND_ONE;
    }

    /**
     * Договор годится основанием: действует (не черновик, не будущий, не истёк, не
     * заменён и не расторгнут) и его подпись обеими сторонами подтверждена — то же
     * правило, что у отметки подписи (CmsContract::hasSignProof(): скан, подписанный
     * экземпляр или отправка через ЭДО с оператором). Договор, внесённый сразу
     * действующим, отметок подписей не имеет, а подтверждение имеет; договор с обеими
     * отметками, у которого подтверждения не осталось, основанием не печатается.
     *
     * Договор с заявленным отказом действует до даты прекращения включительно и до неё
     * остаётся основанием (решение владельца 11.12.2026); на следующий день его
     * состояние — «Истёк».
     *
     * @param object|null $contract CmsContract
     * @return bool
     */
    public static function isBasis($contract)
    {
        if (!$contract || $contract->parent_id) {
            return false;
        }
        if (!static::isActing($contract)) {
            return false;
        }

        return (bool)$contract->hasSignProof();
    }

    /**
     * Договор сейчас действует: «Действует» либо «Заявлен отказ» (до даты прекращения).
     *
     * @param object $contract CmsContract
     * @return bool
     */
    protected static function isActing($contract)
    {
        $class = self::CONTRACT_CLASS;

        return in_array($contract->getState(), [$class::STATE_ACTIVE, $class::STATE_REFUSAL], true);
    }

    /**
     * Почему договор не печатается основанием — для карточки сотрудника.
     *
     * @param object $contract CmsContract
     * @return string пусто, если печатается
     */
    public static function notBasisReason($contract)
    {
        if (static::isBasis($contract)) {
            return '';
        }
        $class = self::CONTRACT_CLASS;
        if (!static::isActing($contract)) {
            return 'В документах не печатается: '.mb_strtolower($contract->getStateName());
        }

        if ($contract->getSignState() === $class::SIGN_BOTH) {
            return 'В документах не печатается: нет подтверждения подписи (подписанного экземпляра, скана или отправки через ЭДО с оператором)';
        }

        return 'В документах не печатается: не подписан обеими сторонами';
    }

    /**
     * Реквизиты основания одного договора: вид, номер, дата (Y-m-d).
     *
     * @param object $contract CmsContract
     * @return array name, number, date
     */
    public static function baseRow($contract)
    {
        $time = $contract->contract_date ? strtotime((string)$contract->contract_date) : false;

        return [
            'name'   => self::BASE_NAME,
            'number' => trim((string)$contract->number),
            'date'   => $time ? date('Y-m-d', $time) : '',
        ];
    }

    /**
     * @param array[] $rows {@see rows()}
     * @return array[] реквизиты оснований {@see baseRow()}
     */
    public static function baseRows(array $rows)
    {
        return array_values(array_map([static::class, 'baseRow'], static::basis($rows)));
    }

    /**
     * «Договор №12 от 01.02.2026», несколько — через запятую; пусто без основания.
     *
     * @param array[] $baseRows {@see baseRows()}
     * @return string
     */
    public static function text(array $baseRows)
    {
        $parts = [];
        foreach ($baseRows as $row) {
            $text = ShopDocument::formatBaseDocument((array)$row);
            if ($text !== '') {
                $parts[] = $text;
            }
        }

        return implode(', ', $parts);
    }

    /**
     * Основание счёта для печати: записанное при выставлении, у счёта без записи —
     * по текущему состоянию договоров.
     *
     * @param ShopBill $bill
     * @return string
     */
    public static function billText(ShopBill $bill)
    {
        return static::text(static::billBasis($bill)['rows']);
    }

    const COLUMN = 'contract_basis';

    /** @var bool|null */
    private static $_hasColumn;

    /**
     * Колонка записи есть: код может быть установлен раньше миграции — тогда основание
     * считается по текущему состоянию договоров, как до записи.
     *
     * @return bool
     */
    public static function hasRecordColumn()
    {
        if (self::$_hasColumn === null) {
            $schema = ShopBill::getDb()->getTableSchema(ShopBill::tableName());
            self::$_hasColumn = $schema !== null && $schema->getColumn(self::COLUMN) !== null;
        }

        return self::$_hasColumn;
    }

    /**
     * Основание, записанное в счёт при выставлении.
     *
     * @param ShopBill $bill
     * @return array|null at (когда записано), sig (отпечаток состава), v (версия отпечатка:
     *                    1 — прежний, со строками целиком; SIGNATURE_VERSION — нынешний), kind (KIND_*),
     *                    rows (id, name, number, date по каждому договору); null — записи нет
     */
    public static function recorded(ShopBill $bill)
    {
        if (!static::hasRecordColumn() || !$bill->hasAttribute(self::COLUMN)) {
            return null;
        }
        $raw = $bill->getAttribute(self::COLUMN);
        $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : (is_array($raw) ? $raw : null);
        if (!is_array($data) || !isset($data['rows']) || !is_array($data['rows'])) {
            return null;
        }
        $rows = [];
        foreach ($data['rows'] as $row) {
            if (is_array($row)) {
                $rows[] = [
                    'id'     => (int)ArrayHelper::getValue($row, 'id'),
                    'name'   => trim((string)ArrayHelper::getValue($row, 'name')),
                    'number' => trim((string)ArrayHelper::getValue($row, 'number')),
                    'date'   => trim((string)ArrayHelper::getValue($row, 'date')),
                ];
            }
        }
        $kind = (string)ArrayHelper::getValue($data, 'kind');

        return [
            'at'   => (int)ArrayHelper::getValue($data, 'at'),
            'sig'  => (string)ArrayHelper::getValue($data, 'sig'),
            'v'    => (int)ArrayHelper::getValue($data, 'v', 1) ?: 1,
            'kind' => in_array($kind, [self::KIND_ONE, self::KIND_MANY], true) && $rows ? $kind : self::KIND_NONE,
            'rows' => $rows,
        ];
    }

    /**
     * Основание счёта по текущему состоянию договоров.
     *
     * @param ShopBill $bill
     * @return array kind (KIND_*), rows (id, name, number, date)
     */
    public static function live(ShopBill $bill)
    {
        $rows = static::rows($bill);
        $base = [];
        foreach (static::basis($rows) as $id => $contract) {
            $base[] = ['id' => (int)$id] + static::baseRow($contract);
        }

        return ['kind' => static::kind($rows), 'rows' => $base];
    }

    /**
     * Основание счёта: записанное при выставлении, иначе — текущее. Им пользуются
     * печать счёта и документы, создаваемые по счёту.
     *
     * @param ShopBill $bill
     * @return array kind, rows (id, name, number, date), recorded (bool), at (когда записано|null)
     */
    public static function billBasis(ShopBill $bill)
    {
        if ($record = static::recorded($bill)) {
            return ['kind' => $record['kind'], 'rows' => $record['rows'], 'recorded' => true, 'at' => $record['at'] ?: null];
        }

        return static::live($bill) + ['recorded' => false, 'at' => null];
    }

    /**
     * Основание документа, в котором оно не записано: по счетам документа — записанное
     * в них (у счёта без записи текущее), у документа без счетов — по его услугам.
     *
     * @param ShopDocument $document
     * @return array kind (KIND_*), rows (id, name, number, date)
     */
    public static function documentBasis(ShopDocument $document)
    {
        if (!(array)$document->bills) {
            $rows = static::documentRows($document);
            $base = [];
            foreach (static::basis($rows) as $id => $contract) {
                $base[] = ['id' => (int)$id] + static::baseRow($contract);
            }

            return ['kind' => static::kind($rows), 'rows' => $base];
        }

        $base = [];
        $allOne = true;
        // Счёт другого клиента в связях документа основания не даёт (billOfClient()).
        foreach (static::documentBills($document) as $bill) {
            $basis = static::billBasis($bill);
            $allOne = $allOne && $basis['kind'] === self::KIND_ONE;
            foreach ($basis['rows'] as $row) {
                // Один договор в нескольких счетах — одна строка перечня.
                $base[$row['id'] ? 'id'.$row['id'] : $row['name'].'|'.$row['number'].'|'.$row['date']] = $row;
            }
        }
        $base = array_values($base);

        return ['kind' => !$base ? self::KIND_NONE : ($allOne && count($base) == 1 ? self::KIND_ONE : self::KIND_MANY), 'rows' => $base];
    }

    /** Версия отпечатка {@see signature()}; запись без версии хранит прежний отпечаток ({@see legacySignature()}). */
    const SIGNATURE_VERSION = 2;

    /**
     * Отпечаток того, от чего зависит основание счёта (решение владельца 11.12.2026):
     * клиент счёта, услуги счёта и услуги строк. Изменился — основание пересчитывается.
     * Название, количество, цена, сумма и товар строки, порядок строк и строки без
     * услуги в отпечаток не входят: их правка записанное основание не меняет.
     *
     * @param ShopBill $bill
     * @return string
     */
    public static function signature(ShopBill $bill)
    {
        $rows = [];
        foreach ((array)$bill->billItems as $item) {
            if ($item->hasAttribute('cms_deal_id') && (int)$item->cms_deal_id) {
                $rows[] = (int)$item->cms_deal_id;
            }
        }
        sort($rows);
        $deals = array_map('intval', ArrayHelper::getColumn((array)$bill->deals, 'id'));
        sort($deals);

        return md5(json_encode([self::SIGNATURE_VERSION, (int)$bill->cms_company_id, (int)$bill->cms_user_id, $deals, $rows]));
    }

    /**
     * Прежний отпечаток (записи без версии, шаг Д1-10): в нём строки целиком — название,
     * количество, цена, сумма. Нужен только чтобы узнать, менялся ли счёт с момента
     * записи, и перевести запись на нынешний отпечаток без пересчёта основания.
     *
     * @param ShopBill $bill
     * @return string
     */
    public static function legacySignature(ShopBill $bill)
    {
        $items = [];
        foreach ((array)$bill->billItems as $item) {
            $items[] = [
                $item->hasAttribute('cms_deal_id') ? (int)$item->cms_deal_id : 0,
                (int)$item->shop_product_id,
                trim((string)$item->name),
                (float)$item->quantity,
                round((float)$item->price, 4),
                round((float)$item->amount, 4),
            ];
        }
        $deals = array_map('intval', ArrayHelper::getColumn((array)$bill->deals, 'id'));
        sort($deals);

        return md5(json_encode([(int)$bill->cms_company_id, (int)$bill->cms_user_id, $deals, $items]));
    }

    /**
     * Записать основание в счёт. Вызывает счёт после своего сохранения: при создании
     * ($issued) основание записывается всегда — и пустое тоже: счёт, выставленный до
     * подписания договора, остаётся с основанием «счёт». При изменении записывается
     * заново, только если у счёта есть запись и изменилось то, от чего основание зависит
     * ({@see signature()}); счёт без записи (выставлен до этого правила) остаётся без неё.
     * Пересчёт, изменивший основание, оставляет запись в ленте счёта ({@see note()}).
     *
     * Запись с прежним отпечатком (без версии): если счёт с момента записи не менялся,
     * она переводится на нынешний отпечаток без пересчёта ({@see upgrade()}; заранее это
     * делает миграция m261211_160000); если менялся — пересчитывается, как было бы и по
     * прежнему правилу.
     *
     * @param ShopBill $bill
     * @param bool $issued счёт только что создан
     * @return bool основание записано заново
     */
    public static function fix(ShopBill $bill, $issued = false)
    {
        if (!static::hasRecordColumn() || !$bill->id || !class_exists(self::CONTRACT_CLASS)) {
            return false;
        }
        // Строки и услуги — из базы: у сохраняемой записи связи могут быть прежними.
        $fresh = ShopBill::findOne((int)$bill->id);
        if (!$fresh) {
            return false;
        }
        $signature = static::signature($fresh);
        $before = null;
        if (!$issued) {
            $record = static::recorded($fresh);
            if (!$record) {
                return false;
            }
            if ($record['v'] < self::SIGNATURE_VERSION) {
                if (static::upgrade($fresh, $bill)) {
                    return false;
                }
            } elseif ($record['sig'] === $signature) {
                return false;
            }
            $before = static::text($record['rows']);
        }
        static::write($bill, $fresh, $signature);
        if ($before !== null && $before !== ($after = static::billText($bill))) {
            static::note($bill, 'Основание счёта пересчитано: изменились клиент или услуги счёта — '
                .($after === '' ? 'основание-договор больше не печатается.' : ($before === '' ? 'в счёте печатается основание-договор.' : 'основание-договор изменилось.')));
        }

        return true;
    }

    /**
     * Перевести запись с прежним отпечатком на нынешний, не пересчитывая основание:
     * только если прежний отпечаток совпадает с записанным, то есть счёт с момента
     * записи не менялся вовсе. Основание, время записи и перечень договоров остаются.
     *
     * @param ShopBill $fresh счёт, перечитанный из базы
     * @param ShopBill|null $bill запись вызывающего: получает новое значение
     * @return bool запись переведена
     */
    public static function upgrade(ShopBill $fresh, ShopBill $bill = null)
    {
        $record = static::recorded($fresh);
        if (!$record || $record['v'] >= self::SIGNATURE_VERSION || $record['sig'] !== static::legacySignature($fresh)) {
            return false;
        }
        $value = json_encode(['at' => $record['at'], 'sig' => static::signature($fresh), 'v' => self::SIGNATURE_VERSION, 'kind' => $record['kind'], 'rows' => $record['rows']],
            JSON_UNESCAPED_UNICODE);
        ShopBill::updateAll([self::COLUMN => $value], ['id' => (int)$fresh->id]);
        foreach (array_filter([$fresh, $bill]) as $model) {
            if ($model->hasAttribute(self::COLUMN)) {
                $model->setAttribute(self::COLUMN, $value);
                $model->setOldAttribute(self::COLUMN, $value);
            }
        }

        return true;
    }

    /**
     * Запись в ленту счёта об изменении основания. Договоры в тексте не называются:
     * ленту счёта читают и те, кому договор недоступен.
     *
     * @param ShopBill $bill
     * @param string $text
     */
    public static function note(ShopBill $bill, $text)
    {
        $log = new \skeeks\cms\models\CmsLog();
        $log->log_type = \skeeks\cms\models\CmsLog::LOG_TYPE_COMMENT;
        $log->model_code = $bill->skeeksModelCode;
        $log->model_id = (int)$bill->id;
        $log->model_as_text = (string)$bill->asText;
        $log->comment = $text;
        $log->is_pinned = 0;
        $log->save(false);
    }

    /**
     * «Обновить основание» в карточке счёта: записать основание по текущему состоянию
     * договоров — для счёта, выставленного до подписания договора, и для счёта без записи.
     *
     * @param ShopBill $bill
     * @return array before, after — основание одной строкой до и после (пусто — счёт без основания-договора); changed (bool)
     */
    public static function refresh(ShopBill $bill)
    {
        $before = static::billText($bill);
        if (!static::hasRecordColumn() || !$bill->id) {
            return ['before' => $before, 'after' => $before, 'changed' => false];
        }
        $fresh = ShopBill::findOne((int)$bill->id);
        static::write($bill, $fresh, static::signature($fresh));
        $after = static::billText($bill);

        return ['before' => $before, 'after' => $after, 'changed' => $before !== $after];
    }

    /**
     * Основание счёта для карточки сотрудника: договоры, которые он видит, — текстом,
     * остальные только считаются (недоступный договор в интерфейсе не называется, хотя
     * в самом счёте печатается).
     *
     * @param ShopBill $bill
     * @param \skeeks\cms\models\User|null $user по умолчанию — текущий сотрудник
     * @return array text (видимые договоры одной строкой), hidden (сколько не названо),
     *               total (всего договоров в основании), recorded (bool), at (когда записано|null)
     */
    public static function cardBasis(ShopBill $bill, $user = null)
    {
        $basis = static::billBasis($bill);
        $result = ['text' => '', 'hidden' => 0, 'total' => count($basis['rows']), 'recorded' => $basis['recorded'], 'at' => $basis['at']];
        if (!$basis['rows'] || ($user === null && (!\Yii::$app->has('user') || \Yii::$app->user->isGuest))) {
            $result['hidden'] = $result['total'];

            return $result;
        }
        $class = self::CONTRACT_CLASS;
        $ids = array_filter(ArrayHelper::getColumn($basis['rows'], 'id'));
        $seen = $ids ? $class::find()->forManager($user)->select($class::tableName().'.id')->andWhere([$class::tableName().'.id' => $ids])->column() : [];
        $seen = array_flip(array_map('intval', $seen));
        $visible = [];
        foreach ($basis['rows'] as $row) {
            if (isset($seen[$row['id']])) {
                $visible[] = $row;
            } else {
                $result['hidden']++;
            }
        }
        $result['text'] = static::text($visible);

        return $result;
    }

    /**
     * Договоры, к которым документ относится сейчас: записанные основанием в его счетах и
     * нынешние договоры услуг его строк. Кому показать основание, сохранённое в данных
     * документа, решают не они, а источники самого основания ({@see documentSource()}).
     *
     * @param ShopDocument $document
     * @return int[]
     */
    public static function documentContractIds(ShopDocument $document)
    {
        $ids = [];
        foreach (static::documentBills($document) as $bill) {
            foreach (static::billBasis($bill)['rows'] as $row) {
                if ($row['id']) {
                    $ids[(int)$row['id']] = (int)$row['id'];
                }
            }
        }
        foreach (static::documentRows($document) as $row) {
            if ($row['contract']) {
                $ids[(int)$row['contract']->id] = (int)$row['contract']->id;
            }
        }

        return array_values($ids);
    }

    /** Служебный ключ `document_data`: договоры-источники основания, записанного в документ. */
    const SOURCE_KEY = 'basis_source';

    /** Состояния источников основания документа ({@see documentSource()}). */
    const SOURCE_KNOWN = 'known';
    const SOURCE_MANUAL = 'manual';
    const SOURCE_UNKNOWN = 'unknown';

    /**
     * Договоры-источники основания, записанного в документ (шаг Д1-13). Документ хранит
     * их id рядом со снимком основания: по ним, а не по нынешним счетам и услугам,
     * решается, кому можно назвать записанные номер и дату, — услугу потом могут
     * перевести на другой договор, а основание счёта пересчитать.
     *
     * Три состояния различаются явно и записаны в ключе (шаг Д1-14) — пустой перечень сам
     * по себе ничего не значит:
     * - SOURCE_KNOWN — источники известны: перечень id договоров;
     * - SOURCE_MANUAL — договоров-источников нет: основание введено вручную (или основания-
     *   договора в документе нет вовсе);
     * - SOURCE_UNKNOWN — источник неизвестен: документ записан до правила и по нынешним
     *   связям его договор не установлен. Так же читается ключ без состояния с пустым
     *   перечнем (записан шагом Д1-13) и отсутствие ключа.
     *
     * @param ShopDocument $document
     * @param mixed $documentData данные, из которых читать (по умолчанию — данные документа)
     * @return array|null ['state' => SOURCE_KNOWN, 'ids' => int[]] | ['state' => SOURCE_MANUAL, 'ids' => []];
     *                    null — источник неизвестен
     */
    public static function documentSource(ShopDocument $document, $documentData = null)
    {
        foreach ([$documentData, $document->document_data, $document->getOldAttribute('document_data')] as $data) {
            $data = is_string($data) ? json_decode($data, true) : $data;
            $source = is_array($data) ? ArrayHelper::getValue($data, self::SOURCE_KEY) : null;
            if (!is_array($source)) {
                continue;
            }
            $ids = array_values(array_unique(array_filter(array_map('intval', (array)ArrayHelper::getValue($source, 'ids', [])))));
            $state = (string)ArrayHelper::getValue($source, 'state');
            if ($state === self::SOURCE_MANUAL) {
                return ['state' => self::SOURCE_MANUAL, 'ids' => []];
            }
            // Ключ без состояния (шаг Д1-13) с перечнем — известные источники; без перечня — неизвестно.
            if ($ids && ($state === self::SOURCE_KNOWN || $state === '')) {
                return ['state' => self::SOURCE_KNOWN, 'ids' => $ids];
            }

            return null;
        }

        return null;
    }

    /**
     * Значение служебного ключа источников для записи в документ.
     *
     * @param string $state SOURCE_*
     * @param int[] $ids
     * @return array
     */
    public static function sourceValue($state, array $ids = [])
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($state === self::SOURCE_KNOWN && !$ids) {
            $state = self::SOURCE_UNKNOWN;
        }

        return ['state' => $state, 'ids' => $state === self::SOURCE_KNOWN ? $ids : []];
    }

    /**
     * Подтверждённые источники основания документа, записанного до явных состояний: каждая
     * запись основания (номер и дата) должна найти свой договор — иначе источников нет.
     * Прежний перечень id принимается, только если его договоры покрывают все записи
     * основания (шаг Д1-13 сохранял и неполное совпадение: у основания из двух договоров,
     * один из которых без номера, оставался один id); не покрывают — источник ищется по
     * нынешним счетам и услугам документа, и тоже только при полном совпадении.
     *
     * @param ShopDocument $document
     * @param array $stored {@see storedContractBasis()}
     * @param int[] $ids прежний перечень источников
     * @return int[]|null полный перечень источников; null — источник не установлен
     */
    public static function confirmedSource(ShopDocument $document, array $stored, array $ids = [])
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $class = self::CONTRACT_CLASS;
        if ($ids && class_exists($class)) {
            $candidates = [];
            foreach ($class::findAll($ids) as $contract) {
                $candidates[] = ['id' => (int)$contract->id] + array_intersect_key(static::baseRow($contract), ['number' => 1, 'date' => 1]);
            }
            $match = static::matchSource($stored, $candidates);
            if ($match['complete'] && $match['ids']) {
                return $match['ids'];
            }
        }
        $match = static::matchSource($stored, static::sourceCandidates($document));

        return $match['complete'] && $match['ids'] ? $match['ids'] : null;
    }

    /** «Договор №…» или «Договор от …» — основание одной строкой (накладная) называет договор. */
    public static function namesContract($text)
    {
        return is_string($text) && (bool)preg_match('~'.preg_quote(self::BASE_NAME, '~').'\s*(№|от\s)~ui', $text);
    }

    /**
     * Договоры, названные основанием в данных документа: вид, номер и дата УПД (если вид
     * начинается с «Договор»), перечень `base_documents`, а у накладной — строка
     * «Договор №… от …».
     *
     * @param mixed $documentData
     * @return array rows (number, date), text (строки накладной с «Договор №»)
     */
    public static function storedContractBasis($documentData)
    {
        $rows = [];
        $text = [];
        foreach (is_array($documentData) ? $documentData : [] as $section => $values) {
            if (!is_array($values) || $section === self::SOURCE_KEY) {
                continue;
            }
            $number = trim((string)ArrayHelper::getValue($values, 'base_document_number'));
            $date = trim((string)ArrayHelper::getValue($values, 'base_document_date'));
            if (mb_stripos(trim((string)ArrayHelper::getValue($values, 'base_document_name')), self::BASE_NAME) === 0 && ($number !== '' || $date !== '')) {
                $rows[] = ['number' => $number, 'date' => $date];
            }
            foreach ((array)ArrayHelper::getValue($values, 'base_documents', []) as $row) {
                if (is_array($row)) {
                    $rows[] = ['number' => trim((string)ArrayHelper::getValue($row, 'number')), 'date' => trim((string)ArrayHelper::getValue($row, 'date'))];
                }
            }
            if (isset($values['base_document']) && static::namesContract($values['base_document'])) {
                $text[] = $values['base_document'];
            }
        }

        return ['rows' => $rows, 'text' => $text];
    }

    /**
     * Договоры, из которых документ мог взять основание: записанные основанием в его
     * счетах и договоры услуг его строк (у документа без счетов — его услуг).
     *
     * @param ShopDocument $document
     * @param ShopBill[]|null $bills счета клиента документа; null — связанные с сохранённым документом
     * @return array[] id, number, date
     */
    public static function sourceCandidates(ShopDocument $document, array $bills = null)
    {
        $candidates = [];
        foreach ($bills === null ? static::documentBills($document) : $bills as $bill) {
            foreach (static::billBasis($bill)['rows'] as $row) {
                if ($row['id']) {
                    $candidates[] = ['id' => (int)$row['id'], 'number' => (string)$row['number'], 'date' => (string)$row['date']];
                }
            }
            foreach (static::rows($bill) as $row) {
                if ($row['contract']) {
                    $candidates[] = ['id' => (int)$row['contract']->id] + array_intersect_key(static::baseRow($row['contract']), ['number' => 1, 'date' => 1]);
                }
            }
        }
        if ($bills === null) {
            foreach (static::documentRows($document) as $row) {
                if ($row['contract']) {
                    $candidates[] = ['id' => (int)$row['contract']->id] + array_intersect_key(static::baseRow($row['contract']), ['number' => 1, 'date' => 1]);
                }
            }
        }

        return $candidates;
    }

    /**
     * Договоры клиента документа — кандидаты в источники основания, набранного вручную
     * (шаг Д1-16): основание может назвать договор клиента, не привязанный к услугам
     * документа. Клиент — компания документа, а у документа без компании — человек и его
     * договоры без компании.
     *
     * @param ShopDocument $document
     * @param int[] $ids только эти договоры (прежние источники) — тогда клиент не важен
     * @return array[] id, number, date
     */
    public static function contractCandidates(ShopDocument $document, array $ids = null)
    {
        $class = self::CONTRACT_CLASS;
        if (!class_exists($class)) {
            return [];
        }
        if ($ids !== null) {
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
            $contracts = $ids ? $class::findAll($ids) : [];
        } elseif ($document->cms_company_id) {
            $contracts = $class::find()->andWhere(['cms_company_id' => (int)$document->cms_company_id])->all();
        } elseif ($document->cms_user_id) {
            $contracts = $class::find()->andWhere(['cms_user_id' => (int)$document->cms_user_id, 'cms_company_id' => null])->all();
        } else {
            $contracts = [];
        }
        $candidates = [];
        foreach ($contracts as $contract) {
            $candidates[] = ['id' => (int)$contract->id] + array_intersect_key(static::baseRow($contract), ['number' => 1, 'date' => 1]);
        }

        return $candidates;
    }

    /**
     * Из кандидатов — те, чьи договоры видит текущий сотрудник. Системная работа (консоль,
     * задание) зрителя не имеет: остаются все.
     *
     * @param array[] $candidates
     * @return array[]
     */
    public static function visibleCandidates(array $candidates)
    {
        if (!$candidates || !\Yii::$app->has('user') || !(\Yii::$app->user instanceof \yii\web\User) || \Yii::$app->user->isGuest) {
            return $candidates;
        }
        $class = self::CONTRACT_CLASS;
        $seen = array_flip(array_map('intval', $class::find()->forManager()->select($class::tableName().'.id')
            ->andWhere([$class::tableName().'.id' => array_column($candidates, 'id')])->column()));

        return array_values(array_filter($candidates, static function ($candidate) use ($seen) {
            return isset($seen[(int)$candidate['id']]);
        }));
    }

    /**
     * Сопоставить записанное основание с договорами-кандидатами по номеру и дате.
     *
     * @param array $stored {@see storedContractBasis()}
     * @param array[] $candidates {@see sourceCandidates()}
     * @return array ids (найденные договоры), complete (каждая запись основания нашла свой договор)
     */
    public static function matchSource(array $stored, array $candidates)
    {
        $ids = [];
        $complete = true;
        $same = static function ($left, $right) {
            $left = trim((string)$left);
            $right = trim((string)$right);

            return $left === '' || $right === '' || strtotime($left) === strtotime($right);
        };
        foreach ($stored['rows'] as $row) {
            $found = false;
            foreach ($candidates as $candidate) {
                $number = trim((string)$candidate['number']);
                $date = trim((string)$candidate['date']);
                // Договор без номера узнаётся только по дате — тогда она должна быть у обоих и совпасть.
                $matched = $row['number'] !== ''
                    ? $row['number'] === $number && $same($row['date'], $date)
                    : $number === '' && $row['date'] !== '' && $date !== '' && strtotime($row['date']) === strtotime($date);
                if ($matched) {
                    $ids[(int)$candidate['id']] = (int)$candidate['id'];
                    $found = true;
                }
            }
            $complete = $complete && $found;
        }
        foreach ($stored['text'] as $text) {
            $found = false;
            foreach ($candidates as $candidate) {
                $number = trim((string)$candidate['number']);
                $time = trim((string)$candidate['date']) !== '' ? strtotime((string)$candidate['date']) : false;
                $matched = $number !== ''
                    ? (bool)preg_match('~№\s*'.preg_quote($number, '~').'(?![\p{L}\p{N}/_.\-])~u', $text)
                    : $time && mb_strpos($text, 'от '.date('d.m.Y', $time)) !== false && mb_strpos($text, '№') === false;
                if ($matched) {
                    $ids[(int)$candidate['id']] = (int)$candidate['id'];
                    $found = true;
                }
            }
            $complete = $complete && $found;
        }

        return ['ids' => array_values($ids), 'complete' => $complete];
    }

    /**
     * Данные документа для выдачи сотруднику (API, форма): основание-договор, сохранённое
     * в документе (`upd.base_document_number/date`, перечень `base_documents`, строка
     * `waybill.base_document`), отдаётся тому, кто видит договоры-источники этого основания
     * ({@see documentSource()}). Сотруднику, который не видит хотя бы один из них, оно не
     * называется: вид «Договор» остаётся, номер и дата убираются, `contract_basis_hidden`
     * = true. Основание, введённое вручную (источников нет), видно всем. У документа с
     * неизвестным источником (записан до шага Д1-13) источник ищется по нынешним счетам и
     * услугам — только если номер там совпадает; не нашёлся — основание отдаётся одному
     * администратору. Служебный ключ источников из выдачи убирается всегда.
     * Печать и XML этим не пользуются: в них договор печатается.
     *
     * @param ShopDocument $document
     * @param mixed $documentData значение `document_data` документа
     * @param \skeeks\cms\models\User|null $user по умолчанию — текущий сотрудник
     * @return array [данные для выдачи, скрыто ли основание]
     */
    public static function documentDataFor(ShopDocument $document, $documentData, $user = null)
    {
        if (!is_array($documentData)) {
            return [$documentData, false];
        }
        $source = static::documentSource($document, $documentData);
        unset($documentData[self::SOURCE_KEY]);
        $stored = static::storedContractBasis($documentData);
        if (!class_exists(self::CONTRACT_CLASS) || (!$stored['rows'] && !$stored['text'])) {
            return [$documentData, false];
        }
        $guest = $user === null && (!\Yii::$app->has('user') || \Yii::$app->user->isGuest);
        if ($source !== null && $source['state'] === self::SOURCE_MANUAL) {
            return [$documentData, false];
        }
        if ($source === null) {
            // Источник неизвестен: только договоры нынешних связей, с которыми записанное совпало целиком.
            // Новый, ещё не сохранённый документ из счёта несёт счета в своих полях.
            $match = static::matchSource($stored, static::sourceCandidates($document, $document->isNewRecord ? $document->clientBills() : null));
            $ids = $match['complete'] && $match['ids'] ? $match['ids'] : null;
        } else {
            $ids = $source['ids'];
        }
        if ($ids === null) {
            $viewer = $guest ? null : ($user ?: \Yii::$app->user->identity);
            $visible = $viewer && class_exists(\skeeks\cms\crm\CrmAccess::class) && \skeeks\cms\crm\CrmAccess::instance()->isAdmin($viewer);
        } else {
            $class = self::CONTRACT_CLASS;
            $visible = !$guest && (int)$class::find()->forManager($user)->andWhere([$class::tableName().'.id' => $ids])->count() === count($ids);
        }
        if ($visible) {
            return [$documentData, false];
        }

        return [static::withoutContractBasis($documentData), true];
    }

    /**
     * Данные документа без основания-договора: номер, дата, перечень и строка накладной.
     *
     * @param array $documentData
     * @return array
     */
    public static function withoutContractBasis(array $documentData)
    {
        foreach ($documentData as $section => $values) {
            if (!is_array($values) || $section === self::SOURCE_KEY) {
                continue;
            }
            if (!empty($values['base_documents'])) {
                $documentData[$section]['base_documents'] = [];
            }
            if (mb_stripos(trim((string)ArrayHelper::getValue($values, 'base_document_name')), self::BASE_NAME) === 0
                && (trim((string)ArrayHelper::getValue($values, 'base_document_number')) !== '' || trim((string)ArrayHelper::getValue($values, 'base_document_date')) !== '')) {
                $documentData[$section]['base_document_number'] = '';
                $documentData[$section]['base_document_date'] = '';
            }
            // Основание одной строкой (накладная): «Договор №… от …», у договора без номера — «Договор от …».
            if (isset($values['base_document']) && static::namesContract($values['base_document'])) {
                $documentData[$section]['base_document'] = '';
            }
        }

        return $documentData;
    }

    /**
     * @param ShopBill $bill  запись, с которой работает вызывающий: получает новое значение
     * @param ShopBill $fresh она же, перечитанная из базы
     * @param string $signature
     */
    protected static function write(ShopBill $bill, ShopBill $fresh, $signature)
    {
        $live = static::live($fresh);
        $value = json_encode(['at' => time(), 'sig' => $signature, 'v' => self::SIGNATURE_VERSION, 'kind' => $live['kind'], 'rows' => $live['rows']], JSON_UNESCAPED_UNICODE);
        // Мимо save(): запись основания — не правка счёта сотрудником, в ленте «Изменение данных» её нет.
        ShopBill::updateAll([self::COLUMN => $value], ['id' => (int)$bill->id]);
        if ($bill->hasAttribute(self::COLUMN)) {
            $bill->setAttribute(self::COLUMN, $value);
            $bill->setOldAttribute(self::COLUMN, $value);
        }
    }

    /**
     * Договоры услуг счёта или документа, которые видит сотрудник (в любом состоянии).
     * Недоступный договор в интерфейсе не называется — его здесь нет.
     *
     * @param ShopBill|ShopDocument $record
     * @param \skeeks\cms\models\User|null $user по умолчанию — текущий сотрудник
     * @return array[] contract (CmsContract), note (почему не печатается основанием)
     */
    public static function visible($record, $user = null)
    {
        if ($user === null && (!\Yii::$app->has('user') || \Yii::$app->user->isGuest)) {
            return [];
        }

        $rows = $record instanceof ShopDocument ? static::documentRows($record) : static::rows($record);
        $ids = [];
        foreach ($rows as $row) {
            if ($row['contract']) {
                $ids[(int)$row['contract']->id] = (int)$row['contract']->id;
            }
        }
        // Счёт с записанным основанием: договоры записи показываются тоже (услуга могла
        // с тех пор сменить договор), а пометка говорит о записи, а не о текущем состоянии.
        $written = $record instanceof ShopBill ? static::recorded($record) : null;
        $writtenIds = [];
        foreach ($written ? $written['rows'] : [] as $row) {
            if ($row['id']) {
                $writtenIds[$row['id']] = $ids[$row['id']] = $row['id'];
            }
        }
        if (!$ids) {
            return [];
        }

        $class = self::CONTRACT_CLASS;
        $seen = ArrayHelper::index($class::find()->forManager($user)->andWhere([$class::tableName().'.id' => $ids])->all(), 'id');
        $result = [];
        foreach ($ids as $id) {
            if (!isset($seen[$id])) {
                continue;
            }
            $note = static::notBasisReason($seen[$id]);
            if ($written) {
                if (isset($writtenIds[$id])) {
                    $note = $note === '' ? '' : 'Основание записано при выставлении счёта и печатается (сейчас договор: '.mb_strtolower($seen[$id]->getStateName()).')';
                } elseif ($note === '') {
                    $note = 'В этом счёте не печатается: счёт выставлен раньше, чем договор стал основанием. Нажмите «Обновить основание»';
                }
            }
            $result[] = ['contract' => $seen[$id], 'note' => $note];
        }

        return $result;
    }

    /**
     * @param array[] $rows item, deal, contractId
     * @param ShopBill|ShopDocument|null $record чей это договор должен быть: договор другого клиента строке не даётся
     * @return array[] item, deal, contract, basis
     */
    protected static function withContracts(array $rows, $record = null)
    {
        $ids = [];
        foreach ($rows as $row) {
            if ($row['contractId']) {
                $ids[$row['contractId']] = $row['contractId'];
            }
        }
        $contracts = [];
        if ($ids) {
            $class = self::CONTRACT_CLASS;
            $contracts = ArrayHelper::index($class::find()->andWhere([$class::tableName().'.id' => $ids])->all(), 'id');
        }

        // Годность договора считается один раз на договор, а не на каждую его строку.
        $basis = [];
        foreach ($contracts as $id => $contract) {
            if ($record && !static::sameClient($contract, $record)) {
                unset($contracts[$id]);
                continue;
            }
            $basis[$id] = static::isBasis($contract);
        }

        foreach ($rows as &$row) {
            $contract = $contracts[$row['contractId']] ?? null;
            $row['basis'] = $contract && $basis[$row['contractId']] ? $contract : null;
            unset($row['contractId']);
            $row['contract'] = $contract;
        }
        unset($row);

        return $rows;
    }

    /**
     * @param CmsDeal|null $deal
     * @return int 0 — договора нет либо ядро без договоров
     */
    protected static function contractId($deal)
    {
        if (!$deal || !class_exists(self::CONTRACT_CLASS) || !$deal->hasAttribute('cms_contract_id')) {
            return 0;
        }

        return (int)$deal->cms_contract_id;
    }
}
