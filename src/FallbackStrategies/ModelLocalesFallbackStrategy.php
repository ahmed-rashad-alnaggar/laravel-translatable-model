<?php

namespace Alnaggar\Laravel\TranslatableModel\FallbackStrategies;

use Illuminate\Database\Eloquent\Model;

class ModelLocalesFallbackStrategy extends FallbackStrategy
{
    /**
     * {@inheritDoc}
     */
    protected function fallbackLocales(Model $model, string $key, string $requestedLocale): array
    {
        return $model->loadAllTranslations()->getTranslationsState()->locales();
    }
}
