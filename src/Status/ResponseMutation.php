<?php

namespace AhmedTarboush\PapyrusDocs\Status;

/**
 * ResponseMutation — one place where something in the application changes a
 * response after the code that decided it.
 *
 * A controller answers, then middleware or the exception handler can set a
 * different status, replace the body, or wrap the body in an envelope. Papyrus
 * records the mutation with the class and line it came from so the documented
 * response says what happens to it, instead of describing a body the client
 * never receives.
 */
class ResponseMutation
{
    /** The status code is replaced after the response was built. */
    public const STATUS = 'status';

    /** The body is replaced or rewritten after the response was built. */
    public const BODY = 'body';

    /** The body is placed inside a key of a new object (a JSON envelope). */
    public const ENVELOPE = 'envelope';

    /** Every exception response passes through this hook (respond / prepareResponse). */
    public const TRANSFORMER = 'transformer';

    public function __construct(
        public readonly string $by,
        public readonly string $kind,
        public readonly string $detail,
        public readonly ?string $location = null,
        public readonly ?int $code = null,
        public readonly ?string $envelopeKey = null,
        /** Only exception responses pass through this mutation. */
        public readonly bool $onErrors = false,
    ) {
    }

    public function toArray(): array
    {
        return array_filter([
            'by'          => $this->by,
            'kind'        => $this->kind,
            'detail'      => $this->detail,
            'location'    => $this->location,
            'code'        => $this->code,
            'envelopeKey' => $this->envelopeKey,
            'scope'       => $this->onErrors ? 'exceptions' : null,
        ], fn ($value) => $value !== null);
    }

    public function __toString(): string
    {
        return $this->by . ': ' . $this->detail;
    }
}
