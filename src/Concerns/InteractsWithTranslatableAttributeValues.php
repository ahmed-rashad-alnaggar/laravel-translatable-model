<?php

namespace Alnaggar\Laravel\TranslatableModel\Concerns;

use Alnaggar\Laravel\TranslatableModel\FallbackStrategies\FallbackStrategy;
use Illuminate\Support\Arr;

trait InteractsWithTranslatableAttributeValues
{
    /**
     * Retrieve the **raw translation value** of a translatable column for the given locale.
     * If no translation resolves, whether directly or via the fallback strategy,
     * fall back to its raw placeholder value.
     *
     * @param string $key
     * @param string $locale
     * @param \Alnaggar\Laravel\TranslatableModel\FallbackStrategies\FallbackStrategy $fallbackStrategy
     * @return string|null
     */
    protected function getTranslatableColumnValue(string $key, string $locale, FallbackStrategy $fallbackStrategy): ?string
    {
        return $this->getTranslationWithResolvedKey($key, $locale, $fallbackStrategy) ?? $this->getAttributeFromArray($key);
    }

    /**
     * Retrieve the **raw value** of a column with its nested translatables' translations merged in.
     * If no translation resolves for one of its leaves, whether directly or via
     * the fallback strategy, fall back to that leaf's raw placeholder value.
     *
     * @param string $key
     * @param string $locale
     * @param \Alnaggar\Laravel\TranslatableModel\FallbackStrategies\FallbackStrategy $fallbackStrategy
     * @return string|null
     */
    protected function getColumnNestingTranslatablesValue(string $key, string $locale, FallbackStrategy $fallbackStrategy): ?string
    {
        if (is_null($this->getAttributeFromArray($key))) {
            return null;
        }

        $attribute = $this->getArrayAttributeByKey($key);

        foreach ($this->nestedTranslationPaths($key, $attribute) as $translationKey => $path) {
            $translation = $this->getTranslationWithResolvedKey($translationKey, $locale, $fallbackStrategy);

            if (! is_null($translation)) {
                Arr::set($attribute, $path, $this->decodeNestedTranslation($translation));
            }
        }

        return $this->castColumnNestingTranslatablesArrayValue($key, $attribute);
    }

    /**
     * Set or add translation for a translatable column.
     *
     * @param string $key
     * @param mixed $value
     * @param string $locale
     * @return mixed
     * @internal
     */
    protected function setTranslatableColumn(string $key, mixed $value, string $locale): mixed
    {
        $placeholder = $this->getAttributeFromArray($key);

        // Run the value through Eloquent's normal set pipeline first (casts/
        // mutators), so the translation stored is the same normalized, storable
        // form a native column would hold - e.g. a Stringable or custom cast
        // object resolved to its plain value - then restore the raw attribute
        // to its previous placeholder.
        $returnValue = parent::setAttribute($key, $value);

        unset($this->classCastCache[$key], $this->attributeCastCache[$key]);
        $this->setTranslationWithResolvedKey($key, $this->getAttributeFromArray($key), $locale);

        $this->attributes[$key] = $placeholder;

        return $returnValue;
    }

    /**
     * Set a nesting column while handling its nested translatable attributes.
     *
     * @param string $key
     * @param mixed $value
     * @param string $locale
     * @return mixed
     * @internal
     */
    protected function setColumnNestingTranslatables(string $key, mixed $value, string $locale): mixed
    {
        return $this->updateNestedTranslations($key, $locale, function () use ($key, $value): mixed {
            return parent::setAttribute($key, $value);
        });
    }

    /**
     * Set a json attribute nested within a translatable attribute.
     *
     * @param string $key
     * @param mixed $value
     * @param string $locale
     * @return static
     * @internal
     * 
     * @throws \LogicException
     */
    protected function fillJsonAttributeNestedWithinTranslatableAttribute(string $key, mixed $value, string $locale): static
    {
        $wildcardKey = $this->normalizeConcreteKeyToLookupWildcardPattern($key);

        $translatable =
            Arr::first(
                array_keys($this->getCachedTranslatablesMap()['literals']),
                static fn (string $translatable): bool => str_starts_with($key, "{$translatable}.")
            )
            ?? Arr::first(
                array_keys($this->getCachedTranslatablesMap()['wildcards']),
                static fn (string $translatable): bool => str_starts_with($wildcardKey, "{$translatable}.")
            );

        $keySegments = explode('.', $key);
        $translatableSegmentsCount = count(explode('.', $translatable));
        $concreteTranslatable = implode('.', array_slice($keySegments, 0, $translatableSegmentsCount));

        $translationKey = $this->resolveTranslationKey($concreteTranslatable);
        $translation = $this->getTranslationWithResolvedKey($translationKey, $locale, $this->getDefaultTranslationsFallbackStrategy());

        if (is_null($translation)) {
            throw new \LogicException("Unable to set the json attribute [{$key}]: its enclosing translatable attribute [{$concreteTranslatable}] has no translation for the locale [{$locale}].");
        }

        $path = implode('.', array_slice($keySegments, $translatableSegmentsCount));

        if (! str_contains($concreteTranslatable, '.')) {
            // Apply the edit to the translated structure instead of the placeholder.
            $placeholder = $this->getAttributeFromArray($concreteTranslatable);

            $this->attributes[$concreteTranslatable] = $translation;

            try {
                $translation = $this->castColumnNestingTranslatablesArrayValue(
                    $concreteTranslatable,
                    $this->getArrayAttributeWithValue($path, $concreteTranslatable, $value)
                );
            } finally {
                $this->attributes[$concreteTranslatable] = $placeholder;
            }
        } else {
            $translation = $this->decodeNestedTranslation($translation);

            Arr::set($translation, $path, $value);

            $translation = $this->encodeNestedTranslation($translation);
        }

        $this->setTranslationWithResolvedKey($translationKey, $translation, $locale);

        return $this;
    }

    /**
     * Set or add translation for a **concrete translatable json attribute**.
     *
     * @param string $key
     * @param mixed $value
     * @param string $locale
     * @return static
     * @internal
     */
    protected function fillTranslatableJsonAttribute(string $key, mixed $value, string $locale): static
    {
        $translation = $this->encodeNestedTranslation($value);
        [$column, $path] = explode('.', $key, 2);

        if (
            isset($this->getCachedTranslatablesMap()['literals'][$key])
            && array_key_exists($column, $this->attributes)
            && ! Arr::has($this->getArrayAttributeByKey($column), $path)
        ) {
            parent::fillJsonAttribute(str_replace('.', '->', $key), null);
        }

        $this->setTranslationWithResolvedKey($this->resolveTranslationKey($key), $translation, $locale);

        return $this;
    }

    /**
     * Set a nesting json attribute while handling its nested translatable attributes.
     *
     * @param string $key
     * @param mixed $value
     * @param string $locale
     * @return static
     * @internal
     */
    protected function fillJsonAttributeNestingTranslatables(string $key, mixed $value, string $locale): static
    {
        return $this->updateNestedTranslations($key, $locale, function () use ($key, $value): static {
            [$column, $path] = explode('.', $key, 2);
            $this->attributes[$column] = $this->castColumnNestingTranslatablesArrayValue(
                $column,
                $this->getArrayAttributeWithValue($path, $column, $value)
            );

            return $this;
        });
    }

    /**
     * Extract translations after casting the new payload. Resolve every identity
     * before changing the queue so a malformed item cannot leave a partial write.
     */
    protected function updateNestedTranslations(string $key, string $locale, callable $write): mixed
    {
        $column = explode('.', $key, 2)[0];
        $originalAttributes = $this->attributes;
        $original = $this->getArrayAttributeByKey($column);
        $oldPaths = $this->nestedTranslationPaths($key, $original);
        $translations = [];

        try {
            $result = $write();
            unset($this->classCastCache[$column], $this->attributeCastCache[$column]);

            $updated = $this->getArrayAttributeByKey($column);
            $newPaths = $this->nestedTranslationPaths($key, $updated);

            foreach ($newPaths as $translationKey => $path) {
                $translations[$translationKey] = $this->encodeNestedTranslation(Arr::get($updated, $path));

                // Carry placeholders with their identities when items move.
                $placeholder = isset($oldPaths[$translationKey])
                    ? Arr::get($original, $oldPaths[$translationKey])
                    : null;

                Arr::set($updated, $path, $placeholder);
            }

            if (isset($this->attributes[$column])) {
                $this->attributes[$column] = $this->castColumnNestingTranslatablesArrayValue($column, $updated);
            }
        } catch (\Throwable $exception) {
            $this->attributes = $originalAttributes;

            throw $exception;
        }

        foreach ($translations as $translationKey => $translation) {
            $this->setTranslationWithResolvedKey($translationKey, $translation, $locale);
        }

        $this->removeTranslationsWithResolvedKeys(array_keys(array_diff_key($oldPaths, $newPaths)));

        return $result;
    }

    /**
     * @return array<string, string> Paths within the column indexed by storage key.
     */
    protected function nestedTranslationPaths(string $key, array $attribute): array
    {
        $paths = [];
        $literals = $this->getCachedTranslatablesMap()['literals'];

        foreach ($this->resolveNestedConcreteTranslatableAttributes($key) as $relativePath) {
            $path = "{$key}.{$relativePath}";
            $columnPath = explode('.', $path, 2)[1];

            if (! Arr::has($attribute, $columnPath)) {
                continue;
            }

            if (isset($literals[$path])) {
                $paths[$path] = $columnPath;

                continue;
            }

            $translationKey = $this->resolveTranslationKey($path, keyVerifiedExistenceAgainstModelData: true, attribute: $attribute);

            if (isset($paths[$translationKey])) {
                throw new \LogicException("Duplicate wildcard identity for translatable attribute [{$path}].");
            }

            $paths[$translationKey] = $columnPath;
        }

        return $paths;
    }

    /**
     * Cast the array value of a column nesting translatable attributes back into its storable form.
     *
     * @param string $key
     * @param array $value
     * @return string
     * @internal
     */
    protected function castColumnNestingTranslatablesArrayValue(string $key, array $value): string
    {
        $value = $this->castAttributeAsJson($key, $value);

        $value = $this->isEncryptedCastable($key)
            ? $this->castAttributeAsEncryptedString($key, $value)
            : $value;

        if ($this->isClassCastable($key)) {
            unset($this->classCastCache[$key]);
        }

        return $value;
    }

    /**
     * Encode a nested translatable attribute value for database - JSON-encoded so the round-trip
     * through `decodeNestedTranslation()` is exact for any type; `null` passes through
     * unencoded since it's the removal signal `setTranslationWithResolvedKey()` checks for.
     *
     * @param mixed $value
     * @return string|null
     */
    protected function encodeNestedTranslation(mixed $value): ?string
    {
        return is_null($value) ? null : json_encode($value, JSON_THROW_ON_ERROR);
    }

    /**
     * Decode a nested translatable attribute value read back from database.
     *
     * @param string $value
     * @return mixed
     */
    protected function decodeNestedTranslation(string $value): mixed
    {
        $decoded = json_decode($value, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
    }
}
