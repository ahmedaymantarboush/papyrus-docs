<?php

namespace AhmedTarboush\PapyrusDocs\Inference;

use AhmedTarboush\PapyrusDocs\Responses\Confidence;
use AhmedTarboush\PapyrusDocs\Responses\Evidence;
use AhmedTarboush\PapyrusDocs\Responses\Shape;

/**
 * ReturnFact — what one return statement in a controller really produces.
 */
class ReturnFact
{
    /**
     * @param  Evidence[]  $evidence
     */
    public function __construct(
        public string $kind = 'unknown',
        public ?Shape $shape = null,
        public ?int $code = null,
        public string $contentType = 'application/json',
        public Confidence $confidence = Confidence::Convention,
        public array $evidence = [],
        public ?string $reason = null,
        public ?string $location = null,
    ) {
    }

    public static function unknown(string $reason, ?string $location = null): self
    {
        return new self(kind: 'unknown', shape: Shape::unknown($reason), reason: $reason, location: $location);
    }

    public function shape(): Shape
    {
        return $this->shape ?? Shape::unknown($this->reason ?? 'return shape not inferred');
    }

    public function isKnown(): bool
    {
        return $this->shape !== null && $this->shape->isKnown();
    }
}
