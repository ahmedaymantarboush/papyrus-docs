<?php

namespace AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference;

/**
 * The same shape as FixturePostResource, handed to Laravel with $wrap = null,
 * which is the one case where a single resource stays flat.
 */
class FixtureFlatPostResource extends FixturePostResource
{
    public static $wrap = null;
}
