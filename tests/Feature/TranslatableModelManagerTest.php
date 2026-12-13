<?php

namespace Tests\Feature;

use Alnaggar\Laravel\TranslatableModel\Enums\TranslationsInterceptionMode;
use Alnaggar\Laravel\TranslatableModel\Facades\TranslatableModel;
use Alnaggar\Laravel\TranslatableModel\ModelTranslationsRepository;
use Alnaggar\Laravel\TranslatableModel\TranslatableModelServiceProvider;
use Illuminate\Support\ServiceProvider;
use RuntimeException;
use Tests\Fixtures\Post;
use Tests\TestCase;

final class TranslatableModelManagerTest extends TestCase
{
    public function test_nested_scopes_return_results_and_restore_interception_after_an_exception(): void
    {
        try {
            TranslatableModel::withoutTranslations(function (): void {
                $this->assertSame('ok', TranslatableModel::withoutTranslations(static fn (): string => 'ok'));
                $this->assertTrue(TranslatableModel::isTranslationsDisabled());

                throw new RuntimeException('stop');
            });
            $this->fail('The exception should propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('stop', $exception->getMessage());
        }

        $this->assertFalse(TranslatableModel::isTranslationsDisabled());
    }

    public function test_global_disable_bypasses_reads_writes_serialization_and_queries(): void
    {
        $post = Post::create(['title' => 'Translation']);

        TranslatableModel::withoutTranslations(function () use ($post): void {
            $post->title = 'Raw';
            $post->save();

            $this->assertSame('Raw', $post->title);
            $this->assertSame('Raw', $post->toArray()['title']);
            $this->assertSame(['Raw'], Post::where('title', 'Raw')->pluck('title')->all());
            $this->assertSame('Translation', $post->getTranslation('title'));
        });

        $this->assertSame('Translation', $post->fresh()->title);
    }

    public function test_instance_override_takes_precedence_and_can_return_to_global_mode(): void
    {
        $post = Post::create(['title' => 'Translation']);
        $this->assertSame(TranslationsInterceptionMode::Global, $post->getTranslationsInterceptionMode());
        $this->assertNull($post->disableTranslations()->title);

        TranslatableModel::withoutTranslations(function () use ($post): void {
            $this->assertSame('Translation', $post->enableTranslations()->title);
            $post->setTranslationsInterceptionMode(TranslationsInterceptionMode::Global);
            $this->assertTrue($post->isTranslationsDisabled());
        });

        $this->assertFalse($post->isTranslationsDisabled());
    }

    public function test_repository_uses_the_configured_translation_connection(): void
    {
        config([
            'database.connections.translations' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'translatable-model.connection' => 'translations',
        ]);

        $repository = app(ModelTranslationsRepository::class);

        $this->assertSame('translations', $repository->table()->getConnection()->getName());
        $this->assertSame($repository, app(ModelTranslationsRepository::class));
    }

    public function test_config_and_migrations_can_be_published_independently(): void
    {
        $provider = TranslatableModelServiceProvider::class;

        $this->assertSame([config_path('translatable-model.php')], array_values(ServiceProvider::pathsToPublish($provider, 'translatable-model-config')));
        $this->assertSame([database_path('migrations')], array_values(ServiceProvider::pathsToPublish($provider, 'translatable-model-migrations')));
    }
}
