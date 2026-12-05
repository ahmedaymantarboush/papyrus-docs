<?php

namespace AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference;

enum FixtureStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';
}
