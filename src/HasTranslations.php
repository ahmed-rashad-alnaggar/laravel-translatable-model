<?php

namespace Alnaggar\Laravel\TranslatableModel;

use Alnaggar\Laravel\TranslatableModel\Concerns;
use Illuminate\Contracts\Database\Eloquent\CastsInboundAttributes;
use Illuminate\Database\Eloquent\Builder;
use Override;

trait HasTranslations
{
    use Concerns\HandlesSoftDeleteTranslations,
        Concerns\HasDefaultFallbackStrategy,
        Concerns\HasTranslationsInterceptionMode,
        Concerns\HasTranslationsState,
        Concerns\InteractsWithTranslatableAttributes,
        Concerns\InteractsWithTranslatableAttributeValues,
        Concerns\ManagesTranslations;

    /**
     * {@inheritDoc}
     */
    #[Override]
    protected function newBaseQueryBuilder()
    {
        if ($this->isTranslationsDisabled()) {
            return parent::newBaseQueryBuilder();
        }

        $connection = $this->getConnection();
        $grammar = $connection->getQueryGrammar();
        $processor = $connection->getPostProcessor();

        return app(ModelTranslatableQueryBuilder::class, compact('connection', 'grammar', 'processor'))
            ->setTranslatableModel($this);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getAttributeValue($key)
    {
        if (
            ! $this->isTranslationsDisabled()
            && $key !== $this->getKeyName()
            // Translations only apply to loaded database columns — a translatable column
            // skipped by a `select()` won't have translations applied.
            && array_key_exists($key, $this->attributes)
        ) {
            if ($this->isTranslatableAttribute($key)) {
                $value = $this->getTranslatableColumnValue($key, app()->currentLocale(), $this->getDefaultTranslationsFallbackStrategy());

                return $this->transformModelValue($key, $value);
            }

            if ($this->isNestingTranslatableAttributes($key)) {
                $value = $this->getColumnNestingTranslatablesValue($key, app()->currentLocale(), $this->getDefaultTranslationsFallbackStrategy());

                return $this->transformModelValue($key, $value);
            }
        }

        return parent::getAttributeValue($key);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    protected function getArrayableAttributes()
    {
        $arrayableAttributes = parent::getArrayableAttributes();

        if ($this->isTranslationsDisabled()) {
            return $arrayableAttributes;
        }

        $locale = app()->currentLocale();
        $fallbackStrategy = $this->getDefaultTranslationsFallbackStrategy();

        foreach (array_keys($arrayableAttributes) as $key) {
            if ($this->isTranslatableAttribute($key)) {
                $arrayableAttributes[$key] = $this->getTranslatableColumnValue($key, $locale, $fallbackStrategy);
            } elseif ($this->isNestingTranslatableAttributes($key)) {
                $arrayableAttributes[$key] = $this->getColumnNestingTranslatablesValue($key, $locale, $fallbackStrategy);
            }
        }

        return $arrayableAttributes;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    protected function mutateAttributeMarkedAttribute(mixed $key, mixed $value): mixed
    {
        if (
            $this->isTranslationsDisabled()
            || (! $this->isTranslatableAttribute($key) && ! $this->isNestingTranslatableAttributes($key))
        ) {
            return parent::mutateAttributeMarkedAttribute($key, $value);
        }

        // Laravel keys the accessor cache by attribute alone, across all locales.
        unset($this->attributeCastCache[$key]);

        try {
            return parent::mutateAttributeMarkedAttribute($key, $value);
        } finally {
            unset($this->attributeCastCache[$key]);
        }
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    protected function getClassCastableAttributeValue($key, $value)
    {
        if (
            $this->isTranslationsDisabled()
            || (! $this->isTranslatableAttribute($key) && ! $this->isNestingTranslatableAttributes($key))
        ) {
            return parent::getClassCastableAttributeValue($key, $value);
        }

        $caster = $this->resolveCasterClass($key);

        // Eloquent merges cached objects back into raw columns on save. A
        // translated object belongs only to the locale of this read.
        return $caster instanceof CastsInboundAttributes
            ? $value
            : $caster->get($this, $key, $value, [
                ...$this->attributes,
                // $value already reflects the resolved translation or the nested merge.
                // Some casts (e.g. AsCollection) ignore it and re-read $attributes[$key]
                // directly, so that slot must hold it too, not just the argument.
                $key => $value
            ]);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function setAttribute($key, $value)
    {
        if (
            $this->isTranslationsDisabled()
            || str_contains($key, '.')
            || str_contains($key, '->')
        ) {
            return parent::setAttribute($key, $value);
        }

        if ($this->isTranslatableAttribute($key)) {
            return $this->setTranslatableColumn($key, $value, app()->currentLocale());
        }

        if ($this->isNestingTranslatableAttributes($key)) {
            return $this->setColumnNestingTranslatables($key, $value, app()->currentLocale());
        }

        return parent::setAttribute($key, $value);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function fillJsonAttribute($key, $value)
    {
        if ($this->isTranslationsDisabled()) {
            return parent::fillJsonAttribute($key, $value);
        }

        $normalizedKey = str_replace('->', '.', $key);

        if ($this->isTranslatableAttribute($normalizedKey)) {
            return $this->fillTranslatableJsonAttribute($normalizedKey, $value, app()->currentLocale());
        }

        if ($this->isNestingTranslatableAttributes($normalizedKey)) {
            return $this->fillJsonAttributeNestingTranslatables($normalizedKey, $value, app()->currentLocale());
        }

        if ($this->isAttributeNestedWithinTranslatableAttribute($normalizedKey)) {
            return $this->fillJsonAttributeNestedWithinTranslatableAttribute($normalizedKey, $value, app()->currentLocale());
        }

        return parent::fillJsonAttribute($key, $value);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function discardChanges()
    {
        $this->getTranslationsState()->clear();

        return parent::discardChanges();
    }

    /**
     * Reset translations after Eloquent reloads the model via refresh() or refreshForUpdate().
     */
    #[Override]
    protected function refreshUsingQuery(Builder $query): static
    {
        $model = parent::refreshUsingQuery($query);

        $this->getTranslationsState()->reset();

        if ($this->hasDynamicTranslatables()) {
            $this->cachedTranslatablesMap = ['literals' => [], 'wildcards' => [], 'nested' => []];
            $this->isCachedTranslatablesMapResolved = false;
        }

        return $model;
    }
}
