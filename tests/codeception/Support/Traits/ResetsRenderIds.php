<?php

namespace Tests\Support\Traits;

use FluentCart\App\Services\Renderer\RenderHelper;

trait ResetsRenderIds
{
    // A fresh page: ids handed out by earlier renders are forgotten.
    protected static function resetIds(): void
    {
        $used = new \ReflectionProperty(RenderHelper::class, 'usedIds');
        $used->setAccessible(true);
        $used->setValue(null, []);
    }
}
