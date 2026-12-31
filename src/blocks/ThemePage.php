<?php

namespace skeeks\cms\shop\blocks;

use skeeks\cms\shop\helpers\OwnPages;
use skeeks\siteblocks\BlockError;
use skeeks\siteblocks\page\OpenedPage;
use skeeks\siteblocks\page\PagePart;
use yii\db\ActiveRecord;

/** Открытая страница бренда или коллекции: всё, что рядом с шаблоном, делает помощник темы — тот же, что у штатной страницы. */
final class ThemePage implements OpenedPage
{
    private const THEME_PARTS = ['catalog'];

    private $isShown = false;
    /** @var object|null RecordPage темы магазина */
    private $page;

    public function __construct(private readonly string $source, private readonly ActiveRecord $record) {}

    public function head(bool $isShown): void
    {
        $this->isShown = $isShown;
        \Yii::$app->breadcrumbs->parts = $isShown ? \Yii::$app->breadcrumbs->parts : [];
        if ($isShown) {
            $this->page = OwnPages::themePage($this->source, $this->record);
            $this->page && $this->page->head();
        } elseif ($class = OwnPages::pageClass($this->source)) {
            $class::breadcrumbs($this->record);
        }
    }

    public function themeParts(): array
    {
        return self::THEME_PARTS;
    }

    public function part(PagePart $part): string
    {
        if ($part->name === 'breadcrumbs') {
            return PagePart::breadcrumbs($part->args['class'] ?? '');
        }
        if (!$this->isShown) {
            return '';
        }
        if ($part->name === 'schema') {
            return $this->page ? $this->page->schema() : '';
        }

        return $this->page ? $this->page->catalog() : throw new BlockError('part.catalog', 'Часть «catalog» не вышла: '.(OwnPages::whyNoCatalog($this->source, \Yii::$app->view->theme) ?? 'тема не ответила'));
    }
}
