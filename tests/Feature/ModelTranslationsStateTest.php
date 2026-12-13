<?php

namespace Tests\Feature;

use Tests\Fixtures\Post;
use Tests\TestCase;

final class ModelTranslationsStateTest extends TestCase
{
    public function test_pending_changes_shadow_the_originals_until_cleared(): void
    {
        $post = Post::create(['title' => 'Hello', 'body' => 'Text']);
        $state = $post->fresh()->loadTranslations('en')->getTranslationsState();

        $state->delete('title', 'en')->upsert('title', 'Hi', 'en')
            ->upsert('body', 'New', 'en')->delete('body', 'en')
            ->upsert('title', 'Salut', 'fr');

        $this->assertTrue($state->isLoaded('en'));
        $this->assertFalse($state->isAllLoaded());
        $this->assertSame('Hello', $state->original('title', 'en'));
        $this->assertSame('Hi', $state->get('title', 'en'));
        $this->assertFalse($state->has('body', 'en'));
        $this->assertSame(['en' => 'Hi', 'fr' => 'Salut'], $state->forKey('title'));
        $this->assertSame(['title' => 'Hi'], $state->forLocale('en'));
        $this->assertSame(['en' => ['body']], $state->queuedDeletes());
        $this->assertSame(['en' => ['title' => 'Hi'], 'fr' => ['title' => 'Salut']], $state->queuedUpserts());

        $state->clear();

        $this->assertFalse($state->hasPendingChanges());
        $this->assertSame('Hello', $state->get('title', 'en'));
        $this->assertSame(['en'], $state->locales());
    }

    public function test_whole_key_and_locale_removals_allow_later_replacements(): void
    {
        $post = Post::create(['title' => 'Hello', 'body' => 'Text']);
        $post->setTranslation('title', 'Bonjour', 'fr')->save();
        $state = $post->fresh()->loadAllTranslations()->getTranslationsState();

        $state->upsert('title', 'Hi', 'en')->delete('body', 'fr')
            ->deleteKeys('title')->deleteLocales(['fr'])->deleteKeys([])->deleteLocales([])
            ->upsert('title', 'Salut', 'fr');

        $this->assertSame(['title'], $state->queuedDeleteKeys());
        $this->assertSame(['fr'], $state->queuedDeleteLocales());
        $this->assertSame([], $state->queuedDeletes());
        $this->assertSame(['fr' => 'Salut'], $state->forKey('title'));
        $this->assertSame(['title' => 'Salut'], $state->forLocale('fr'));
        $this->assertNull($state->get('title', 'en'));

        $state->commit();

        $this->assertFalse($state->hasPendingChanges());
        $this->assertSame(['en' => ['body' => 'Text'], 'fr' => ['title' => 'Salut']], $state->originals());
        $this->assertSame($state->originals(), $post->fresh()->loadAllTranslations()->getTranslationsState()->all());
    }

    public function test_flush_supersedes_all_pending_actions_but_keeps_subsequent_writes(): void
    {
        $post = Post::create(['title' => 'Old', 'body' => 'Body'])->fresh()->loadAllTranslations();
        $state = $post->getTranslationsState();

        $post->removeTranslation('title')->setTranslation('title', 'Titre', 'fr')
            ->removeTranslationsForKeys('body')->removeTranslationsForLocales('es')
            ->flushAllTranslations()->setTranslation('title', 'New');

        $this->assertTrue($state->isFlushAllQueued());
        $this->assertSame(['en' => ['title' => 'New']], $state->all());
        $this->assertSame([], $state->forKey('body'));
        $this->assertSame([], $state->forLocale('fr'));
        $this->assertSame([], $state->queuedDeleteKeys());
        $this->assertSame([], $state->queuedDeleteLocales());
        $this->assertSame([], $state->queuedDeletes());

        $post->save();

        $this->assertFalse($state->isFlushAllQueued());
        $this->assertSame(['en' => ['title' => 'New']], $post->fresh()->loadAllTranslations()->getTranslationsState()->all());
    }

    public function test_reset_forgets_the_cache_and_queue(): void
    {
        $post = Post::create(['title' => 'Old'])->loadAllTranslations();
        $state = $post->getTranslationsState();

        $state->flushAll()->reset();

        $this->assertFalse($state->isAllLoaded());
        $this->assertFalse($state->isLoaded('en'));
        $this->assertFalse($state->hasPendingChanges());
        $this->assertSame([], $state->originals());
        $this->assertSame('Old', $post->title);
    }
}
