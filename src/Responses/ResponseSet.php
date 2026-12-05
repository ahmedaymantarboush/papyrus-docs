<?php

namespace AhmedTarboush\PapyrusDocs\Responses;

/**
 * ResponseSet — every status code a route can produce, with provenance.
 */
class ResponseSet
{
    /** @var array<int, ResponseDefinition> */
    protected array $responses = [];

    /**
     * @param  Evidence[]  $evidence
     */
    public function set(
        int $code,
        Shape $shape,
        string $contentType = 'application/json',
        Confidence $confidence = Confidence::Assumed,
        array $evidence = [],
        ?string $description = null,
        mixed $example = null,
        ?string $source = null,
    ): ResponseDefinition {
        $definition = new ResponseDefinition(
            code: $code,
            shape: $shape,
            contentType: $contentType,
            confidence: $confidence,
            evidence: $evidence,
            description: $description,
            example: $example,
            source: $source,
        );

        $this->responses[$code] = $definition;

        return $definition;
    }

    public function add(ResponseDefinition $definition): ResponseDefinition
    {
        $existing = $this->responses[$definition->code] ?? null;

        if ($existing === null) {
            return $this->responses[$definition->code] = $definition;
        }

        // Keep the better-grounded definition, but never lose evidence.
        foreach ($definition->evidence as $evidence) {
            $existing->addEvidence($evidence);
        }

        if ($definition->confidence->weight() > $existing->confidence->weight()) {
            $definition->evidence = $existing->evidence;
            $definition->addEvidence(new Evidence('merge', 'replaced weaker inference', $definition->confidence));

            return $this->responses[$definition->code] = $definition;
        }

        if (! $existing->shape->isKnown() && $definition->shape->isKnown()) {
            $existing->shape = $definition->shape;
            $existing->inferred = $definition->inferred;
        }

        return $existing;
    }

    /** Add a status code with no body claim, keeping any stronger existing entry. */
    public function addStatus(int $code, Confidence $confidence, Evidence $evidence, ?string $description = null): void
    {
        if (isset($this->responses[$code])) {
            $this->responses[$code]->addEvidence($evidence);

            return;
        }

        $this->responses[$code] = new ResponseDefinition(
            code: $code,
            shape: Shape::unknown('no body evidence for this status code'),
            contentType: 'application/json',
            confidence: $confidence,
            evidence: [$evidence],
            description: $description,
            inferred: false,
            notInferredReason: 'no body evidence for this status code',
            source: $evidence->source,
        );
    }

    public function get(int $code): ?ResponseDefinition
    {
        return $this->responses[$code] ?? null;
    }

    public function has(int $code): bool
    {
        return isset($this->responses[$code]);
    }

    public function remove(int $code): void
    {
        unset($this->responses[$code]);
    }

    /** @return int[] */
    public function codes(): array
    {
        $codes = array_keys($this->responses);
        sort($codes);

        return $codes;
    }

    /** @return ResponseDefinition[] */
    public function all(): array
    {
        $all = $this->responses;
        ksort($all);

        return $all;
    }

    public function success(): ?ResponseDefinition
    {
        foreach ($this->all() as $definition) {
            if ($definition->isSuccess()) {
                return $definition;
            }
        }

        return null;
    }

    /**
     * Named component schemas referenced by the responses.
     *
     * @return array<string, array>
     */
    public function components(): array
    {
        $refs = [];
        foreach ($this->responses as $definition) {
            $definition->shape->collectRefs($refs);
        }

        return $refs;
    }

    /** The payload shape the SPA and exporters consume. */
    public function toArray(): array
    {
        $out = [];
        foreach ($this->all() as $code => $definition) {
            $out[(string) $code] = $definition->toArray();
        }

        return $out;
    }

    /** A detached copy, safe to mutate without touching the original. */
    public function duplicate(): self
    {
        $copy = new self();
        foreach ($this->responses as $code => $definition) {
            $clone = clone $definition;
            $clone->evidence = $definition->evidence;
            $copy->responses[$code] = $clone;
        }

        return $copy;
    }

    public function isEmpty(): bool
    {
        return $this->responses === [];
    }
}
