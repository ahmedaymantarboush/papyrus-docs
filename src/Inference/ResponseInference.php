<?php

namespace AhmedTarboush\PapyrusDocs\Inference;

use AhmedTarboush\PapyrusDocs\Ast\SourceIndex;
use AhmedTarboush\PapyrusDocs\Docs\ParsedDoc;
use AhmedTarboush\PapyrusDocs\Docs\ResponseOverrides;
use AhmedTarboush\PapyrusDocs\Responses\Confidence;
use AhmedTarboush\PapyrusDocs\Responses\Evidence;
use AhmedTarboush\PapyrusDocs\Responses\ResponseDefinition;
use AhmedTarboush\PapyrusDocs\Responses\ResponseSet;
use AhmedTarboush\PapyrusDocs\Responses\Shape;
use AhmedTarboush\PapyrusDocs\Status\ResponseMutation;
use AhmedTarboush\PapyrusDocs\Status\ResponseMutationReader;
use AhmedTarboush\PapyrusDocs\Status\StatusEvidenceCollector;
use Illuminate\Routing\Route;

/**
 * ResponseInference — the whole response story for one route.
 *
 * Success code from evidence (a literal wins, a Resource from POST is 201 by
 * convention, noContent is 204, otherwise 200), error codes from the evidence
 * collector, and docblock overrides on top. When a body cannot be inferred the
 * response says so and keeps the reason; nothing is invented.
 */
class ResponseInference
{
    public function __construct(
        protected SourceIndex $index,
        protected StatusEvidenceCollector $statuses,
        protected ReturnAnalyzer $returns,
        protected ResponseOverrides $overrides,
        protected ?ResponseMutationReader $mutations = null,
    ) {
    }

    /**
     * @param  string[]  $bodyFields
     * @return array{responses: ResponseSet, inferred: ResponseSet, overridden: bool, mutations: array}
     */
    public function infer(Route $route, \ReflectionMethod $reflection, ParsedDoc $doc, array $bodyFields = []): array
    {
        $ast = $this->index->methodFor($reflection);
        $facts = $this->returns->facts($reflection);

        $set = new ResponseSet();

        $successFacts = [];
        foreach ($facts as $fact) {
            if ($fact->code !== null && $fact->code >= 400) {
                $set->add(new ResponseDefinition(
                    code: $fact->code,
                    shape: $fact->shape(),
                    contentType: $fact->contentType,
                    confidence: $fact->confidence,
                    evidence: $fact->evidence,
                    description: $this->statusText($fact->code),
                    source: 'source',
                ));
                continue;
            }

            $successFacts[] = $fact;
        }

        $chosen = $this->chooseSuccess($successFacts, $route);
        if ($chosen !== null) {
            /** @var ReturnFact $fact */
            $fact = $chosen['fact'];
            $code = $chosen['code'];
            $shape = $fact->shape();

            $definition = new ResponseDefinition(
                code: $code,
                shape: $shape,
                contentType: $fact->contentType,
                confidence: $chosen['confidence'],
                evidence: $fact->evidence,
                description: $this->statusText($code),
                source: $fact->kind,
            );

            if (! $shape->isKnown() && $fact->contentType === 'application/json') {
                $definition->inferred = false;
                $definition->notInferredReason = $fact->reason
                    ?? $shape->reason
                    ?? 'response body could not be inferred from this controller';
            }

            $set->add($definition);
        }

        $evidence = $this->statuses->collect($route, $reflection, $doc, $ast);
        $byCode = [];
        foreach ($evidence as $item) {
            if ($item->code === null) {
                continue;
            }
            if ($set->has($item->code) && $set->get($item->code)?->confidence->atLeast(Confidence::Resolved)) {
                $set->get($item->code)?->addEvidence($item);
                continue;
            }
            $byCode[$item->code][] = $item;
        }

        $htmlLike = in_array($set->success()?->contentType, ['text/html', 'redirect', 'no-content'], true);

        foreach ($byCode as $code => $items) {
            $best = Confidence::Assumed;
            foreach ($items as $item) {
                if ($item->confidence->weight() > $best->weight()) {
                    $best = $item->confidence;
                }
            }

            $shape = $htmlLike && $code >= 400
                ? Shape::unknown('this route answers with ' . $set->success()?->contentType)
                : $this->errorShape((int) $code, $bodyFields);

            $definition = new ResponseDefinition(
                code: (int) $code,
                shape: $shape,
                contentType: $htmlLike ? 'text/html' : 'application/json',
                confidence: $best,
                evidence: $items,
                description: $this->statusText((int) $code),
                source: $items[0]->source,
            );

            if (! $shape->isKnown()) {
                $definition->inferred = false;
                $definition->notInferredReason = $shape->reason ?? 'error body not inferred';
            }

            $set->add($definition);
        }

        if ($set->isEmpty()) {
            $fallback = $set->set(200, Shape::unknown('no response could be inferred'), 'application/json', Confidence::Assumed, [], source: 'none');
            $fallback->inferred = false;
            $fallback->notInferredReason = 'no return statement and no status evidence found';
        }

        if (! $this->overrides->hasOverrides($doc)) {
            $mutations = $this->applyMutations($set, $route);

            return ['responses' => $set, 'inferred' => $set->duplicate(), 'overridden' => false, 'mutations' => $mutations];
        }

        $inferred = $set->duplicate();
        $overridden = $this->applyOverrides($doc);
        $mutations = $this->applyMutations($overridden, $route);

        return ['responses' => $overridden, 'inferred' => $inferred, 'overridden' => true, 'mutations' => $mutations];
    }

    /**
     * Attach what the application changes after the controller answered.
     *
     * A status a middleware sets joins the code it sets; a rewritten or
     * wrapped body is recorded on the responses it can reach, so the docs say
     * the body is not the payload the controller returned. A handler hook that
     * transforms every exception response only counts when the route has an
     * error response to transform.
     *
     * @return array<int, array>
     */
    protected function applyMutations(ResponseSet $set, Route $route): array
    {
        if ($this->mutations === null) {
            return [];
        }

        $found = $this->mutations->forRoute($route)['mutations'];
        if ($found === []) {
            return [];
        }

        $hasErrorResponse = false;
        foreach ($set->all() as $definition) {
            if ($definition->code >= 400) {
                $hasErrorResponse = true;
                break;
            }
        }

        $applied = [];

        foreach ($found as $mutation) {
            if ($mutation->onErrors && ! $hasErrorResponse) {
                continue;
            }

            $applied[] = $mutation;

            foreach ($set->all() as $definition) {
                $json = $definition->contentType === 'application/json';

                if ($mutation->kind === ResponseMutation::ENVELOPE) {
                    if ($json && $definition->code < 400) {
                        $definition->envelope = ['key' => (string) $mutation->envelopeKey, 'by' => $mutation->by];
                        $definition->addMutation($mutation);
                    }
                    continue;
                }

                if ($mutation->kind === ResponseMutation::BODY) {
                    if ($json) {
                        $definition->addMutation($mutation);
                    }
                    continue;
                }

                if ($mutation->kind === ResponseMutation::STATUS) {
                    if ($mutation->code !== null && $definition->code === $mutation->code) {
                        $definition->addMutation($mutation);
                    }
                    continue;
                }

                if ($mutation->kind === ResponseMutation::TRANSFORMER && $definition->code >= 400) {
                    $definition->addMutation($mutation);
                }
            }
        }

        return array_map(fn (ResponseMutation $mutation) => $mutation->toArray(), $applied);
    }

    /**
     * @param  ReturnFact[]  $facts
     * @return array{fact: ReturnFact, code: int, confidence: Confidence}|null
     */
    protected function chooseSuccess(array $facts, Route $route): ?array
    {
        if ($facts === []) {
            return null;
        }

        // 1. A literal status in the source wins.
        foreach ($facts as $fact) {
            if ($fact->code !== null && $fact->code >= 200 && $fact->code < 300) {
                return ['fact' => $fact, 'code' => $fact->code, 'confidence' => Confidence::Literal];
            }
        }

        // 2. No body → 204.
        foreach ($facts as $fact) {
            if ($fact->kind === 'noContent') {
                return ['fact' => $fact, 'code' => 204, 'confidence' => Confidence::Literal];
            }
        }

        $methods = array_map('strtoupper', $route->methods());
        $fact = $this->bestFact($facts);

        // 3. A Resource (or model / paginator) returned from POST is 201.
        if (in_array('POST', $methods, true) && in_array($fact->kind, ['resource', 'collection', 'paginator', 'model'], true)) {
            return ['fact' => $fact, 'code' => 201, 'confidence' => Confidence::Convention];
        }

        // 4. Explicit non-JSON kinds keep their own status.
        if ($fact->kind === 'redirect') {
            return ['fact' => $fact, 'code' => 302, 'confidence' => $fact->confidence];
        }

        return ['fact' => $fact, 'code' => 200, 'confidence' => $fact->confidence];
    }

    /**
     * @param  ReturnFact[]  $facts
     */
    protected function bestFact(array $facts): ReturnFact
    {
        $best = $facts[0];
        $bestScore = -1;

        foreach ($facts as $fact) {
            $score = ($fact->isKnown() ? 2 : 0) + ($fact->kind !== 'unknown' ? 1 : 0);
            if ($score > $bestScore) {
                $best = $fact;
                $bestScore = $score;
            }
        }

        return $best;
    }

    /** @param string[] $bodyFields */
    protected function errorShape(int $code, array $bodyFields): Shape
    {
        if ($code === 422 && $bodyFields !== []) {
            $errors = [];
            foreach ($bodyFields as $field) {
                $errors[(string) $field] = Shape::arrayOf(Shape::scalar(Shape::STRING, ['description' => 'validation message']));
            }

            return Shape::object([
                'message' => Shape::scalar(Shape::STRING),
                'errors'  => Shape::object($errors),
            ]);
        }

        return Shape::object(['message' => Shape::scalar(Shape::STRING)]);
    }

    protected function applyOverrides(ParsedDoc $doc): ResponseSet
    {
        $set = new ResponseSet();
        $examples = $this->overrides->examples($doc);

        foreach ($this->overrides->shapes($doc) as $code => $shape) {
            $example = $examples[$code] ?? null;
            $decoded = $example !== null ? json_decode($example, true) : null;
            $hasExample = $example !== null && json_last_error() === JSON_ERROR_NONE;

            $definition = new ResponseDefinition(
                code: (int) $code,
                shape: $shape ?? Shape::unknown('the docblock documents the status but not a body'),
                contentType: 'application/json',
                confidence: Confidence::Literal,
                evidence: [new Evidence('docblock', '@papyrus-response ' . $code, Confidence::Literal, 'docblock', (int) $code)],
                example: $hasExample ? $decoded : $example,
                inferred: $shape !== null,
                notInferredReason: $shape === null ? 'the docblock documents the status but not a body' : null,
                source: 'docblock',
            );

            $set->add($definition);
        }

        foreach ($examples as $code => $example) {
            if ($set->has((int) $code)) {
                continue;
            }
            $decoded = json_decode($example, true);
            $set->add(new ResponseDefinition(
                code: (int) $code,
                shape: json_last_error() === JSON_ERROR_NONE ? $this->shapeFromArray($decoded) : Shape::unknown('example is not JSON'),
                contentType: 'application/json',
                confidence: Confidence::Literal,
                evidence: [new Evidence('docblock', '@papyrus-responseExample ' . $code, Confidence::Literal, 'docblock', (int) $code)],
                example: json_last_error() === JSON_ERROR_NONE ? $decoded : $example,
                source: 'docblock',
            ));
        }

        return $set;
    }

    protected function shapeFromArray(mixed $value): Shape
    {
        if (! is_array($value)) {
            return Shape::unknown('example is not an object');
        }

        if (array_is_list($value)) {
            $first = $value[0] ?? null;

            return Shape::arrayOf($first !== null ? $this->shapeFromArray($first) : Shape::unknown('empty list'));
        }

        $properties = [];
        foreach ($value as $key => $child) {
            $properties[(string) $key] = $this->shapeFromArray($child);
        }

        return Shape::object($properties);
    }

    public function statusText(int $code): string
    {
        return match ($code) {
            200 => 'OK',
            201 => 'Created',
            202 => 'Accepted',
            204 => 'No Content',
            301, 302, 303, 307, 308 => 'Redirect',
            400 => 'Bad Request',
            401 => 'Unauthenticated',
            402 => 'Payment Required',
            403 => 'Forbidden',
            404 => 'Not Found',
            405 => 'Method Not Allowed',
            409 => 'Conflict',
            410 => 'Gone',
            413 => 'Payload Too Large',
            415 => 'Unsupported Media Type',
            419 => 'Page Expired',
            422 => 'Validation Error',
            423 => 'Locked',
            429 => 'Too Many Requests',
            500 => 'Server Error',
            503 => 'Service Unavailable',
            default => 'Response',
        };
    }
}
