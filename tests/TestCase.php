<?php

namespace Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Support\Facades\Schema;

abstract class TestCase extends LaravelTestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        (require database_path('migrations/2025_10_14_025745_create_model_translations_table.php'))->up();

        Schema::create('posts', static function (Blueprint $table): void {
            $table->id();
            $table->string('slug')->nullable();
            $table->string('title')->nullable();
            $table->text('body')->nullable();
            $table->json('meta')->nullable();
            $table->json('items')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }
}
