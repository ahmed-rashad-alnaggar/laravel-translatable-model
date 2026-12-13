<?php

namespace Tests\Fixtures;

use Illuminate\Database\Eloquent\Casts\Attribute;

final class AccessorPost extends Post
{
    protected function title(): Attribute
    {
        return Attribute::make(
            get: static fn (?string $value): string => strtoupper($value ?? ''),
            set: static fn (string $value): string => trim($value),
        )->shouldCache();
    }

    protected function summary(): Attribute
    {
        return Attribute::get(fn (): string => $this->slug.' - '.$this->title);
    }
}
