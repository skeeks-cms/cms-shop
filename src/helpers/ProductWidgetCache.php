<?php

namespace skeeks\cms\shop\helpers;

use skeeks\cms\cmsWidgets\contentElements\ContentElementsCmsWidget;
use skeeks\cms\components\Cms;
use skeeks\cms\shop\models\ShopCmsContentElement;
use yii\base\Event;
use yii\base\Widget;

/**
 * Товарный блок считается на каждый показ: цена, наличие и отметки карточки зависят от посетителя.
 * Готовый HTML таких блоков из кеша не берётся, что бы ни стояло в шаблоне и в настройках блока.
 */
class ProductWidgetCache
{
    /**
     * Именно перед показом: к этому времени настройки из базы, refresh() и присваивания шаблона уже сделаны.
     */
    public static function register()
    {
        Event::on(ContentElementsCmsWidget::class, Widget::EVENT_BEFORE_RUN, [static::class, 'disable']);
    }

    public static function disable(Event $event)
    {
        $widget = $event->sender;
        if (is_a($widget->contentElementClass, ShopCmsContentElement::class, true)) {
            $widget->enabledRunCache = Cms::BOOL_N;
            $widget->is_cache = false;
            // run() пишет результат в кеш и при выключенном чтении. Срок входит в ключ, поэтому такая запись
            // не совпадает с записями прежних версий и сразу устаревает.
            $widget->runCacheDuration = 1;
            $widget->cache_duration = 1;

            $widget->dataProvider = TopProductsDataProvider::from($widget->dataProvider);
        }
    }
}
