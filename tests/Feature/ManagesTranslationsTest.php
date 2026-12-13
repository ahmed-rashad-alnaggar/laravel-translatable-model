<?php

namespace Tests\Feature;

use Alnaggar\Laravel\TranslatableModel\FallbackStrategies\NoFallbackStrategy;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Fixtures\Post;
use Tests\TestCase;

final class ManagesTranslationsTest extends TestCase
{
    public function test_writes_are_visible_before_save_and_persist_only_on_save(): void
    {
        $post = Post::create(['slug' => 'post', 'title' => 'Hello'])->fresh();
        $post->setTranslations('title', ['fr' => 'Bonjour', 'ar' => 'مرحبا']);
        $post['title'] = 'Hi';

        $this->assertSame('Hi', $post->title);
        $this->assertSame(['ar' => 'مرحبا', 'fr' => 'Bonjour'], $post->getTranslations('title', ['ar', 'fr']));
        $this->assertDatabaseCount('model_translations', 1);
        $this->assertSame('Hello', $post->fresh()->title);

        $post->save();

        $this->assertDatabaseHas('posts', ['slug' => 'post', 'title' => null]);
        $this->assertSame(['ar' => 'مرحبا', 'en' => 'Hi', 'fr' => 'Bonjour'], $post->fresh()->getTranslations('title'));
    }

    public function test_saving_an_unloaded_locale_preserves_its_other_keys_on_the_same_instance(): void
    {
        $post = Post::create(['title' => 'First', 'body' => 'Text'])->fresh();

        $post->setTranslation('title', 'Second')->save();

        $this->assertSame('Text', $post->body);
        $this->assertSame('Second', $post->title);
    }

    public function test_null_removes_one_locale_while_empty_and_zero_strings_are_present(): void
    {
        $post = Post::create(['title' => 'Hello'])->fresh();

        $post->setTranslations('title', ['en' => null, 'fr' => '', 'de' => '0'])->save();

        $this->assertFalse($post->hasTranslation('title'));
        $this->assertTrue($post->hasTranslation('title', 'fr'));
        $this->assertSame(['de' => '0', 'fr' => ''], $post->fresh()->getTranslations('title'));
    }

    public function test_removing_a_key_and_a_locale_keeps_other_translations(): void
    {
        $post = Post::create(['title' => 'Title', 'body' => 'Body']);
        $post->setTranslation('title', 'Titre', 'fr')->setTranslation('body', 'Texte', 'fr')->save();

        $post->removeTranslationsForKeys(['title', 'slug'])->removeTranslationsForLocales('fr')->save();

        $this->assertSame(['en' => ['body' => 'Body']], $post->fresh()->loadAllTranslations()->getTranslationsState()->all());
    }

    public function test_untranslatable_columns_ignore_explicit_translation_operations(): void
    {
        $post = new Post(['slug' => 'slug']);

        $post->rememberDynamicTranslatable('slug')->setTranslation('slug', 'other')->removeTranslation('slug');

        $this->assertNull($post->getTranslation('slug'));
        $this->assertNull($post->getTranslations('slug'));
        $this->assertFalse($post->getTranslationsState()->hasPendingChanges());
        $this->assertSame('slug', $post->slug);
    }

    public function test_explicit_access_to_an_unselected_column_is_rejected(): void
    {
        Post::create(['title' => 'Title']);
        $post = Post::select('id')->firstOrFail();
        $this->assertSame(['id' => $post->id], $post->toArray());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('[title]');
        $post->getTranslation('title');
    }

    public function test_missing_locales_are_cached_and_loading_all_prevents_further_queries(): void
    {
        $post = Post::create(['title' => 'Title'])->fresh();
        DB::enableQueryLog();

        $post->loadTranslations('fr')->loadTranslations('fr');
        $this->assertNull($post->getTranslation('title', 'fr', NoFallbackStrategy::class));
        $post->loadAllTranslations()->loadAllTranslations();

        $this->assertSame('Title', $post['title']);
        $this->assertFalse($post->hasTranslation('title', 'es'));
        $this->assertCount(2, DB::getQueryLog());
    }
}
