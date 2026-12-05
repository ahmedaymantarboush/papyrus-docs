<?php

namespace AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference;

use Illuminate\Database\Eloquent\Model;

class FixturePost extends Model
{
    protected $table = 'fixture_posts';

    protected $casts = [
        'status' => FixtureStatus::class,
        'views'  => 'integer',
        'meta'   => 'array',
    ];

    public function author()
    {
        return $this->belongsTo(FixtureUser::class, 'user_id');
    }
}
