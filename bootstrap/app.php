<?php

use Alnaggar\Laravel\TranslatableModel\TranslatableModelServiceProvider;
use Illuminate\Foundation\Application;

return Application::configure(basePath: dirname(__DIR__))
    ->withProviders([TranslatableModelServiceProvider::class])
    ->withExceptions()
    ->create()
    ->useAppPath(dirname(__DIR__).'/src');
