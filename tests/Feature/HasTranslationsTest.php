<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Casts\AsCollection;
use Tests\Fixtures\Post;
use Tests\Fixtures\SoftDeletingPost;
use Tests\Fixtures\TrimText;
use Tests\TestCase;

final class HasTranslationsTest extends TestCase
{
    public function test_inbound_casts_normalize_the_translation_before_storage(): void
    {
        $post = (new Post)->mergeCasts(['title' => TrimText::class]);
        $post->title = '  Trimmed  ';
        $post->save();

        $this->assertSame('Trimmed', $post->title);
        $this->assertDatabaseHas('model_translations', ['key' => 'title', 'value' => 'Trimmed']);
    }

    public function test_disabled_interception_allows_native_json_edits_and_class_casts(): void
    {
        $post = (new Post)->disableTranslations()->mergeCasts(['meta' => AsCollection::class]);
        $post['meta->description'] = 'Placeholder';
        $post->save();

        $this->assertSame('Placeholder', $post->meta->get('description'));
        $this->assertDatabaseCount('model_translations', 0);
    }

    public function test_serialization_respects_locale_hidden_attributes_and_raw_placeholders(): void
    {
        $post = (new Post)->disableTranslations();
        $post->title = 'Placeholder';
        $post->enableTranslations()->setTranslation('title', 'Bonjour', 'fr')->save();

        $post = $post->fresh()->setVisible(['title', 'body'])->makeHidden('body');
        $this->assertNull($post->getTranslation('title'));
        $this->assertSame(['title' => 'Placeholder'], $post->toArray());

        app()->setLocale('fr');

        $this->assertSame(['title' => 'Bonjour'], $post->attributesToArray());
        $this->assertSame('Placeholder', $post->getRawOriginal('title'));
    }

    public function test_refresh_reloads_external_changes_and_discards_queued_writes(): void
    {
        $post = Post::create(['title' => 'Old'])->loadAllTranslations();
        $post->fresh()->setTranslation('title', 'Saved')->save();
        $post->title = 'Unsaved';

        $post->refresh();

        $this->assertSame('Saved', $post->title);
        $this->assertFalse($post->getTranslationsState()->hasPendingChanges());
    }

    public function test_discard_changes_reverts_both_ordinary_and_translated_columns(): void
    {
        $post = Post::create(['title' => 'Old', 'slug' => 'original']);
        $post->fill(['title' => 'New', 'slug' => 'changed']);

        $post->discardChanges();

        $this->assertSame('Old', $post->title);
        $this->assertSame('original', $post->slug);
    }

    public function test_save_quietly_keeps_writes_pending_for_the_next_normal_save(): void
    {
        $post = new Post(['title' => 'Title']);
        $post->saveQuietly();

        $this->assertDatabaseCount('model_translations', 0);
        $this->assertTrue($post->getTranslationsState()->hasPendingChanges());

        $post->save();

        $this->assertSame('Title', $post->fresh()->title);
    }

    public function test_delete_removes_only_the_deleted_models_translations(): void
    {
        $first = Post::create(['title' => 'First']);
        $second = Post::create(['title' => 'Second']);

        $first->setTranslation('title', 'Pending')->delete();

        $this->assertDatabaseCount('model_translations', 1);
        $this->assertSame('Second', $second->fresh()->title);
    }

    public function test_soft_delete_preserves_translations_until_force_delete(): void
    {
        $post = SoftDeletingPost::create(['title' => 'Title']);

        $post->delete();
        $post->restore();
        $this->assertSame('Title', $post->fresh()->title);

        $post->forceDelete();
        $this->assertDatabaseCount('model_translations', 0);
    }

    public function test_soft_delete_can_flush_translations_when_configured(): void
    {
        config(['translatable-model.flush_translations_on_soft_delete' => true]);
        $post = SoftDeletingPost::create(['title' => 'Title']);

        $post->delete();

        $this->assertDatabaseCount('model_translations', 0);
        $this->assertSoftDeleted($post);
    }

    public function test_class_cast_reads_follow_locale_changes_without_mutating_the_raw_column(): void
    {
        $post = new Post;
        $post->mergeCasts(['body' => AsCollection::class]);
        $post->body = collect(['Hello']);
        $post->setTranslation('body', '["Salut"]', 'fr')->save();

        $this->assertSame(['Hello'], $post->body->all());
        app()->setLocale('fr');
        $this->assertSame(['Salut'], $post->body->all());

        $post->slug = 'changed';
        $post->save();

        $this->assertDatabaseHas('posts', ['slug' => 'changed', 'body' => null]);
        $this->assertSame('["Hello"]', $post->fresh()->getTranslation('body', 'en'));
    }

    public function test_encrypted_columns_store_ciphertext_and_return_plain_text(): void
    {
        config(['app.key' => str_repeat('a', 32)]);
        $post = (new Post)->mergeCasts(['body' => 'encrypted']);
        $post->body = 'Secret';
        $post->save();

        $this->assertNotSame('Secret', $post->getTranslation('body'));
        $this->assertSame('Secret', $post->fresh()->mergeCasts(['body' => 'encrypted'])->body);
    }
}
