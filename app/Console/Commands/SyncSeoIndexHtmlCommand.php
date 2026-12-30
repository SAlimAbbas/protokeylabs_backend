<?php

namespace App\Console\Commands;

use App\Services\SeoSettingsService;
use Illuminate\Console\Command;

class SyncSeoIndexHtmlCommand extends Command
{
    protected $signature = 'seo:sync-html {--path= : Optional path to index.html}';

    protected $description = 'Apply saved SEO settings into the static frontend index.html file';

    public function handle(SeoSettingsService $seoSettingsService): int
    {
        $path = $this->option('path');
        $ok = $seoSettingsService->syncIndexHtml(is_string($path) && $path !== '' ? $path : null);

        if ($ok) {
            $this->info('SEO meta tags synced to index.html.');
        } else {
            $this->warn('Skipped SEO HTML sync (index.html not found or not writable).');
        }

        return self::SUCCESS;
    }
}
