<?php

namespace AhmedTarboush\PapyrusDocs\Responses;

/**
 * Confidence — how sure an inference is, and why.
 *
 * literal    the code states it (a status argument, a Response::HTTP_* constant)
 * resolved   resolved through another artifact (middleware class, exception handler,
 *            model cast, migration column)
 * convention framework convention (a Resource returned from POST is 201)
 * assumed    the framework's fallback behaviour, not this codebase's intent
 */
enum Confidence: string
{
    case Literal = 'literal';
    case Resolved = 'resolved';
    case Convention = 'convention';
    case Assumed = 'assumed';

    public function weight(): int
    {
        return match ($this) {
            self::Literal    => 4,
            self::Resolved   => 3,
            self::Convention => 2,
            self::Assumed    => 1,
        };
    }

    public function atLeast(self $other): bool
    {
        return $this->weight() >= $other->weight();
    }
}
