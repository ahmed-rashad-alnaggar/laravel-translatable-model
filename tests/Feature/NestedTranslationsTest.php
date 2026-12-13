<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\JsonEncodingException;
use JsonException;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\Post;
use Tests\TestCase;

final class NestedTranslationsTest extends TestCase
{
    public function test_nulling_a_column_removes_all_its_translations_in_every_locale(): void
    {
        $post = Post::create(['meta' => ['description' => 'Hi']]);
        $post->setTranslation('meta.description', '"Salut"', 'fr')->save();

        $post->meta = null;
        $post->save();

        $this->assertNull($post->fresh()->meta);
        $this->assertDatabaseCount('model_translations', 0);
    }

    public function test_encrypted_array_columns_preserve_untranslated_siblings(): void
    {
        config(['app.key' => str_repeat('a', 32)]);
        $post = (new Post)->mergeCasts(['meta' => 'encrypted:array']);
        $post->meta = ['description' => 'Hello', 'count' => 2];

        $this->assertSame(['description' => 'Hello', 'count' => 2], $post->meta);
        $this->assertSame(['description' => null, 'count' => 2], $post->disableTranslations()->meta);
    }

    public function test_invalid_json_in_a_single_leaf_cannot_be_queued_as_an_empty_string(): void
    {
        $post = new Post(['meta' => ['description' => 'Hello']]);

        $this->expectException(JsonException::class);
        $post['meta->description'] = NAN;
    }

    #[TestWith(['Hello'])]
    #[TestWith(['true'])]
    #[TestWith([false])]
    #[TestWith([0])]
    #[TestWith([['one', 'two']])]
    public function test_nested_values_keep_their_json_type_and_siblings(mixed $value): void
    {
        $post = Post::create(['meta' => ['description' => $value, 'author' => 'Ana']])->fresh();

        $this->assertSame(json_encode($value), $post->getTranslation('meta.description'));
        $this->assertSame(['description' => $value, 'author' => 'Ana'], $post->meta);
        $this->assertSame(['description' => null, 'author' => 'Ana'], json_decode($post->getRawOriginal('meta'), true));
    }

    public function test_json_selector_changes_only_the_target_locale_and_preserves_ordinary_edits(): void
    {
        $post = Post::create(['meta' => ['description' => 'Hello', 'count' => 1]]);
        app()->setLocale('fr');

        $post['meta->description'] = 'Bonjour';
        $post['meta->count'] = 2;
        $post->save();

        $this->assertSame('Bonjour', $post->fresh()->meta['description']);
        $this->assertSame(2, $post->meta['count']);
        $this->assertSame('"Hello"', $post->getTranslation('meta.description', 'en'));
    }

    public function test_replacing_a_nested_object_extracts_its_translations(): void
    {
        $post = Post::create(['meta' => ['seo' => ['label' => 'Old'], 'description' => 'Intro']]);

        $post['meta->seo'] = ['label' => 'New', 'rank' => 1];
        $post->save();

        $this->assertSame(['label' => 'New', 'rank' => 1], $post->fresh()->meta['seo']);
        $this->assertSame(['label' => null, 'rank' => 1], json_decode($post->getRawOriginal('meta'), true)['seo']);
        $this->assertSame('"Intro"', $post->getTranslation('meta.description'));
    }

    public function test_json_selector_inside_a_translated_array_uses_its_own_structure(): void
    {
        $post = new Post(['meta' => ['description' => ['text' => 'Hi', 'size' => 8]]]);
        $post->mergeCasts(['body' => 'array']);
        $post->body = ['text' => 'Hello', 'size' => 4];
        app()->setLocale('fr');

        $post['body->text'] = 'Bonjour';
        $post['meta->description->text'] = 'Salut';
        $post->save();

        $this->assertSame(['text' => 'Bonjour', 'size' => 4], $post->body);
        $this->assertSame(['text' => 'Salut', 'size' => 8], $post->meta['description']);
        $this->assertSame('{"text":"Hello","size":4}', $post->getTranslation('body', 'en'));
        $this->assertNull($post->getRawOriginal('body'));
    }

    public function test_editing_inside_a_missing_translation_fails(): void
    {
        $post = new Post(['body' => null]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('[body.text]');
        $post['body->text'] = 'Hello';
    }

    public function test_invalid_json_edits_leave_the_original_placeholder_intact(): void
    {
        $post = (new Post)->mergeCasts(['body' => 'array']);
        $post->body = ['text' => 'Hi'];

        try {
            $post['body->text'] = NAN;
            $this->fail('Invalid JSON was accepted.');
        } catch (JsonEncodingException) {
            $this->assertNull($post->getAttributes()['body']);
            $this->assertSame(['text' => 'Hi'], $post->body);
        }
    }

    public function test_nested_class_cast_reads_do_not_leak_into_raw_data_on_save(): void
    {
        $post = (new Post)->mergeCasts(['meta' => AsArrayObject::class]);
        $post->meta = ['description' => 'Visible'];

        $this->assertSame('Visible', $post->meta['description']);
        $post->save();

        $this->assertNull(json_decode($post->getRawOriginal('meta'), true)['description']);
        $this->assertSame('Visible', $post->fresh()->toArray()['meta']['description']);
    }
}
