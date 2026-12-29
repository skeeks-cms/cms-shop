<?php

namespace skeeks\cms\shop\blocks;

use skeeks\siteblocks\template\liquid\element\ElementTag;

/** {% compare_button item %} — место кнопки в шаблоне карточки. Сама кнопка — ProductButtons. */
final class CompareButtonTag extends ElementTag
{
    public const RECORD = 'product';
    public const TITLE = 'Сравнение';
    public const FIELDS = ['id', 'name'];
    public const ARGS = ['class', 'label', 'label_on'];

    public static function tagName(): string
    {
        return 'compare_button';
    }
}
