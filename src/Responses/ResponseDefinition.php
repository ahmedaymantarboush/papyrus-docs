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
        /** @var \AhmedTarboush\PapyrusDocs\Status\ResponseMutation[] */
        public array $mutations = [],
        /** @var array{key: string, by: string}|null */
        public ?array $envelope = null,
    ) {
    }

    public function isSuccess(): bool
    {
        return $this->code >= 200 && $this->code < 300;
    }

    /** Something in the application changes this response on the way out. */
    public function addMutation(\AhmedTarboush\PapyrusDocs\Status\ResponseMutation $mutation): void
    {
        foreach ($this->mutations as $existing) {
            if ($existing->by === $mutation->by && $existing->kind === $mutation->kind && $existing->detail === $mutation->detail) {
                return;
            }
        }

        $this->mutations[] = $mutation;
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
            'mutatedBy'          => array_values(array_unique(array_map(
                fn (\AhmedTarboush\PapyrusDocs\Status\ResponseMutation $mutation) => $mutation->by,
                $this->mutations,
            ))),
            'envelope'           => $this->envelope,
        ];
    }
}
