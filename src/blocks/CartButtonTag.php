<?php

namespace skeeks\cms\shop\blocks;

use skeeks\siteblocks\template\liquid\element\ElementTag;

/** {% cart_button item %} — место кнопки в шаблоне карточки. Сама кнопка — ProductButtons. */
final class CartButtonTag extends ElementTag
{
    public const RECORD = 'product';
    public const TITLE = 'Корзина или ссылка на товар с вариантами';
    public const FIELDS = ['id', 'name', 'url', 'action', 'action_text'];
    public const ARGS = ['class', 'label'];

    public static function tagName(): string
    {
        return 'cart_button';
    }
}
