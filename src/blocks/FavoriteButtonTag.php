<?php

namespace skeeks\cms\shop\blocks;

use skeeks\siteblocks\template\liquid\element\ElementTag;

/** {% favorite_button item %} — место кнопки в шаблоне карточки. Сама кнопка — ProductButtons. */
final class FavoriteButtonTag extends ElementTag
{
    public const RECORD = 'product';
    public const TITLE = 'Избранное';
    public const FIELDS = ['id', 'name'];
    public const ARGS = ['class', 'label', 'label_on'];

    public static function tagName(): string
    {
        return 'favorite_button';
    }
}
