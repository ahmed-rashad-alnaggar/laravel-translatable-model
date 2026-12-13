<?php

namespace Tests\Fixtures;

final class DynamicPost extends Post
{
    public function hasDynamicTranslatables(): bool
    {
        return true;
    }
}
