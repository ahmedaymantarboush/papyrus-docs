<?php

namespace AhmedTarboush\PapyrusDocs\Responses;

/**
 * ResponseDefinition — one status code, its shape, and why we believe it.
 */
class ResponseDefinition
{
    /**
     * @param  Evidence[]  $evidence
     */
    public function __construct(
        public int $code,
        public Shape $shape,
        public string $contentType = 'application/json',
        public Confidence $confidence = Confidence::Assumed,
        public array $evidence = [],
        public ?string $description = null,
        public mixed $example = null,
        public bool $inferred = true,
        public ?string $notInferredReason = null,
        public ?string $source = null,
    ) {
    }

    public function isSuccess(): bool
    {
        return $this->code >= 200 && $this->code < 300;
    }

    public function addEvidence(Evidence $evidence): void
    {
        $this->evidence[] = $evidence;
        if ($evidence->confidence->weight() > $this->confidence->weight()) {
            $this->confidence = $evidence->confidence;
        }
    }

    /**
     * The JSON the docs SPA and the exporters already understand, plus the
     * provenance keys the new UI uses.
     */
    public function toArray(): array
    {
        $hasBody = $this->contentType === 'application/json' && $this->shape->isKnown();
        $synthetic = false;
        $example = $this->example;

        if ($example === null && $hasBody) {
            $example = $this->shape->toExample();
            $synthetic = true;
        }

        return [
            'responseExample'    => $example,
            'schema'             => $hasBody ? $this->shape->toUiSchema() : [],
            'jsonSchema'         => $hasBody ? $this->shape->toJsonSchema() : null,
            'contentType'        => $this->contentType,
            'description'        => $this->description,
            'confidence'         => $this->confidence->value,
            'evidence'           => array_map(fn (Evidence $e) => $e->toArray(), $this->evidence),
            'inferred'           => $this->inferred,
            'notInferredReason'  => $this->notInferredReason,
            'exampleSynthetic'   => $synthetic,
            'source'             => $this->source,
        ];
    }
}
