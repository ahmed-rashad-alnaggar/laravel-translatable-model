<?php

namespace Tests\Feature;

use Alnaggar\Laravel\TranslatableModel\FallbackStrategies\DedicatedLocaleFallbackStrategy;
use Alnaggar\Laravel\TranslatableModel\FallbackStrategies\FallbackStrategy;
use Alnaggar\Laravel\TranslatableModel\FallbackStrategies\KeyPlaceholderFallbackStrategy;
use Alnaggar\Laravel\TranslatableModel\FallbackStrategies\ModelLocalesFallbackStrategy;
use Alnaggar\Laravel\TranslatableModel\FallbackStrategies\NoFallbackStrategy;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Tests\Fixtures\Post;
use Tests\TestCase;

final class FallbackStrategyTest extends TestCase
{
    public function test_missing_values_use_the_application_fallback_but_do_not_count_as_present(): void
    {
        $post = Post::create(['title' => 'Hello'])->fresh();
        app()->setLocale('ar');

        $this->assertSame('Hello', $post->title);
        $this->assertFalse($post->hasTranslation('title'));
        $this->assertNull($post->getTranslation('title', 'ar', NoFallbackStrategy::class));
        $this->assertSame('ar.title', $post->getTranslation('title', 'ar', KeyPlaceholderFallbackStrategy::class));
    }

    public function test_configured_strategy_and_per_call_override_accept_different_locales(): void
    {
        config(['translatable-model.fallback_strategy' => DedicatedLocaleFallbackStrategy::class.':fr']);
        $post = new Post(['title' => 'Hello']);
        $post->setTranslation('title', 'Salut', 'fr');

        $this->assertSame('Salut', $post->getTranslation('title', 'it'));
        $this->assertSame('Hello', $post->getTranslation('title', 'it', new DedicatedLocaleFallbackStrategy('en')));
    }

    public function test_model_locales_are_isolated_even_when_the_strategy_is_shared(): void
    {
        config(['translatable-model.fallback_strategy' => ModelLocalesFallbackStrategy::class]);
        $first = Post::create(['title' => 'Hello'])->fresh();
        app()->setLocale('fr');
        $second = Post::create(['title' => 'Bonjour'])->fresh();
        app()->setLocale('de');

        $this->assertSame('Hello', $first->title);
        $this->assertSame('Bonjour', $second->title);
    }

    public function test_model_locales_follow_pending_removals_and_additions(): void
    {
        $strategy = new ModelLocalesFallbackStrategy;
        $post = new Post(['title' => 'Hello']);
        $this->assertSame('Hello', $post->getTranslation('title', 'es', $strategy));

        $post->removeTranslation('title')->setTranslation('title', 'Salut', 'fr');

        $this->assertSame('Salut', $post->getTranslation('title', 'es', $strategy));
    }

    public function test_custom_cascade_skips_the_requested_locale_and_duplicate_attempts(): void
    {
        $strategy = new class extends FallbackStrategy
        {
            protected function fallbackLocales(Model $model, string $key, string $requestedLocale): array
            {
                return ['fr', 'de', 'de', 'en', 'it'];
            }
        };
        $attempts = [];

        $value = $strategy->apply(new Post, 'title', 'fr', static function (string $locale) use (&$attempts): ?string {
            $attempts[] = $locale;

            return $locale === 'en' ? '' : null;
        });

        $this->assertSame('', $value);
        $this->assertSame(['de', 'en'], $attempts);
    }

    public function test_rejects_an_unrelated_strategy_class(): void
    {
        $this->expectException(InvalidArgumentException::class);
        FallbackStrategy::make(Post::class);
    }
}
