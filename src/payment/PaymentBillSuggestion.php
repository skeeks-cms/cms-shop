<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\shop\payment;

use skeeks\cms\models\CmsDeal;
use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\shop\models\ShopPayment;
use yii\base\BaseObject;
use yii\base\Exception;
use yii\db\Expression;
use yii\helpers\ArrayHelper;

/**
 * Подсказка при разборе входящего платежа: к каким счетам (и через них — к
 * каким услугам) его, вероятно, надо привязать.
 *
 * Работает для платежа из любого источника (банк, касса, ручной ввод) и не
 * зависит от формата выписки конкретного банка:
 *
 * 1. Из назначения платежа берутся номера, явно названные номером счёта
 *    (номер счёта в CRM = его id), см. {@see extractBillNumbers()}.
 * 2. Счёт подходит, только если он не оплачен и не отменён, того же
 *    плательщика ({@see payerCondition()}), в валюте платежа, доступен
 *    сотруднику (forManager) и выставлен не позже дня платежа.
 * 3. Если в назначении номеров счетов нет вовсе — единственный такой счёт
 *    ровно на сумму платежа («подходит по сумме»). Если номер назван, но не
 *    подошёл или не разобран ({@see mentionsBillNumber()}), — подсказки нет.
 *
 * Ничего не сохраняет: привязку делает {@see apply()} по подтверждению
 * сотрудника. Привязка идёт через обычные связи платежа `bills`/`deals`,
 * поэтому её обработают те же правила оплаты счёта, что и форму платежа
 * (а позже — распределение сумм П4б).
 */
class PaymentBillSuggestion extends BaseObject
{
    const REASON_NUMBER = 'number';
    const REASON_AMOUNT = 'amount';

    /**
     * Ключ флеш-сообщения с результатом «Привязать» для карточки платежа.
     */
    const FLASH = 'sx-payment-bill-suggestion';

    /**
     * @var ShopPayment
     */
    public $payment;

    /**
     * @var ShopBill[]|null
     */
    private $_bills;

    /**
     * @var string|null
     */
    private $_reason;

    /**
     * Номера счетов, явно указанные в назначении платежа.
     *
     * Номер считается номером счёта, только если ближайшее слово перед ним —
     * «счёт» в любой форме или «сч.» (не «счёт-фактура»), а не «договор»,
     * «акт», «ИНН», «заказ» и т.п. Так берутся и списки: «счёт №5223 от
     * 6 октября и №5264», «по счетам 5270 и 5269». Даты, суммы («20000-00»,
     * «8500 рублей») и годы («2026 год») отбрасываются. Ведущие нули не важны.
     *
     * @param string $comment
     * @return int[]
     */
    public static function extractBillNumbers($comment)
    {
        $text = (string)$comment;
        if (trim($text) === '') {
            return [];
        }

        // Латинская «c» вместо русской: «cчету»
        $text = preg_replace('/c(?=ч)/iu', 'с', $text);

        // Даты: 28.09.2026, 05.10.26, 16/09/2020, 30-11-2026, 2026-10-28, 2026/11/30, 2026.11.30
        $text = preg_replace('/(?<!\d)\d{1,2}([.\/])\d{1,2}\1\d{2,4}(?!\d)/u', ' ', $text);
        $text = preg_replace('/(?<!\d)\d{1,2}-\d{1,2}-\d{4}(?!\d)/u', ' ', $text);
        $text = preg_replace('/(?<!\d)\d{4}([-.\/])\d{1,2}\1\d{1,2}(?!\d)/u', ' ', $text);
        // Дробь с пробелами — часть одного номера: «4172 / 1» → «4172/1»
        $text = preg_replace('/(?<=[\p{L}\d])\s*\/\s*(?=[\p{L}\d])/u', '/', $text);
        // Список номеров через запятую сразу после «счёт»: «по счетам 41,42,43»,
        // «№41, №42» — это номера, а не сумма с копейками.
        $text = preg_replace_callback(
            '/(?<![а-яёa-z])(?:сч[её]т(?:а|у|ом|е|ы|ов|ам|ах)?(?![а-яё])|сч\.?)[\s№N#:.]*\d+(?:\s*,\s*(?:№\s*)?\d+)+/iu',
            function ($m) {
                return preg_replace('/\s*,\s*/u', ' и ', $m[0]);
            },
            $text
        );
        // Суммы с копейками: 20000-00, 10510.56
        $text = preg_replace('/(?<!\d)\d+[-.,]\d{2}(?!\d)/u', ' ', $text);
        // Даты словами: «от 26 ноября 2026», «3 марта», «в октябре 2026»
        $months = '(?:янв|фев|мар|апр|ма[йя]|июн|июл|авг|сен|окт|ноя|дек)[а-яё]*\.?';
        $text = preg_replace('/(?<!\d)\d{1,2}\s+'.$months.'(?:\s+\d{4})?/iu', ' ', $text);
        $text = preg_replace('/'.$months.'\s+\d{4}/iu', ' ', $text);

        // Слова ищутся с начала слова: «Расчёт №4172» — не счёт.
        $keyword = '/(?<![а-яёa-z])(?:(?<other>сч[её]т[а-яё]*[\s-]*фактур[а-яё]*|с\/ф|дог[а-яё]*|акт[а-яё]*|инн|кпп|огрн|заказ[а-яё]*|упд|накладн[а-яё]*|дс(?![а-яё])|доп[а-яё]*\.?\s*согл[а-яё]*|тел[а-яё]*)'
            .'|(?<bill>сч[её]т(?:а|у|ом|е|ы|ов|ам|ах)?(?![а-яё])|сч\.|сч(?=\s*(?:№|N|\d))))/iu';
        // Что может стоять между «счёт» и номером: знаки, «№/N/No», «на оплату»,
        // «от» и «г./года» вырезанной даты, «и», другие номера того же списка.
        $chain = '/^(?:[\s.,;:#№\/+\-–—()]|\d|(?<![а-яёa-z])(?:no|nr|n|от|и|г|года?|гг|на\s+оплату)(?![а-яёa-z]))*$/iu';

        if (!preg_match_all('/(?<!\d)0*(\d{1,9})(?!\d)/u', $text, $numbers, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        $result = [];
        foreach ($numbers[1] as $i => [$number, $offset]) {
            $end = $offset + strlen($number);
            $after = mb_strcut($text, $end, 24, 'UTF-8');

            // Номер берётся целиком — до пробела, запятой, «;» или скобки — и
            // считается ID счёта, только если кроме цифр в нём лишь «№/N/No/сч.»
            // впереди и знак препинания или служебное «от», «г.», «руб» сзади.
            // «№АБ-4172», «№4172/1», «№4172.1», «№4172_1», «4172МСК» — составные.
            $start = $numbers[0][$i][1];
            preg_match('/[^\s,;()]*$/u', substr($text, 0, $start), $left);
            preg_match('/^[^\s,;()]*/u', substr($text, $end), $right);
            // Слева: «№», «N», «No.», «сч.», в т.ч. после сокращения «Опл.сч.».
            // Справа: точка/двоеточие или начало следующей фразы без пробела —
            // только обычные для назначения слова («3028.НДС», «.Без налога»);
            // «№4172.МСК» — составной номер.
            if (!preg_match('/^(?:(?:\S*\.)?(?:сч[её]т(?:а|у|ом|е|ы|ов|ам|ах)?|сч\.?)|№|#|n|no\.?|nr\.?)*[№#:.]*$/iu', $left[0])
                || !preg_match('/^(?:от|г\.?|гг\.?|года?|р\.?|руб[а-яё]*\.?|и)?(?:[.:]+(?:(?:ндс|без|сумма|в|за|оплата|опл|предоплата|доплата|услуг[а-яё]*|сопровожд[а-яё]*|продвижени[а-яё]*)(?!\p{L})\S*)?)?$/iu', $right[0])) {
                continue;
            }

            // Сумма или год: «8500 рублей», «2026 год», «2019г.»
            if (preg_match('/^\s*(?:руб|р\.|р(?![а-яё])|₽|rub|год|г\.|гг|г(?![а-яё]))/iu', $after)) {
                continue;
            }

            // Ближайшее слово перед номером — «счёт», и между ними только
            // перечисление номеров: «№», «N», «от <даты>», «г.», «и», запятые.
            // «по счёту №4172 за 12 месяцев» — 12 уже не номер счёта.
            $before = substr($text, 0, $end);
            if (!preg_match_all($keyword, $before, $words, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                continue;
            }
            $last = end($words);
            if (empty($last['bill']) || $last['bill'][1] < 0 || (!empty($last['other']) && $last['other'][1] >= 0)) {
                continue;
            }
            $gap = substr($text, $last['bill'][1] + strlen($last['bill'][0]), $offset - $last['bill'][1] - strlen($last['bill'][0]));
            if (!preg_match($chain, $gap)) {
                continue;
            }

            $number = (int)$number;
            if ($number > 0 && !in_array($number, $result, true)) {
                $result[] = $number;
            }
        }

        return $result;
    }

    /**
     * В назначении сразу после слова «счёт»/«сч.» стоит номер: «по счетам 41,42»,
     * «счёт №0», «№АБ-4172», «№4172/1». Тогда счёт назван явно, даже если номер не удалось разобрать, и
     * подбирать другой счёт по сумме нельзя.
     *
     * @param string $comment
     * @return bool
     */
    public static function mentionsBillNumber($comment)
    {
        $text = preg_replace('/c(?=ч)/iu', 'с', (string)$comment);

        // Номер может быть составным: «№АБ-4172», «№4172/1».
        return (bool)preg_match('/(?<![а-яёa-z])(?:сч[её]т(?:а|у|ом|е|ы|ов|ам|ах)?(?![а-яё])|сч\.?)(?:\s+на\s+оплату)?(?:[\s№#:.(]|(?<!\p{L})(?:no|nr|n)(?!\p{L}))*[^\s,;()]*?\d/iu', $text);
    }

    /**
     * Условие «запись того же плательщика» для счетов и услуг (поля
     * cms_company_id / cms_user_id). Если у платежа есть компания — её записи
     * и записи этого же клиента без компании; запись другой компании с тем же
     * контактным лицом не подходит. Без компании — только записи клиента без
     * компании.
     *
     * @param ShopPayment $payment
     * @param string      $table
     * @return array|null null — у платежа нет плательщика
     */
    public static function payerCondition(ShopPayment $payment, $table)
    {
        if ($payment->cms_company_id) {
            $condition = ['or', [$table.'.cms_company_id' => $payment->cms_company_id]];
            if ($payment->cms_user_id) {
                $condition[] = ['and', [$table.'.cms_company_id' => null], [$table.'.cms_user_id' => $payment->cms_user_id]];
            }

            return $condition;
        }

        if ($payment->cms_user_id) {
            // Личный платёж — только личные записи клиента: счёт компании, где он
            // контактное лицо, оплачивает компания, а не он.
            return ['and', [$table.'.cms_company_id' => null], [$table.'.cms_user_id' => $payment->cms_user_id]];
        }

        return null;
    }

    /**
     * Конец календарного дня платежа в часовом поясе сайта: счёт, выставленный
     * позже, этим платежом оплачен быть не мог.
     *
     * @param ShopPayment $payment
     * @return int|null
     */
    public static function paymentDayEnd(ShopPayment $payment)
    {
        $paidAt = (int)(($payment->hasAttribute('operation_at') ? $payment->operation_at : null) ?: $payment->created_at);
        if ($paidAt <= 0) {
            return null;
        }

        $date = new \DateTime('@'.$paidAt);
        $date->setTimezone(new \DateTimeZone(\Yii::$app->timeZone ?: 'UTC'));
        $date->setTime(23, 59, 59);

        return $date->getTimestamp();
    }

    /**
     * Можно ли вообще что-то подсказывать для этого платежа.
     *
     * @return bool
     */
    public function isApplicable()
    {
        $payment = $this->payment;

        return $payment
            && !$payment->isNewRecord
            && $payment->is_debit
            && ($payment->cms_company_id || $payment->cms_user_id)
            && !$payment->bills;
    }

    /**
     * Неоплаченные и не отменённые счета плательщика в валюте платежа,
     * доступные текущему сотруднику и выставленные не позже дня платежа.
     *
     * @return \yii\db\ActiveQuery
     */
    public function openBillsQuery()
    {
        $payment = $this->payment;
        $table = ShopBill::tableName();

        $query = ShopBill::find()->forManager();
        $query->andWhere(static::payerCondition($payment, $table) ?: '0=1');
        $query->andWhere([$table.'.paid_at' => null, $table.'.closed_at' => null]);

        $currency = (string)$payment->currency_code ?: (string)\Yii::$app->money->currencyCode;
        if ($currency !== '') {
            $query->andWhere([$table.'.currency_code' => $currency]);
        }

        if ($dayEnd = static::paymentDayEnd($payment)) {
            $query->andWhere(['<=', $table.'.created_at', $dayEnd]);
        }

        return $query;
    }

    /**
     * Предлагаемые счета (пусто — подсказки нет).
     *
     * @return ShopBill[]
     */
    public function getBills()
    {
        if ($this->_bills !== null) {
            return $this->_bills;
        }

        $this->_bills = [];
        if (!$this->isApplicable()) {
            return $this->_bills;
        }

        $numbers = static::extractBillNumbers($this->payment->comment);
        if ($numbers) {
            // Счёт назван явно: предлагаем только названные. Не подошёл ни один —
            // подсказки нет, другой счёт по сумме не подбираем.
            $bills = $this->openBillsQuery()
                ->andWhere([ShopBill::tableName().'.id' => $numbers])
                ->indexBy('id')
                ->all();
            foreach ($numbers as $number) {
                if (isset($bills[$number])) {
                    $this->_bills[] = $bills[$number];
                }
            }
            if ($this->_bills) {
                $this->_reason = self::REASON_NUMBER;
            }

            return $this->_bills;
        }
        if (static::mentionsBillNumber($this->payment->comment)) {
            // Счёт назван, но номер не разобран — по сумме не подбираем.
            return $this->_bills;
        }

        $amount = round((float)$this->payment->amount, 2);
        if ($amount > 0) {
            $byAmount = $this->openBillsQuery()
                ->andWhere(['=', new Expression('ROUND('.ShopBill::tableName().'.amount, 2)'), $amount])
                ->limit(2)
                ->all();
            if (count($byAmount) === 1) {
                $this->_bills = $byAmount;
                $this->_reason = self::REASON_AMOUNT;
            }
        }

        return $this->_bills;
    }

    /**
     * Почему предложены счета: по номеру в назначении или по сумме.
     *
     * @return string|null
     */
    public function getReason()
    {
        $this->getBills();

        return $this->_reason;
    }

    /**
     * Итог счетов.
     *
     * @param ShopBill[]|null $bills по умолчанию — предложенные
     * @return float
     */
    public function getBillsTotal(array $bills = null)
    {
        $total = 0;
        foreach ($bills === null ? $this->getBills() : $bills as $bill) {
            $total += (float)$bill->amount;
        }

        return round($total, 2);
    }

    /**
     * Сумма предложенных счетов совпадает с суммой платежа.
     *
     * @return bool
     */
    public function getIsAmountMatched()
    {
        return $this->getBills() && $this->getBillsTotal() === round((float)$this->payment->amount, 2);
    }

    /**
     * Можно привязать все предложенные счета разом. Несколько счетов — только
     * если денег платежа хватает на все: иначе действующие правила оплаты
     * засчитали бы весь платёж каждому счёту и отметили оплаченными все
     * (распределение сумм по счетам — этап П4б). Тогда — по одному счёту.
     *
     * @return bool
     */
    public function getCanLinkAll()
    {
        $bills = $this->getBills();

        return count($bills) === 1
            || ($bills && ShopPayment::isAmountEnoughForBill($this->payment->amount, $this->getBillsTotal()));
    }

    /**
     * Услуги счетов (по умолчанию — предложенных), доступные сотруднику и того
     * же плательщика.
     *
     * @param ShopBill[]|null $bills
     * @return CmsDeal[]
     */
    public function getDeals(array $bills = null)
    {
        $ids = [];
        foreach ($bills === null ? $this->getBills() : $bills as $bill) {
            foreach ($bill->deals as $deal) {
                $ids[$deal->id] = (int)$deal->id;
            }
        }
        if (!$ids) {
            return [];
        }

        $table = CmsDeal::tableName();

        return CmsDeal::find()
            ->forManager()
            ->andWhere([$table.'.id' => array_values($ids)])
            ->andWhere(static::payerCondition($this->payment, $table) ?: '0=1')
            ->orderBy([$table.'.id' => SORT_ASC])
            ->all();
    }

    /**
     * Привязать платёж к выбранным счетам из подсказки и их услугам.
     *
     * Принимается только то, что подсказка предлагает прямо сейчас: каждый
     * выбранный счёт должен в ней быть (иначе ошибка, а не частичная
     * привязка), несколько счетов — только если на них хватает денег.
     * Проверка и запись идут в одной транзакции с блокировкой платежа и счетов.
     *
     * @param int[] $billIds
     * @return ShopBill[] привязанные счета
     * @throws Exception
     */
    public function apply(array $billIds)
    {
        $billIds = array_values(array_unique(array_filter(array_map('intval', $billIds))));
        if (!$billIds) {
            throw new Exception('Не выбран счёт.');
        }

        $payment = $this->payment;
        $db = ShopPayment::getDb();
        $transaction = $db->beginTransaction();
        try {
            // Блокировка до записи: параллельная оплата, отмена или привязка
            // дождётся окончания и увидит итог.
            $db->createCommand('SELECT id FROM '.$db->quoteTableName(ShopPayment::tableName()).' WHERE id = :id FOR UPDATE', [':id' => (int)$payment->id])->execute();
            $db->createCommand('SELECT id FROM '.$db->quoteTableName(ShopBill::tableName()).' WHERE id IN ('.implode(',', $billIds).') FOR UPDATE')->execute();

            $payment->refresh();
            $fresh = new static(['payment' => $payment]);
            $offered = ArrayHelper::index($fresh->getBills(), 'id');

            $bills = [];
            foreach ($billIds as $billId) {
                if (!isset($offered[$billId])) {
                    throw new Exception('Подсказка устарела: счёт №'.$billId.' уже оплачен, отменён, недоступен или платёж уже привязан. Обновите карточку платежа.');
                }
                $bills[] = $offered[$billId];
            }

            if (count($bills) > 1 && !ShopPayment::isAmountEnoughForBill($payment->amount, $fresh->getBillsTotal($bills))) {
                throw new Exception('Суммы платежа не хватает на все счета. Привяжите счета по одному.');
            }

            $deals = $fresh->getDeals($bills);

            $payment->bills = array_values(array_unique(array_merge(ArrayHelper::getColumn($payment->bills, 'id'), ArrayHelper::getColumn($bills, 'id'))));
            $payment->deals = array_values(array_unique(array_merge(ArrayHelper::getColumn($payment->deals, 'id'), ArrayHelper::getColumn($deals, 'id'))));

            if (!$payment->save()) {
                throw new Exception('Не удалось привязать платёж: '.implode(' ', $payment->getFirstErrors()));
            }

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return $bills;
    }
}
