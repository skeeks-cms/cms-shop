<?php

namespace skeeks\cms\shop\blocks;

use skeeks\cms\models\CmsSavedFilter;
use skeeks\cms\models\CmsTree;
use skeeks\cms\shop\models\ShopBrand;
use skeeks\siteblocks\source\Files;
use skeeks\siteblocks\source\SourceContext;
use skeeks\siteblocks\template\Type;
use yii\helpers\Json;
use yii\helpers\Url;

/**
 * Ссылки «бренд + раздел» на своей странице бренда: item.sections. Адреса, названия, порядок и состав — те же, что выводит вид темы, но читаются разом.
 *
 * Адрес такой ссылки — сохранённый фильтр ядра. Нет его — он создаётся при первом показе посетителю, как и на штатной странице.
 */
final class BrandSections
{
    public static function type(): Type
    {
        return Type::list(Type::object('brand_section', [
            'id' => Type::int()->about('Номер раздела', '15'),
            'code' => Type::string()->about('Код раздела', 'plitka'),
            'name' => Type::string()->about('Название раздела', 'Плитка'),
            'title' => Type::string()->about('Раздел вместе с брендом, для title и alt', 'Плитка Kerama Marazzi'),
            'url' => Type::url()->about('Адрес страницы «раздел + бренд»', '/plitka-kerama-marazzi-f7'),
            'image' => Type::image()->about('Картинка; пусто — её нет'),
        ]))->about('Ссылки на разделы, где есть товары бренда, — страницы «раздел + бренд»: id, code, name, title, url, image. По ним ходят и поисковики');
    }

    /** @param bool $isShown false — просмотр: недостающие фильтры не создаются, ссылка ведёт в сам раздел */
    public static function rows(ShopBrand $brand, SourceContext $context, bool $isShown): array
    {
        $trees = $brand->catalogTrees;
        $filters = $trees ? self::saved($brand, array_map(fn ($tree) => (int)$tree->id, $trees)) : [];
        $files = $context->uses('sections[].image') ? Files::load([...array_map(fn ($filter) => $filter->cms_image_id, array_values($filters)), ...array_map(fn ($tree) => $tree->image_id, $trees)]) : [];

        $rows = [];
        foreach ($trees as $tree) {
            $filter = $filters[(int)$tree->id] ?? ($isShown ? self::create($brand, $tree) : null);
            if ($filter === false) { // без одной ссылки страница полезнее, чем оборванная
                continue;
            }
            $filter?->populateRelation('cmsTree', $tree);
            $filter?->populateRelation('brand', $brand);
            $title = $filter ? (string)$filter->seoName : "{$tree->seoName} {$brand->name}";
            $rows[] = ['id' => (int)$tree->id, 'code' => $tree->code, 'name' => (string)$tree->name, 'title' => $title,
                'url' => $filter ? Url::to(['/cms/saved-filter/view', 'model' => $filter]) : (string)$tree->url,
                'image' => $context->image($files[(int)$filter?->cms_image_id] ?? $files[(int)$tree->image_id] ?? null, $title, (string)$tree->code)];
        }

        return $rows;
    }

    /** @return array<int, CmsSavedFilter> раздел => фильтр: на раздел и бренд он один, это держит ключ таблицы */
    private static function saved(ShopBrand $brand, array $trees): array
    {
        return CmsSavedFilter::find()->cmsSite()->andWhere(['shop_brand_id' => $brand->id, 'cms_tree_id' => $trees])->indexBy('cms_tree_id')->all();
    }

    /** @return CmsSavedFilter|false|null false — не сохранился; null — просмотр черновика: база только для чтения, номера у записи нет */
    private static function create(ShopBrand $brand, CmsTree $tree): CmsSavedFilter|false|null
    {
        try {
            $filter = new CmsSavedFilter();
            $filter->cms_tree_id = $tree->id;
            $filter->shop_brand_id = $brand->id;
            $error = $filter->save() ? '' : Json::encode($filter->errors);
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }
        if ($error !== '') {
            // Тот же фильтр мог только что создать другой посетитель.
            if ($filter = self::saved($brand, [(int)$tree->id])[(int)$tree->id] ?? null) {
                return $filter;
            }
            \Yii::error("Фильтр «бренд {$brand->id} + раздел {$tree->id}» не сохранён: $error", 'skeeks/shop/brand');

            return false;
        }

        return (int)$filter->id ? $filter : null;
    }
}
