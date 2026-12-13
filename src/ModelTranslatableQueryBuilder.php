<?php

namespace Alnaggar\Laravel\TranslatableModel;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Override;

class ModelTranslatableQueryBuilder extends Builder
{
    /**
     * The translatable model being queried.
     *
     * @var \Illuminate\Database\Eloquent\Model&\Alnaggar\Laravel\TranslatableModel\HasTranslations
     */
    protected Model $translatableModel;

    /**
     * Translation joins required by this query, including nested conditions.
     *
     * @var array<string, array{string, string}>
     */
    protected array $translationJoins = [];

    /**
     * Set the translatable model being queried.
     *
     * @param \Illuminate\Database\Eloquent\Model&\Alnaggar\Laravel\TranslatableModel\HasTranslations $model
     * @return static
     */
    public function setTranslatableModel(Model $model)
    {
        $this->translatableModel = $model;

        return $this;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function where($column, $operator = null, $value = null, $boolean = 'and')
    {
        $column = $this->resolveQueryColumn($column);

        return parent::where(...([$column] + func_get_args()));
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function whereIn($column, $values, $boolean = 'and', $not = false)
    {
        $column = $this->resolveQueryColumn($column);

        return parent::whereIn($column, $values, $boolean, $not);
    }

    /**
     * Laravel only copies the conditions and their bindings from a nested query.
     */
    #[Override]
    public function addNestedWhereQuery(mixed $query, mixed $boolean = 'and'): static
    {
        if ($query instanceof self && $query->wheres) {
            foreach ($query->translationJoins as [$key, $locale]) {
                $this->joinTranslation($key, $locale);
            }
        }

        return parent::addNestedWhereQuery($query, $boolean);
    }

    /**
     * Prevent translation columns and timestamps from overwriting model attributes.
     */
    #[Override]
    public function toSql(): string
    {
        if (! $this->translationJoins || ($this->columns !== null && $this->columns !== ['*'])) {
            return parent::toSql();
        }

        $columns = $this->columns;
        $this->columns = [$this->modelTableReference().'.*'];

        try {
            return parent::toSql();
        } finally {
            $this->columns = $columns;
        }
    }

    /**
     * Resolve the table reference used by the outer query, including from() aliases.
     */
    protected function modelTableReference(): string
    {
        if (is_string($this->from) && preg_match('/\s+as\s+(\S+)$/i', $this->from, $matches)) {
            return $matches[1];
        }

        return $this->translatableModel->getTable();
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function orderBy($column, $direction = 'asc')
    {
        $column = $this->resolveQueryColumn($column);

        return parent::orderBy($column, $direction);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function pluck($column, $key = null)
    {
        return parent::pluck(
            $this->resolvePluckColumn($column),
            $this->resolvePluckColumn($key)
        );
    }

    /**
     * Resolve a query column, joining its translation — for the current app locale —
     * when it is a literal translatable attribute.
     *
     * @param mixed $column
     * @return mixed
     */
    protected function resolveQueryColumn(mixed $column): mixed
    {
        if (
            ! is_string($column)
            // Laravel doesn't support querying nested attributes
            // via a dot-notated key (e.g. $model->where('city.name')),
            // so do not handle it either.
            || str_contains($column, '.')
        ) {
            return $column;
        }

        // Laravel supports querying nested attributes
        // via a JSON selector key (e.g. $model->where('city->name')).
        $normalizedKey = str_replace('->', '.', $column);

        if (! $this->isLiteralTranslatableAttribute($normalizedKey)) {
            return $column;
        }

        $this->joinTranslation($normalizedKey);

        $value = $this->getQualifiedTranslationValueColumn($normalizedKey);

        if ($normalizedKey === $column) {
            return $value;
        }

        // Nested values are stored as JSON, including the quotes around strings.
        $wrapped = $this->grammar->wrap($value);

        return match ($this->connection->getDriverName()) {
            'sqlite' => new Expression("json_extract({$wrapped}, '$')"),
            'pgsql' => new Expression("({$wrapped}::jsonb #>> '{}')"),
            'mysql', 'mariadb' => new Expression("json_unquote({$wrapped})"),
            'sqlsrv' => new Expression("json_value({$wrapped}, '$')"),
            default => $value,
        };
    }

    /**
     * Resolve a pluck column, joining its translation — for the current app locale —
     * when it is a translatable **column**.
     *
     * @param mixed $column
     * @return mixed
     */
    protected function resolvePluckColumn(mixed $column): mixed
    {
        if (
            ! is_string($column)
            // Laravel's pluck does not support nested keys.
            || str_contains($column, '.')
            || ! $this->isLiteralTranslatableAttribute($column)
        ) {
            return $column;
        }

        $this->joinTranslation($column);

        return $this->getQualifiedTranslationValueColumn($column)." as {$column}";
    }

    /**
     * Determine whether the given key is a literal translatable attribute.
     *
     * @param string $key
     * @return bool
     */
    protected function isLiteralTranslatableAttribute(string $key): bool
    {
        if (
            $this->translatableModel->hasDynamicTranslatables()
            && blank($this->translatableModel->getKey())
        ) {
            return in_array(
                $key,
                app(ModelTranslationsRepository::class)->getModelKeys($this->translatableModel->getMorphClass())
            );
        }

        return isset($this->translatableModel->getCachedTranslatablesMap()['literals'][$key]);
    }

    /**
     * Left-join the translation record for the given key and locale.
     *
     * @param string $key
     * @param string|null $locale Translation locale; defaults to app locale.
     * @return void
     */
    public function joinTranslation(string $key, ?string $locale = null): void
    {
        $locale = $locale ?? app()->currentLocale();
        $translationsTableAlias = $this->getTranslationsTableAlias($key, $locale);

        if ($this->hasJoinedTranslation($key, $locale)) {
            // Reuse the existing join for repeated constraints on the same key.
            return;
        }

        $modelKey = $this->modelTableReference().'.'.$this->translatableModel->getKeyName();

        if (in_array($this->connection->getDriverName(), ['pgsql', 'sqlite'], true)) {
            $modelKey = new Expression('cast('.$this->grammar->wrap($modelKey).' as text)');
        }

        // Keep common column names like key, value and created_at out of the outer query.
        $translations = $this->connection->table('model_translations')
            ->select(['translatable_id as translation_owner', 'value as translation_value'])
            ->where('translatable_type', $this->translatableModel->getMorphClass())
            ->where('key', $key)
            ->where('locale', $locale);

        $this->leftJoinSub($translations, $translationsTableAlias, "{$translationsTableAlias}.translation_owner", '=', $modelKey);
        $this->translationJoins[$translationsTableAlias] = [$key, $locale];
    }

    /**
     * Get the fully qualified `value` column for the translation record join for the given key and locale.
     *
     * @param string $key
     * @param string|null $locale Translation locale; defaults to app locale.
     * @return string
     */
    public function getQualifiedTranslationValueColumn(string $key, ?string $locale = null): string
    {
        $locale = $locale ?? app()->currentLocale();

        return $this->getTranslationsTableAlias($key, $locale).'.translation_value';
    }

    /**
     * Determine whether the translation record has already been joined for the given key and locale.
     *
     * @param string $key
     * @param string $locale
     * @return bool
     */
    protected function hasJoinedTranslation(string $key, string $locale): bool
    {
        return isset($this->translationJoins[$this->getTranslationsTableAlias($key, $locale)]);
    }

    /**
     * Get the deterministic table alias used for joining the translation record for the given key and locale.
     *
     * @param string $key
     * @param string $locale
     * @return string
     */
    protected function getTranslationsTableAlias(string $key, string $locale): string
    {
        return 't_'.crc32("{$key}.{$locale}");
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function newQuery()
    {
        return (new static($this->connection, $this->grammar, $this->processor))
            ->setTranslatableModel($this->translatableModel);
    }
}
