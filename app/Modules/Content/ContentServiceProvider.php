<?php

namespace App\Modules\Content;

use App\Modules\Content\Console\ExportContentCommand;
use App\Modules\Content\Console\ImportContentCommand;
use App\Modules\Content\Support\CategoryTree;
use App\Modules\Content\Support\ContentAvailability;
use App\Modules\Core\ModuleServiceProvider;

class ContentServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(CategoryTree::class);
        $this->app->scoped(ContentAvailability::class);
    }

    public function boot(): void
    {
        parent::boot();

        if ($this->app->runningInConsole()) {
            $this->commands([ExportContentCommand::class, ImportContentCommand::class]);
        }
    }
}
