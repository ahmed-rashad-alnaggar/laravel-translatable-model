<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\AccessorPost;
use Tests\Fixtures\PlainPost;
use Tests\Fixtures\Post;
use Tests\TestCase;

final class EloquentCompatibilityTest extends TestCase
{
    public function test_native_fields_match_plain_eloquent_for_dirty_tracking_and_serialization(): void
    {
        $post = Post::create(['slug' => 'original', 'title' => 'Hello'])->fresh();
        $plain = PlainPost::findOrFail($post->id);

        foreach ([$post, $plain] as $model) {
            $model->slug = 'changed';
            $model['meta->count'] = 3;
            $model->setVisible(['id', 'slug', 'meta', 'created_at']);
        }

        $this->assertSame($plain->getDirty(), $post->getDirty());
        $this->assertEquals($plain->getOriginal(), $post->getOriginal());
        $this->assertSame($plain->toArray(), $post->toArray());

        $post->save();
        $this->assertTrue($post->wasChanged(['slug', 'meta']));
        $this->assertTrue($post->isClean());
        $this->assertSame('Hello', $post->fresh()->title);
    }

    public function test_translation_only_edits_leave_raw_columns_clean_and_commit_on_save(): void
    {
        $post = Post::create(['title' => 'Before'])->fresh();

        $post->title = 'After';

        $this->assertTrue($post->isClean('title'));
        $this->assertTrue($post->getTranslationsState()->hasPendingChanges());
        $this->assertNull($post->getRawOriginal('title'));
        $post->save();
        $this->assertFalse($post->wasChanged('title'));
        $this->assertSame('After', $post->fresh()->title);
    }

    public function test_guarded_translations_are_rejected_before_they_can_enter_the_queue(): void
    {
        $post = (new Post)->fillable(['slug']);
        Model::preventSilentlyDiscardingAttributes();

        try {
            $post->fill(['title' => 'Guarded']);
            $this->fail('Mass assignment accepted a guarded translation.');
        } catch (MassAssignmentException) {
            $this->assertFalse($post->getTranslationsState()->hasPendingChanges());
        } finally {
            Model::preventSilentlyDiscardingAttributes(false);
        }
    }

    public function test_untranslated_class_casts_keep_native_object_identity_and_in_place_mutations(): void
    {
        $post = (new Post)->mergeCasts(['slug' => AsCollection::class]);
        $post->slug = ['one'];
        $values = $post->slug;
        $values->push('two');

        $post->save();

        $this->assertSame($values, $post->slug);
        $this->assertSame(['one', 'two'], $post->fresh()->mergeCasts(['slug' => AsCollection::class])->slug->all());
    }

    public function test_cached_accessors_and_appended_values_follow_locale_and_do_not_write_back(): void
    {
        $post = AccessorPost::create(['title' => '  Hello  ', 'slug' => 'post']);
        $post->setTranslation('title', 'Bonjour', 'fr')->save();
        $post = $post->fresh()->append('summary');
        $this->assertSame('Hello', $post->getTranslation('title'));
        $this->assertSame('HELLO', $post->title);

        app()->setLocale('fr');

        $this->assertSame('BONJOUR', $post->title);
        $this->assertSame('post - BONJOUR', $post->toArray()['summary']);
        $post->save();
        $this->assertDatabaseHas('posts', ['id' => $post->id, 'title' => null]);
    }

    public function test_a_clone_has_an_independent_queue_and_saves_under_its_own_id(): void
    {
        $original = new Post(['title' => 'Original']);
        $original->setRelation('siblings', $original->newCollection());
        $copy = clone $original;
        $copy->title = 'Copy';

        $this->assertFalse($copy->relationLoaded('siblings'));
        $this->assertTrue($original->relationLoaded('siblings'));
        $this->assertSame('Original', $original->title);
        $copy->save();
        $original->save();

        $this->assertSame('Copy', $copy->fresh()->title);
        $this->assertSame('Original', $original->fresh()->title);
    }

    public function test_replicate_copies_raw_attributes_and_uses_an_independent_translation_state(): void
    {
        $post = Post::create(['slug' => 'same', 'title' => 'Original']);

        $copy = $post->replicate();

        $this->assertNull($copy->getKey());
        $this->assertSame('same', $copy->slug);
        $this->assertNull($copy->getTranslation('title'));
        $copy->title = 'Copy';
        $copy->save();
        $this->assertSame('Original', $post->fresh()->title);
        $this->assertSame('Copy', $copy->fresh()->title);
    }

    public function test_refresh_preserves_pending_translations_on_an_unsaved_model(): void
    {
        $post = new Post(['title' => 'Draft']);

        $this->assertSame($post, $post->refresh());
        $this->assertSame($post, $post->refreshForUpdate());
        $this->assertSame('Draft', $post->title);
        $this->assertTrue($post->getTranslationsState()->hasPendingChanges());
    }

    public function test_refresh_for_update_reloads_cached_translations(): void
    {
        $post = Post::create(['title' => 'Old'])->loadAllTranslations();
        $post->fresh()->setTranslation('title', 'New')->save();

        $post->title = 'Unsaved';

        $this->assertSame($post, $post->refreshForUpdate());
        $this->assertSame('New', $post->title);
        $this->assertFalse($post->getTranslationsState()->hasPendingChanges());
    }

    public function test_json_assignment_can_add_a_missing_literal_leaf_without_creating_other_leaves(): void
    {
        $post = new Post(['meta' => ['count' => 1]]);

        $post['meta->description'] = 'Description';
        $post->save();

        $this->assertSame('Description', $post->fresh()->meta['description']);
        $this->assertSame(['count' => 1, 'description' => null], json_decode($post->getRawOriginal('meta'), true));
    }

    public function test_declaration_lookup_includes_absent_literal_paths_without_writing_them(): void
    {
        $post = new Post(['meta' => ['count' => 1]]);

        $this->assertSame(['description', 'seo.label'], $post->resolveNestedConcreteTranslatableAttributes('meta'));
        $this->assertSame(['count' => 1], $post->meta);
    }

    public function test_json_edits_cannot_overwrite_a_column_missing_from_a_partial_select(): void
    {
        Post::create(['meta' => ['count' => 2]]);
        $post = Post::select('id')->firstOrFail();

        $this->expectException(\InvalidArgumentException::class);
        $post['meta->description'] = 'New';
    }

    public function test_relationship_filters_eager_loading_and_counts_keep_their_constraints(): void
    {
        $post = Post::create(['slug' => 'group', 'title' => 'One']);
        Post::create(['slug' => 'group', 'title' => 'Two']);
        Post::create(['slug' => 'other', 'title' => 'Three']);

        $result = Post::with('siblings')->withCount('siblings')
            ->whereHas('siblings', static fn (Builder $query): Builder => $query->where('title', 'Two'))
            ->whereKey($post->id)->firstOrFail();

        $this->assertTrue($result->relationLoaded('siblings'));
        $this->assertSame(2, $result->siblings_count);
        $this->assertEqualsCanonicalizing(['One', 'Two'], $result->siblings->pluck('title')->all());
    }

    public function test_native_queries_and_aggregates_do_not_load_translations(): void
    {
        $post = Post::create(['slug' => 'known', 'title' => 'Title']);
        DB::enableQueryLog();

        $this->assertSame(1, Post::where('slug', 'known')->count());
        $this->assertSame($post->id, Post::max('id'));
        $this->assertSame(['known'], Post::orderBy('id')->pluck('slug')->all());
        $this->assertTrue((new Post)->resolveRouteBinding('known', 'slug')->is($post));
        $this->assertCount(4, DB::getQueryLog());
    }

    public function test_translation_joins_do_not_make_native_timestamp_filters_ambiguous(): void
    {
        $post = Post::create(['title' => 'Match']);

        $result = Post::where('created_at', '>=', $post->created_at)
            ->where('title', 'Match')->orderBy('updated_at')->firstOrFail();

        $this->assertTrue($result->is($post));
    }

    public function test_translation_filters_and_default_selection_respect_the_model_table_alias(): void
    {
        $post = Post::create(['title' => 'Match']);

        $result = Post::from('posts as p')->where('p.id', $post->id)->where('title', 'Match')->firstOrFail();

        $this->assertSame($post->fresh()->getAttributes(), $result->getAttributes());
    }

    public function test_pagination_and_cursor_return_only_model_columns_after_translation_joins(): void
    {
        Post::create(['title' => 'A']);
        Post::create(['title' => 'B']);

        $query = Post::whereIn('title', ['A', 'B'])->orderByDesc('title');
        $page = (clone $query)->paginate(1, ['*'], 'page', 2);

        $this->assertSame(2, $page->total());
        $this->assertSame('A', $page->first()->title);
        $this->assertSame('B', $query->cursor()->first()->title);
        $this->assertArrayNotHasKey('translatable_type', $page->first()->getAttributes());
    }
}
