<?php

namespace skeeks\cms\shop\assets;

/** Числа корзины, избранного и сравнения в своей шапке и подвале (blocks\HeaderParts). Подключается, только когда часть есть на странице. */
class HeaderPartsAsset extends Asset
{
    public $css = [
        'classes/header-parts.css',
    ];
    public $js = [
        'classes/HeaderParts.js',
    ];
    public $depends = [
        ShopAsset::class,
    ];
}
