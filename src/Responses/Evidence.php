<?php

namespace AhmedTarboush\PapyrusDocs\Responses;

/**
 * Evidence — one reason to believe a response code or shape.
 */
class Evidence
{
    public function __construct(
        public readonly string $source,
        public readonly string $detail,
        public readonly Confidence $confidence,
        public readonly ?string $location = null,
        public readonly ?int $code = null,
    ) {
    }

    public function toArray(): array
    {
        return array_filter([
            'source'     => $this->source,
            'detail'     => $this->detail,
            'confidence' => $this->confidence->value,
            'location'   => $this->location,
            'code'       => $this->code,
        ], fn ($value) => $value !== null);
    }

    public function __toString(): string
    {
        return sprintf('%s (%s): %s', $this->source, $this->confidence->value, $this->detail);
    }
}
