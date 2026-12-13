<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\Post;
use Tests\TestCase;

final class ModelTranslatableQueryBuilderTest extends TestCase
{
    #[TestWith(['mysql', 'json_unquote('])]
    #[TestWith(['mariadb', 'json_unquote('])]
    #[TestWith(['pgsql', '::jsonb #>>'])]
    #[TestWith(['sqlsrv', 'json_value('])]
    public function test_compiles_nested_comparisons_for_the_connection_driver(string $driver, string $expression): void
    {
        config(['database.connections.preview' => ['driver' => $driver, 'database' => 'preview']]);

        $query = Post::on('preview')->where('meta->description', "Today's news");

        $this->assertStringContainsString($expression, $query->toSql());
        $this->assertSame([Post::class, 'meta.description', 'en', "Today's news"], $query->getBindings());
    }

    public function test_dynamic_where_methods_combine_native_and_translated_columns(): void
    {
        $match = Post::create(['slug' => 'a', 'title' => 'Hello']);
        Post::create(['slug' => 'a', 'title' => 'Other']);
        Post::create(['slug' => 'b', 'title' => 'Hello']);

        $this->assertSame([$match->id], Post::whereSlugAndTitle('a', 'Hello')->pluck('id')->all());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_query_builder_macros_can_filter_translated_attributes(): void
    {
        QueryBuilder::macro('withExactTitle', function (string $title): QueryBuilder {
            return $this->where('title', $title);
        });
        $match = Post::create(['title' => 'Hello']);
        Post::create(['title' => 'Other']);

        $this->assertSame([$match->id], Post::withExactTitle('Hello')->pluck('id')->all());
    }

    public function test_constraints_ordering_and_pluck_reuse_the_same_current_locale_join(): void
    {
        $first = Post::create(['title' => 'Alpha']);
        $second = Post::create(['title' => 'Zulu']);
        $first->setTranslation('title', 'Zoo', 'fr')->save();
        $second->setTranslation('title', 'Art', 'fr')->save();
        Post::create(['title' => 'Art']);
        app()->setLocale('fr');

        $titles = Post::whereIn('title', ['Zoo', 'Art'])->where('title', '!=', 'Other')
            ->orderByDesc('title')->pluck('title', 'id');

        $this->assertSame([$first->id => 'Zoo', $second->id => 'Art'], $titles->all());
    }

    public function test_pluck_can_use_a_different_translated_column_as_its_key(): void
    {
        Post::create(['title' => 'Hello', 'body' => 'Introduction']);

        $this->assertSame(['Hello' => 'Introduction'], Post::pluck('body', 'title')->all());
    }

    public function test_grouped_conditions_keep_their_joins_and_bindings_on_the_outer_query(): void
    {
        $match = Post::create(['slug' => 'a', 'title' => 'Yes', 'body' => 'Text']);
        Post::create(['slug' => 'b', 'title' => 'No', 'body' => 'Other']);

        $ids = Post::where('slug', 'a')
            ->where(static function (Builder $query): void {
                $query->where('title', 'Yes')->orWhereIn('body', ['Other']);
            })
            ->whereNotIn('title', ['Never'])
            ->pluck('id');

        $this->assertSame([$match->id], $ids->all());
    }

    public function test_associative_where_clauses_match_translated_and_ordinary_attributes(): void
    {
        $post = Post::create(['slug' => 'one', 'title' => 'Hello']);

        $this->assertSame($post->id, Post::where(['slug' => 'one', 'title' => 'Hello'])->firstOrFail()->id);
    }

    public function test_nested_selectors_compare_unquoted_json_strings_including_unicode(): void
    {
        $post = Post::create(['meta' => ['description' => 'مرحباً', 'seo' => ['label' => 'Hello']]]);
        Post::create(['meta' => ['description' => 'Other']]);

        $ids = Post::where('meta->description', 'مرحباً')
            ->whereIn('meta->seo->label', ['Hello', 'Hi'])->pluck('id');

        $this->assertSame([$post->id], $ids->all());
    }

    public function test_nested_selector_like_and_order_by_use_decoded_values(): void
    {
        $last = Post::create(['meta' => ['description' => 'News Z']]);
        $first = Post::create(['meta' => ['description' => 'News A']]);

        $this->assertSame([$first->id, $last->id], Post::where('meta->description', 'like', 'News%')
            ->orderBy('meta->description')->pluck('id')->all());
    }

    public function test_model_hydration_excludes_join_columns_and_keeps_original_timestamps(): void
    {
        $post = Post::create(['title' => 'Hello', 'body' => 'Body']);

        $result = Post::where('title', 'Hello')->orderBy('body')->firstOrFail();

        $this->assertSame($post->fresh()->getAttributes(), $result->getAttributes());
        $this->assertSame('Hello', $result->title);
    }

    public function test_explicit_selection_and_qualified_raw_columns_are_respected(): void
    {
        $post = Post::create(['title' => 'Hello']);

        $result = Post::select('posts.id')->where('posts.title', null)->where('title', 'Hello')->firstOrFail();

        $this->assertSame(['id' => $post->id], $result->getAttributes());
    }

    public function test_manual_joins_support_two_locales_for_the_same_key(): void
    {
        $post = Post::create(['title' => 'Hello']);
        $post->setTranslation('title', 'Salut', 'fr')->save();
        $query = Post::query()->toBase();
        $query->joinTranslation('title', 'fr');

        $ids = $query->where($query->getQualifiedTranslationValueColumn('title', 'fr'), 'Salut')
            ->where('title', 'Hello')->pluck('id');

        $this->assertSame([$post->id], $ids->all());
    }

    public function test_ordering_keeps_rows_without_a_translation(): void
    {
        $post = Post::create(['slug' => 'missing']);

        $this->assertSame([$post->id => null], Post::orderBy('title')->pluck('title', 'id')->all());
    }
}
