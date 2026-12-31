<?php

namespace skeeks\cms\shop\blocks;

use skeeks\cms\models\CmsTree;
use skeeks\cms\models\CmsTreeType;
use skeeks\cms\shop\helpers\ListCards;
use skeeks\siteblocks\source\ListPlaces;
use skeeks\siteblocks\source\SourceContext;
use yii\base\Theme;
use yii\db\Expression;

/**
 * Где тема магазина выводит разделы карточками. Источник section — пакета блоков, а страницы подразделов и главная каталога — этой темы:
 * params['siteBlocks']['sectionLists'].
 */
final class SectionLists implements ListPlaces
{
    public function listWarnings(?Theme $theme): array
    {
        return ListCards::warnings(ListCards::SECTION, $theme);
    }

    public function listPages(SourceContext $context, ?CmsTree $section): array
    {
        $pages = [];
        foreach (['sub-catalog' => 'страница подразделов', 'main-catalog' => 'главная страница каталога', 'home' => 'главная: плитки разделов'] as $view => $why) {
            $tree = self::pageOf($view, $context, $section);
            $tree && $pages[] = self::page($why, $tree);
        }

        return $pages;
    }

    /** Действующий раздел, страницу которого выводит этот шаблон темы: первый сверху. Шаблон выбирают так же, как TreeController. */
    public static function pageOf(string $view, SourceContext $context, ?CmsTree $section = null): ?CmsTree
    {
        $query = CmsTree::find()->alias('t')->leftJoin(['type' => CmsTreeType::tableName()], 'type.id = t.tree_type_id')
            ->andWhere(['t.cms_site_id' => (int)$context->site->id, 't.active' => 'Y'])
            ->andWhere(['=', new Expression("COALESCE(NULLIF(t.view_file, ''), NULLIF(type.view_file, ''), type.code)"), $view]);
        if ($section) {
            $query->andWhere(['or', ['t.id' => $section->id], ['like', 't.pids', $section->pids.'/%', false]]);
        }

        return $query->orderBy(['t.level' => SORT_ASC, 't.priority' => SORT_ASC, 't.id' => SORT_ASC])->limit(1)->one();
    }

    /** @return array{why: string, object: string, id: int, name: string, url: string} */
    public static function page(string $why, CmsTree $tree, string $query = ''): array
    {
        return ['why' => $why, 'object' => 'cms_tree', 'id' => (int)$tree->id, 'name' => (string)$tree->name, 'url' => $tree->getUrl(true).$query];
    }
}
