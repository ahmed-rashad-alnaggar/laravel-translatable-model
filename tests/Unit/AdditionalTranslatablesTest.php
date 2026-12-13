<?php

namespace Tests\Unit;

use Alnaggar\Laravel\TranslatableModel\HasTranslations;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\TestCase;

final class AdditionalTranslatablesTest extends TestCase
{
    public function test_models_without_an_extension_keep_their_declarations(): void
    {
        $this->assertSame(['title', 'subtitle'], (new Article)->getTranslatables());
    }

    public function test_merges_and_deduplicates_paths_from_an_independent_trait(): void
    {
        $article = new ExtendedArticle;
        $article->setRawAttributes(['links' => '[{"uuid":"abc","label":"Home"}]']);

        $this->assertSame(['title', 'subtitle', 'meta.description', 'links.*:uuid.label'], $article->getTranslatables());
        $this->assertTrue($article->isTranslatableAttribute('links.0.label'));
        $this->assertTrue($article->isNestingTranslatableAttributes('meta'));
        $this->assertSame(['title', 'subtitle', 'meta.description', 'links.0.label'], $article->getConcreteTranslatables());
    }

    public function test_calls_the_hook_only_on_the_first_lookup_per_instance(): void
    {
        $first = new ExtendedArticle;
        $second = new ExtendedArticle;

        $this->assertSame(0, $first->hookCalls);
        $first->isTranslatableAttribute('title');
        $first->getTranslatables();
        $this->assertSame(1, $first->hookCalls);
        $this->assertSame(0, $second->hookCalls);
        $second->getTranslatables();
        $this->assertSame(1, $second->hookCalls);
    }

    public function test_dynamic_models_bypass_declared_and_additional_paths(): void
    {
        $model = new class extends ExtendedArticle
        {
            public function hasDynamicTranslatables(): bool
            {
                return true;
            }

            protected function discoverTranslatables(): array
            {
                return ['dynamic'];
            }
        };

        $this->assertSame(['dynamic'], $model->getTranslatables());
        $this->assertSame(0, $model->hookCalls);
    }

    public function test_the_hook_can_be_the_only_source_of_paths(): void
    {
        $model = new class extends Model
        {
            use HasTranslations;
            use ProvidesArticlePaths;
        };

        $this->assertSame(['subtitle', 'meta.description', 'links.*:uuid.label'], $model->getTranslatables());
    }
}

trait ProvidesArticlePaths
{
    public int $hookCalls = 0;

    protected function additionalTranslatables(): array
    {
        $this->hookCalls++;

        return ['subtitle', 'meta.description', 'links.*:uuid.label'];
    }
}

class Article extends Model
{
    use HasTranslations;

    protected array $translatables = ['title'];

    protected function translatables(): array
    {
        return ['title', 'subtitle'];
    }
}

class ExtendedArticle extends Article
{
    use ProvidesArticlePaths;
}
