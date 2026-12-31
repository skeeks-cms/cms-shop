<?php

namespace skeeks\cms\shop\blocks;

use skeeks\cms\shop\models\ShopBrand;

/** Своя страница бренда: BrandController::actionView(). */
final class BrandPages extends RecordPages
{
    protected function code(): string
    {
        return 'brand';
    }

    protected function model(): string
    {
        return ShopBrand::class;
    }

    protected function words(): array
    {
        return ['бренд', 'Бренд', 'страницу бренда', 'Бренда', 'Брендов'];
    }

    public function imageColumn(): string
    {
        return 'logo_image_id';
    }
}
