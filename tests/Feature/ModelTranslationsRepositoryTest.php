<?php

namespace Tests\Feature;

use Alnaggar\Laravel\TranslatableModel\ModelTranslationsRepository;
use Tests\TestCase;

final class ModelTranslationsRepositoryTest extends TestCase
{
    public function test_batch_upsert_replaces_existing_values_and_deletes_only_null_pairs(): void
    {
        $repository = app(ModelTranslationsRepository::class);
        $repository->upsertModelTranslations('post', 'abc', [
            'en' => ['title' => 'Hello', 'body' => 'Body'],
            'fr' => ['title' => 'Bonjour', 'body' => 'Texte'],
        ]);

        $repository->upsertModelTranslations('post', 'abc', [
            'en' => ['title' => 'Hi', 'body' => null],
            'fr' => ['title' => null],
        ]);

        $this->assertSame(['en' => ['title' => 'Hi'], 'fr' => ['body' => 'Texte']], $repository->getModelTranslations('post', 'abc'));
        $this->assertDatabaseCount('model_translations', 2);
    }

    public function test_key_and_locale_discovery_distinguishes_ids_and_morph_types(): void
    {
        $repository = app(ModelTranslationsRepository::class);
        $repository->upsertModelTranslations('post', 0, ['en' => ['title' => 'A'], 'fr' => ['title' => 'B']]);
        $repository->upsertModelTranslations('post', 2, ['de' => ['body' => 'C']]);
        $repository->upsertModelTranslations('page', 0, ['en' => ['slug' => 'D']]);

        $this->assertEqualsCanonicalizing(['body', 'title'], $repository->getModelKeys('post'));
        $this->assertSame(['title'], $repository->getModelKeys('post', 0));
        $this->assertEqualsCanonicalizing(['en', 'fr'], $repository->getModelLocales('post', 0));
        $this->assertSame(['slug' => 'D'], $repository->getModelTranslationsForLocale('page', 0, 'en'));
    }

    public function test_empty_deletion_lists_do_not_delete_any_records(): void
    {
        $repository = app(ModelTranslationsRepository::class);
        $repository->upsertModelTranslations('post', 1, ['en' => ['title' => 'Hello']]);

        $this->assertSame(0, $repository->deleteModelTranslations('post', 1, []));
        $this->assertSame(0, $repository->deleteModelKeys('post', 1, []));
        $this->assertSame(0, $repository->deleteModelLocales('post', 1, []));
        $this->assertDatabaseCount('model_translations', 1);
    }

    public function test_locale_flush_spans_models_and_preserves_other_locales(): void
    {
        $repository = app(ModelTranslationsRepository::class);
        $repository->upsertModelTranslations('post', 1, ['en' => ['title' => 'A'], 'fr' => ['title' => 'B']]);
        $repository->upsertModelTranslations('page', 1, ['en' => ['title' => 'C']]);

        $this->assertSame(2, $repository->flushLocale('en'));
        $this->assertDatabaseCount('model_translations', 1);
        $this->assertDatabaseHas('model_translations', ['locale' => 'fr', 'value' => 'B']);
    }
}
