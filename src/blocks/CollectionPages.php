<?php

namespace skeeks\cms\shop\blocks;

use skeeks\cms\shop\models\ShopCollection;

/** Своя страница коллекции: CollectionController::actionView(). */
final class CollectionPages extends RecordPages
{
    protected function code(): string
    {
        return 'collection';
    }

    protected function model(): string
    {
        return ShopCollection::class;
    }

    protected function words(): array
    {
        return ['коллекция', 'Коллекция', 'страницу коллекции', 'Коллекции', 'Коллекций'];
    }

    public function imageColumn(): string
    {
        return 'cms_image_id';
    }
}
