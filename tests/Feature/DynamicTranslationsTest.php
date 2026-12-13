<?php

namespace Tests\Feature;

use Tests\Fixtures\DynamicPost;
use Tests\TestCase;

final class DynamicTranslationsTest extends TestCase
{
    public function test_repeated_registration_does_not_duplicate_nested_or_wildcard_paths(): void
    {
        $post = new DynamicPost;
        $post->rememberDynamicTranslatable('meta.label')->rememberDynamicTranslatable('items.*.name');
        $post->rememberDynamicTranslatable('meta.label')->rememberDynamicTranslatable('items.*.name');

        $this->assertSame(['meta.label', 'items.*.name'], $post->getTranslatables());
    }

    public function test_first_registration_is_per_model_and_subsequent_reads_discover_saved_paths(): void
    {
        $first = DynamicPost::create(['meta' => ['label' => null]]);
        $second = DynamicPost::create(['meta' => ['label' => 'Plain']]);
        $this->assertSame([], $first->getTranslatables());

        $first->rememberDynamicTranslatable('meta.label')->setTranslation('meta.label', '"Welcome"')->save();

        $this->assertSame(['meta.label'], $first->fresh()->getTranslatables());
        $this->assertSame('Welcome', $first->fresh()->meta['label']);
        $this->assertSame([], $second->fresh()->getTranslatables());
        $this->assertSame('Plain', $second->fresh()->meta['label']);
    }

    public function test_discovery_reconstructs_multi_level_patterns_and_deduplicates_siblings(): void
    {
        $post = new DynamicPost;
        $post->rememberDynamicTranslatable('items.*.links.*:uuid.label');
        $post->items = [['id' => 7, 'links' => [
            ['uuid' => 'a', 'label' => 'One'],
            ['uuid' => 'b', 'label' => 'Two'],
        ]]];
        $post->save();

        $fresh = $post->fresh();

        $this->assertSame(['items.*.links.*:uuid.label'], $fresh->getTranslatables());
        $this->assertSame(['items.0.links.0.label', 'items.0.links.1.label'], $fresh->getConcreteTranslatables());
        $this->assertSame('Two', $fresh->items[0]['links'][1]['label']);
    }

    public function test_refresh_rediscovers_new_and_removed_dynamic_keys(): void
    {
        $post = DynamicPost::create(['title' => 'Raw']);
        $this->assertSame([], $post->getTranslatables());
        $post->fresh()->rememberDynamicTranslatable('title')->setTranslation('title', 'Hello')->save();

        $this->assertSame('Hello', $post->refresh()->title);

        $post->fresh()->flushAllTranslations()->save();

        $this->assertSame([], $post->refresh()->getTranslatables());
        $this->assertSame('Raw', $post->title);
    }

    public function test_queries_discover_literal_keys_without_a_model_id(): void
    {
        $post = DynamicPost::create(['title' => null]);
        $post->rememberDynamicTranslatable('title')->setTranslation('title', 'Hello')->save();

        $this->assertSame([$post->id], DynamicPost::where('title', 'Hello')->pluck('id')->all());
    }
}
