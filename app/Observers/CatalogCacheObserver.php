<?php

namespace App\Observers;

use App\Services\SettingService;
use App\Support\CatalogCache;

class CatalogCacheObserver
{
    public function saved(object $model): void
    {
        $this->invalidate();
    }

    public function deleted(object $model): void
    {
        $this->invalidate();
    }

    public function restored(object $model): void
    {
        $this->invalidate();
    }

    protected function invalidate(): void
    {
        CatalogCache::bump();
        app(SettingService::class)->flushRequestCache();
    }
}
