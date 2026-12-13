<?php

namespace Tests\Fixtures;

use Alnaggar\Laravel\TranslatableModel\HasTranslations;

class Post extends PlainPost
{
    use HasTranslations;

    protected array $translatables = [
        'title', 'body', 'meta.description', 'meta.seo.label',
        'items.*.name', 'items.*.links.*:uuid.label',
    ];
}
