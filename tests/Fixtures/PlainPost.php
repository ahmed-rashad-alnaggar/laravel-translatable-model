<?php

namespace Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PlainPost extends Model
{
    protected $table = 'posts';

    protected $fillable = ['slug', 'title', 'body', 'meta', 'items'];

    protected $casts = ['meta' => 'array', 'items' => 'array'];

    public function __clone(): void
    {
        $this->unsetRelations();
    }

    public function siblings(): HasMany
    {
        return $this->hasMany(static::class, 'slug', 'slug');
    }
}
