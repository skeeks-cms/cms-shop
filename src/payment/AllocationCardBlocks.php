<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\shop\payment;

use skeeks\cms\backend\widgets\BackendSurfaceWidget;
use skeeks\cms\models\CmsCompany;
use skeeks\cms\models\CmsDeal;
use skeeks\cms\models\CmsUser;
use skeeks\cms\rbac\CmsManager;
use yii\base\Event;
use yii\helpers\Html;

/**
 * Блоки разноски платежей в карточках CRM через CrmCardBlocksWidget (ядро о
 * магазине не знает): «Расчёты» — долг, просрочено и аванс компании или
 * клиента; «Оплата услуги» — выставлено, оплачено и остаток по услуге.
 *
 * Суммы видит сотрудник с доступом к админке, которому клиент открыт целиком
 * (администратор или уровень «Полный», CrmAccess::seesWholeClient()).
 */
class AllocationCardBlocks
{
    const PRIORITY = 60;

    /**
     * Подписка в веб-приложении; со старым ядром без CrmCardBlocksWidget — ничего.
     */
    public static function register()
    {
        $widget = '\skeeks\cms\widgets\admin\CrmCardBlocksWidget';
        if (!class_exists($widget)) {
            return;
        }

        Event::on($widget, $widget::EVENT_BLOCKS, static function ($event) {
            $owner = $event->owner;
            $html = '';
            if ($owner instanceof CmsCompany) {
                $html = static::clientBlock((int)$owner->id, null);
            } elseif ($owner instanceof CmsUser && !$owner->is_worker) {
                $html = static::clientBlock(null, (int)$owner->id);
            } elseif ($owner instanceof CmsDeal) {
                $html = static::dealBlock($owner);
            }
            if ($html !== '') {
                $event->blocks['payment-allocation'] = $html;
                $event->priority['payment-allocation'] = static::PRIORITY;
            }
        });
    }

    /**
     * Видит ли текущий сотрудник деньги клиента.
     *
     * @param int|null $companyId
     * @param int|null $userId
     * @return bool
     */
    public static function canSeeMoney($companyId, $userId)
    {
        if (!\Yii::$app->has('user') || \Yii::$app->user->isGuest || !\Yii::$app->user->can(CmsManager::PERMISSION_ADMIN_ACCESS)) {
            return false;
        }
        if (\Yii::$app->user->can(CmsManager::PERMISSION_ROLE_ADMIN_ACCESS)) {
            return true;
        }
        $access = '\skeeks\cms\crm\CrmAccess';
        if (!class_exists($access) || !method_exists($access, 'seesWholeClient')) {
            return true;
        }

        $code = $companyId ? 'company' : 'client';
        $id = (int)($companyId ?: $userId);

        return $id && $access::seesWholeClient($access::instance()->wholeClientLevel((int)\Yii::$app->user->id, $code, $id));
    }

    /**
     * «Расчёты» компании или клиента без компании.
     *
     * @param int|null $companyId
     * @param int|null $userId
     * @return string
     */
    public static function clientBlock($companyId, $userId)
    {
        if (!PaymentAllocator::isReady() || !static::canSeeMoney($companyId, $userId)) {
            return '';
        }

        $balance = (new PaymentAllocator())->balance($companyId, $userId);
        $rows = '';
        foreach ($balance as $currency => $row) {
            if ($row['debt'] > 0) {
                $rows .= static::row('file', 'Долг', static::money($row['debt'], $currency),
                    $row['bills'].' '.static::plural($row['bills'], 'счёт', 'счёта', 'счетов').' к оплате', $row['overdue'] > 0 ? 'просрочено '.static::money($row['overdue'], $currency) : '');
            }
            if ($row['advance'] > 0) {
                $rows .= static::row('plus', 'Аванс', static::money($row['advance'], $currency), 'зачтётся в следующий счёт кнопкой «Зачесть аванс»', '');
            }
        }
        if ($rows === '') {
            $rows = Html::tag('div', 'Долгов и аванса нет', ['class' => 'sx-contact-empty']);
        }

        return static::surface('Расчёты', $rows);
    }

    /**
     * «Оплата услуги»: доля услуги в её счетах.
     *
     * @param CmsDeal $deal
     * @return string
     */
    public static function dealBlock(CmsDeal $deal)
    {
        if (!PaymentAllocator::isReady() || !static::canSeeMoney($deal->cms_company_id, $deal->cms_user_id)) {
            return '';
        }

        $paid = (new PaymentAllocator())->dealPaid($deal);
        $rows = '';
        foreach ($paid as $currency => $row) {
            $rows .= static::row('file', 'Выставлено в счетах', static::money($row['billed'], $currency), '', '');
            $rows .= static::row('plus', 'Оплачено за услугу', static::money($row['paid'], $currency), '', '');
            if ($row['remaining'] > 0) {
                $rows .= static::row('bell', 'Осталось оплатить', static::money($row['remaining'], $currency), '', '');
            }
        }
        if ($rows === '') {
            $rows = Html::tag('div', 'Счетов по услуге пока нет', ['class' => 'sx-contact-empty']);
        } else {
            $rows .= Html::tag('div', 'Счёт на несколько услуг делится по строкам счёта, остальное — пропорционально тарифу услуги.', ['class' => 'sx-contact-empty']);
        }

        return static::surface('Оплата услуги', $rows);
    }

    protected static function surface($title, $rows)
    {
        $view = \Yii::$app->view;
        if (class_exists('\skeeks\cms\assets\admin\CrmContactsAsset')) {
            \skeeks\cms\assets\admin\CrmContactsAsset::register($view);
        }

        return BackendSurfaceWidget::widget([
            'title'      => $title,
            'titleTag'   => 'h2',
            'raised'     => true,
            'responsive' => true,
            'content'    => Html::tag('div', $rows, ['class' => 'sx-contact-list']),
        ]);
    }

    protected static function row($icon, $label, $value, $note, $warning)
    {
        $iconHtml = class_exists('\skeeks\cms\widgets\admin\CrmContactBlockWidget')
            ? \skeeks\cms\widgets\admin\CrmContactBlockWidget::icon($icon, 16)
            : '';
        $body = Html::tag('span', Html::encode($label), ['class' => 'sx-contact-label'])
            .Html::tag('span', Html::encode($value), ['class' => 'sx-contact-value'])
            .($note !== '' ? Html::tag('span', Html::encode($note), ['class' => 'sx-contact-note']) : '')
            .($warning !== '' ? Html::tag('span', Html::encode($warning), ['class' => 'sx-contact-note', 'style' => 'color: var(--sx-color-danger, #c0392b)']) : '');

        return Html::tag('div',
            Html::tag('span', $iconHtml, ['class' => 'sx-contact-icon']).Html::tag('div', $body, ['class' => 'sx-contact-body']),
            ['class' => 'sx-contact-row']
        );
    }

    protected static function money($amount, $currency)
    {
        return \Yii::$app->formatter->asDecimal((float)$amount, 2).' '.$currency;
    }

    protected static function plural($n, $one, $few, $many)
    {
        $n = abs((int)$n) % 100;
        $n1 = $n % 10;
        if ($n > 10 && $n < 20) {
            return $many;
        }
        if ($n1 > 1 && $n1 < 5) {
            return $few;
        }

        return $n1 == 1 ? $one : $many;
    }
}
