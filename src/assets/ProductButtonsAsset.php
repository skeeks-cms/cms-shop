<?php

namespace skeeks\cms\shop\assets;

/** Кнопки товара в блоках сайта (blocks\ProductButtons): корзина, избранное, сравнение, закрытие 18+. */
class ProductButtonsAsset extends Asset
{
    public $css = [
        'classes/product-buttons.css',
    ];
    public $js = [
        'classes/ProductButtons.js',
    ];
    public $depends = [
        ShopAsset::class,
        \yii\web\YiiAsset::class, // подпись запроса (CSRF): без неё избранное и сравнение сервер не примет
    ];
}
