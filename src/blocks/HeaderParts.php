<?php

namespace skeeks\cms\shop\blocks;

use skeeks\cms\shop\assets\HeaderPartsAsset;
use skeeks\cms\shop\models\ShopOrder;
use skeeks\cms\shop\widgets\ShopGlobalWidget;
use skeeks\siteblocks\page\PartSource;
use skeeks\siteblocks\source\SourceContext;
use skeeks\siteblocks\template\liquid\element\PartTag;
use yii\db\Expression;
use yii\db\Query;
use yii\helpers\Html;
use yii\helpers\Url;
use yii\web\View;

/**
 * Корзина, избранное и сравнение в своей шапке и подвале: {% part "cart", total: true %}, {% part "favorites" %}, {% part "compare" %}.
 *
 * Ссылка со значком, подписью и числом. Вида нет: его задаёт шаблон по постоянным классам sx-part-cart, __icon, __label, __count, __total и состоянию
 * is-filled. Числа ставит сервер при каждом показе, дальше их меняет HeaderParts.js — один на все копии. Покупателя, корзину и сеанс показ не создаёт.
 */
final class HeaderParts implements PartSource
{
    private const ICONS = [
        'cart'      => '<path d="M3 4h2l2.4 11.2a1.5 1.5 0 0 0 1.5 1.2h8.4a1.5 1.5 0 0 0 1.5-1.2L20.5 8H6"/><circle cx="9.5" cy="20" r="1.2"/><circle cx="17" cy="20" r="1.2"/>',
        'favorites' => ProductButtons::HEART,
        'compare'   => ProductButtons::SCALES,
    ];
    private const URLS = ['cart' => '/shop/cart', 'favorites' => '/shop/favorite', 'compare' => '/shop/compare'];
    private const LABELS = [
        'ru' => ['cart' => 'Корзина', 'favorites' => 'Избранное', 'compare' => 'Сравнение'],
        'en' => ['cart' => 'Cart', 'favorites' => 'Favorites', 'compare' => 'Comparison'],
    ];

    public static function parts(): array
    {
        $sample = '<a href="#">x</a>';
        $args = ['class' => null, 'label' => PartTag::TEXT];

        return [
            'cart'      => ['about' => 'Ссылка на корзину с числом товаров; total: true — и с суммой. Числа ставит сайт, скрипт для них писать не нужно', 'args' => $args + ['total' => PartTag::FLAG], 'sample' => $sample],
            'favorites' => ['about' => 'Ссылка на избранное с числом товаров', 'args' => $args, 'sample' => $sample],
            'compare'   => ['about' => 'Ссылка на сравнение с числом товаров', 'args' => $args, 'sample' => $sample],
        ];
    }

    public function problem(string $name, array $args, SourceContext $context): ?string
    {
        if (!isset(\Yii::$app->skeeks->site->shopSite)) {
            return 'на этом сайте нет магазина';
        }
        $settings = \Yii::$app->skeeks->site->shopSite;
        if ($name === 'cart' && !$settings->is_show_cart) {
            return 'в настройках магазина корзина выключена';
        }

        return null;
    }

    public function html(string $name, array $args, SourceContext $context, bool $isPreview): string
    {
        $problem = $this->problem($name, $args, $context);
        if ($problem !== null) {
            $context->notice("part.$name", "Часть «{$name}» ничего не выводит: $problem");

            return '';
        }
        $isTotal = !empty($args['total']) && \Yii::$app->skeeks->site->shopSite->is_show_prices;
        $view = \Yii::$app->get('view', false);
        [$count, $total] = $isPreview ? [0, ''] : self::once($view, $name, $isTotal);
        $label = ($args['label'] ?? '') !== '' ? $args['label'] : (self::LABELS[strtolower(substr((string)\Yii::$app->language, 0, 2))] ?? self::LABELS['en'])[$name];
        $class = "sx-part-$name";
        $isPreview || !$view instanceof View || self::register($view);

        return "<a class=\"$class".($count ? ' is-filled' : '').(($args['class'] ?? '') === '' ? '' : ' '.self::encode($args['class'])).'" href="'.self::encode(Url::to([self::URLS[$name]])).'" aria-label="'.self::encode(self::name($label, $count, $total))
            .'" data-pjax="0"'.($isPreview ? '' : " data-sx-part=\"$name\" data-label=\"".self::encode($label).'"').'>'
            ."<svg class=\"{$class}__icon\" aria-hidden=\"true\" viewBox=\"0 0 24 24\" width=\"24\" height=\"24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\">".self::ICONS[$name].'</svg>'
            ."<span class=\"{$class}__label\">".self::encode($label).'</span>'
            ."<span class=\"{$class}__count\"".($count ? '' : ' hidden').">$count</span>"
            .($isTotal ? "<span class=\"{$class}__total\"".($total === '' ? ' hidden' : '').'>'.self::encode($total).'</span>' : '').'</a>';
    }

    /** Имя ссылки для чтения с экрана: «Корзина: 3, 12 900 ₽». То же собирает скрипт. */
    private static function name(string $label, int $count, string $total): string
    {
        return $label.($count ? ": $count" : '').($total === '' ? '' : ", $total");
    }

    /** Часть стоит и в шапке, и в панели: числа читаются раз на страницу. */
    private static function once($view, string $name, bool $isTotal): array
    {
        if (!$view instanceof View) {
            return self::numbers($name, $isTotal);
        }

        return $view->params[self::class.':'.$name][(int)$isTotal] ??= self::numbers($name, $isTotal);
    }

    /**
     * Те же числа, что в штатной шапке этого посетителя. Нет покупателя или корзины — нули, и заводить их ради нуля нельзя.
     *
     * @return array{0: int, 1: string} сколько и на какую сумму
     */
    private static function numbers(string $name, bool $isTotal): array
    {
        $user = \Yii::$app->shop->findShopUser();
        if (!$user) {
            return [0, ''];
        }
        if ($name !== 'cart') {
            return [self::marks($user)[$name], ''];
        }
        // Заказ-черновик shopOrder завёл бы сам.
        $order = $user->shop_order_id ? $user->shopOrder : null;
        if (!$order instanceof ShopOrder) {
            return [0, ''];
        }
        $quantity = (float)$order->quantity;
        $money = $isTotal && $quantity ? $order->calcMoney : null;

        // Полметра ткани — тоже товар: ноль рядом с непустой корзиной неверен.
        return [$quantity > 0 ? max(1, (int)$quantity) : 0, $money && (float)$money->amount > 0 ? html_entity_decode(strip_tags((string)$money), ENT_QUOTES | ENT_HTML5, 'UTF-8') : ''];
    }

    /** Избранное и сравнение в шапке стоят рядом: оба числа — одним запросом. @return array{favorites: int, compare: int} */
    private static function marks($user): array
    {
        $view = \Yii::$app->get('view', false);
        $key = self::class.':marks:'.$user->id;
        if ($view instanceof View && isset($view->params[$key])) {
            return $view->params[$key];
        }
        $row = (new Query)->select(['favorites' => $user->getShopFavoriteProducts()->select(new Expression('COUNT(*)')), 'compare' => $user->getCmsCompareElements()->select(new Expression('COUNT(*)'))])->one(\Yii::$app->db);
        $marks = array_map('intval', $row);
        $view instanceof View and $view->params[$key] = $marks;

        return $marks;
    }

    private static function register(View $view): void
    {
        HeaderPartsAsset::register($view);
        if (isset($view->params[self::class])) {
            return;
        }
        $view->params[self::class] = true;
        // В конце страницы: показ шапки ещё могут отменить вместе со всем, что она подключила, а виджет магазина помнит, что уже сработал.
        $view->on(View::EVENT_END_BODY, static function () use ($view) {
            isset($view->assetBundles[HeaderPartsAsset::class]) && ShopGlobalWidget::widget();
        });
    }

    /** «[» тоже: прежнюю разметку [sx]w=…[/sx] ядро ищет в готовом HTML. */
    private static function encode(string $text): string
    {
        return str_replace('[', '&#91;', Html::encode($text));
    }
}
