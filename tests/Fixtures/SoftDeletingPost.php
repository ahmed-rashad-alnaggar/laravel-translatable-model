<?php

namespace Tests\Fixtures;

use Illuminate\Database\Eloquent\SoftDeletes;

final class SoftDeletingPost extends Post
{
    use SoftDeletes;
}
