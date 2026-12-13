<?php

namespace Tests\Feature;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\Post;
use Tests\TestCase;

final class WildcardTranslationsTest extends TestCase
{
    public function test_duplicate_identities_cannot_silently_share_a_translation(): void
    {
        $post = new Post;

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('items.1.name');
        $post->items = [['id' => 1, 'name' => 'First'], ['id' => '1', 'name' => 'Second']];
    }

    public function test_reordering_carries_raw_placeholders_with_their_items(): void
    {
        $post = (new Post)->disableTranslations();
        $post->items = [['id' => 1, 'name' => 'First'], ['id' => 2, 'name' => 'Second']];
        $post->enableTranslations();

        $post->items = [['id' => 2, 'name' => 'Deux'], ['id' => 1, 'name' => 'Un']];
        $post->save();

        $this->assertSame(['Second', 'First'], array_column($post->fresh()->disableTranslations()->items, 'name'));
    }

    public function test_invalid_replacement_does_not_modify_the_payload_or_queue_partial_translations(): void
    {
        $post = Post::create(['items' => [['id' => 1, 'name' => 'Old']]])->fresh();
        $original = $post->getAttributes();

        try {
            $post->items = [['id' => 1, 'name' => 'New'], ['name' => 'Missing ID']];
            $this->fail('The invalid item was accepted.');
        } catch (LogicException) {
            $this->assertFalse($post->getTranslationsState()->hasPendingChanges());
            $this->assertSame($original, $post->getAttributes());
        }
    }

    public function test_json_edits_within_a_translated_wildcard_preserve_sibling_fields(): void
    {
        $post = new Post(['items' => [['id' => 1, 'name' => ['short' => 'Hi', 'long' => 'Hello'], 'links' => null]]]);

        $post['items->0->name->short'] = 'Hey';
        $post->save();

        $this->assertSame(['short' => 'Hey', 'long' => 'Hello'], $post->fresh()->items[0]['name']);
    }

    public function test_reordering_and_removing_items_preserves_translations_by_identity(): void
    {
        $post = Post::create(['items' => [
            ['id' => 0, 'name' => 'Red'],
            ['id' => 1, 'name' => 'Blue'],
            ['id' => 2, 'name' => 'Green'],
        ]]);
        $post->setTranslation('items.0.name', '"Rouge"', 'fr')
            ->setTranslation('items.1.name', '"Bleu"', 'fr')
            ->setTranslation('items.2.name', '"Vert"', 'fr')->save();

        $post->items = [$post->items[1], $post->items[0]];
        $post->save();

        app()->setLocale('fr');
        $this->assertSame(['Bleu', 'Rouge'], array_column($post->fresh()->items, 'name'));
        $this->assertDatabaseCount('model_translations', 4);
    }

    public function test_nested_custom_identities_survive_reordering_and_selector_updates(): void
    {
        $post = Post::create(['items' => [['id' => 4, 'links' => [
            ['uuid' => 'a', 'label' => 'One'],
            ['uuid' => 'b', 'label' => 'Two'],
        ]]]]);
        $post['items->0->links->1->label'] = 'Second';
        $post->save();
        app()->setLocale('fr');

        $post['items->0->links'] = [
            ['uuid' => 'b', 'label' => 'Deux'],
            ['uuid' => 'a', 'label' => 'Un'],
        ];
        $post->save();

        $this->assertSame('"Second"', $post->fresh()->getTranslation('items.0.links.0.label', 'en'));
        $this->assertSame('Deux', $post->items[0]['links'][0]['label']);
        $this->assertFalse($post->isTranslatableAttribute('items.*.links.*.label'));
        $this->assertSame(['0.label', '1.label'], $post->resolveNestedConcreteTranslatableAttributes('items.0.links'));
    }

    public function test_an_item_can_be_added_by_json_selector_and_replaced_with_a_new_identity(): void
    {
        $post = Post::create(['items' => []]);
        $post['items->0'] = ['id' => 1, 'name' => 'Old'];
        $post->save();

        $post['items->0'] = ['id' => 2, 'name' => 'New'];
        $post->save();

        $this->assertSame([['id' => 2, 'name' => 'New']], $post->fresh()->items);
        $this->assertDatabaseCount('model_translations', 1);
    }

    #[TestWith([['name' => 'Missing']])]
    #[TestWith([['id' => '', 'name' => 'Empty']])]
    #[TestWith([['id' => null, 'name' => 'Null']])]
    public function test_wildcards_require_a_non_blank_identity(array $item): void
    {
        $post = new Post;

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('[items.0]');
        $post->items = [$item];
    }

    public function test_nonexistent_concrete_indices_are_rejected(): void
    {
        $post = new Post(['items' => []]);

        $this->expectException(InvalidArgumentException::class);
        $post->setTranslation('items.4.name', '"Missing"');
    }

    public function test_unrelated_and_non_numeric_items_are_skipped_during_expansion(): void
    {
        $post = (new Post)->setRawAttributes(['items' => '{"0":null,"key":{"name":"Skip"},"2":{"id":1},"3":{"id":2,"name":null}}']);

        $this->assertSame(['3.name'], $post->resolveNestedConcreteTranslatableAttributes('items'));
    }
}
