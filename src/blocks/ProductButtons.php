<?php

namespace skeeks\cms\shop\blocks;

use skeeks\cms\shop\assets\ProductButtonsAsset;
use skeeks\cms\shop\helpers\ProductCard;
use skeeks\cms\shop\widgets\ShopGlobalWidget;
use yii\helpers\Html;
use yii\web\View;

/**
 * Кнопки товара для своего шаблона карточки: корзина, избранное, сравнение. Что делает кнопка корзины, решил ProductCard::getAction(), отметки
 * посетителя — ProductCardData::visitorMarks(). Нажатие обслуживает ProductButtons.js через прежние действия магазина.
 *
 * Имена классов и признаков — договор с авторами шаблонов: sx-cart-button, sx-favorite-button, sx-compare-button, состояния is-active, is-busy, is-added.
 */
final class ProductButtons
{
    private const HEART = '<path d="M12 20.5 3.9 12.6a5 5 0 0 1 7.1-7.1l1 1 1-1a5 5 0 0 1 7.1 7.1z"/>';
    private const SCALES = '<path d="M5 20V10M12 20V4M19 20v-7"/>';

    /**
     * @param array                 $item id, name, url, action, action_text
     * @param array<string, string> $args class, label — подпись вместо «В корзину»
     */
    public static function cart(array $item, array $args, bool $isPreview): string
    {
        $isCart = $item['action'] === ProductCard::ACTION_CART;
        $text = $isCart && ($args['label'] ?? '') !== '' ? $args['label'] : (string)$item['action_text'];

        // Ссылка, а не <button>: без скрипта она ведёт на страницу товара. Кнопкой для чтения с экрана её делает скрипт.
        return self::tag('a', self::encode($text), 'sx-cart-button'.($isCart ? '' : ' sx-cart-button--more'), $args, [
            'href'       => $item['url'],
            'aria-label' => $text.': '.$item['name'],
        ] + ($isCart ? self::live('cart', $item, $isPreview) : []));
    }

    /**
     * @param string                $kind favorite или compare
     * @param array                 $item id, name
     * @param array<string, string> $args class, label, label_on — подпись включённой кнопки
     */
    public static function mark(string $kind, array $item, array $args, bool $isOn, bool $isPreview): string
    {
        $title = $kind === 'favorite' ? \Yii::t('skeeks/shop/app', 'To favorites') : \Yii::t('skeeks/shop/app', 'To comparison');
        $off = $args['label'] ?? '';
        $on = ($args['label_on'] ?? '') !== '' ? $args['label_on'] : $off;
        $text = $isOn ? $on : $off;
        $icon = '<svg class="sx-button-icon" aria-hidden="true" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
            .($kind === 'favorite' ? self::HEART : self::SCALES).'</svg>';

        return self::tag('button', $icon.($off === '' && $on === '' ? '' : '<span class="sx-button-label">'.self::encode($text).'</span>'), "sx-$kind-button".($isOn ? ' is-active' : ''), $args, [
            'type'         => 'button',
            'aria-pressed' => $isOn ? 'true' : 'false',
            'aria-label'   => ($text === '' ? $title : $text).': '.$item['name'],
        ] + ($on === $off || $isPreview ? [] : ['data-label' => $off, 'data-label-on' => $on]) + self::live($kind, $item, $isPreview));
    }

    /** Скрипт кнопок и закрытия 18+. Без штатных скриптов магазина на странице он подключит и их. */
    public static function register(View $view): void
    {
        ProductButtonsAsset::register($view);
        if (isset($view->params[self::class])) {
            return;
        }
        $view->params[self::class] = true;
        // В конце страницы, а не сейчас: показ блока ещё могут отменить вместе со всем, что он подключил, а виджет магазина помнит, что уже сработал.
        $view->on(View::EVENT_END_BODY, static function () use ($view) {
            isset($view->assetBundles[ProductButtonsAsset::class]) && ShopGlobalWidget::widget();
        });
    }

    private static function live(string $kind, array $item, bool $isPreview): array
    {
        return $isPreview ? ['aria-disabled' => 'true', 'title' => \Yii::t('skeeks/shop/app', 'This is a draft preview: the button does not work here')] : ['data-sx-element' => $kind, 'data-id' => (int)$item['id']];
    }

    private static function tag(string $name, string $content, string $class, array $args, array $attributes): string
    {
        $html = '';
        foreach (['class' => trim($class.' '.($args['class'] ?? ''))] + $attributes as $attribute => $value) {
            $html .= " $attribute=\"".self::encode((string)$value).'"';
        }

        return "<$name$html>$content</$name>";
    }

    /** «[» тоже: прежнюю разметку [sx]w=…[/sx] ядро ищет в готовом HTML. */
    private static function encode(string $text): string
    {
        return str_replace('[', '&#91;', Html::encode($text));
    }
}
