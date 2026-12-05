<?php

namespace AhmedTarboush\PapyrusDocs\Docs;

use phpDocumentor\Reflection\DocBlockFactory;

/**
 * DocBlockParser — one parse per docblock.
 *
 * Replaces the six independent regex passes the generator used to run over the
 * same comment. Summary and description come from phpDocumentor (with a
 * tolerant fallback so a malformed tag can never cost us the title), and every
 * tag — including the Papyrus directives and their block form — comes out of a
 * single line pass.
 */
class DocBlockParser
{
    protected ?DocBlockFactory $factory = null;

    /** Tags whose content is captured as a block until the matching -end tag. */
    protected const BLOCK_TAGS = [
        'papyrus-responseexample',
        'papyrus-description',
        'papyrus-responseexample-start',
        'papyrus-description-start',
    ];

    public function parse(?string $comment, string $source = 'docblock'): ParsedDoc
    {
        if ($comment === null || trim($comment) === '') {
            return new ParsedDoc(source: $source);
        }

        $lines = $this->cleanLines($comment);

        [$summary, $description] = $this->summaryAndDescription($comment, $lines);
        [$tags, $throws] = $this->tags($lines);

        return new ParsedDoc($summary, $description, $tags, $throws, $comment, $source);
    }

    /**
     * Strip the comment delimiters and the leading `*` of every line.
     *
     * @return array<int, array{0: string, 1: int}>
     */
    protected function cleanLines(string $comment): array
    {
        $raw = preg_replace('#^\s*/\*\*?#', '', $comment) ?? $comment;
        $raw = preg_replace('#\*/\s*$#', '', $raw) ?? $raw;

        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $index => $line) {
            $lines[] = [preg_replace('/^\s*\*\s?/', '', $line) ?? $line, $index + 1];
        }

        return $lines;
    }

    /**
     * Summary and description, preferring phpDocumentor's formatting but never
     * losing the text when it refuses the comment.
     *
     * @return array{0: string, 1: string}
     */
    protected function summaryAndDescription(string $comment, array $lines): array
    {
        try {
            $this->factory ??= DocBlockFactory::createInstance();
            $docBlock = $this->factory->create($comment);

            return [trim($docBlock->getSummary()), trim((string) $docBlock->getDescription())];
        } catch (\Throwable $e) {
            return $this->fallbackSummaryAndDescription($lines);
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function fallbackSummaryAndDescription(array $lines): array
    {
        $body = [];
        foreach ($lines as [$line]) {
            if (str_starts_with(ltrim($line), '@')) {
                break;
            }
            $body[] = rtrim($line);
        }

        while ($body !== [] && trim($body[0]) === '') {
            array_shift($body);
        }
        while ($body !== [] && trim((string) end($body)) === '') {
            array_pop($body);
        }

        if ($body === []) {
            return ['', ''];
        }

        $summary = trim($body[0]);
        $description = trim(implode("\n", array_slice($body, 1)));

        return [$summary, $description];
    }

    /**
     * One pass over the docblock lines, producing every tag and the throws map.
     *
     * @return array{0: array<string, TagValue[]>, 1: array<string, string>}
     */
    protected function tags(array $lines): array
    {
        $tags = [];
        $throws = [];
        $blockName = null;
        $blockValue = '';
        $blockLine = 0;
        $blockBody = [];

        foreach ($lines as [$line, $number]) {
            $trimmed = ltrim($line);

            if ($blockName !== null) {
                $end = '@' . $blockName . '-end';
                if (strcasecmp(rtrim($trimmed), $end) === 0) {
                    $tags[$blockName][] = new TagValue($blockName, $blockValue, '', $blockLine, rtrim(implode("\n", $blockBody)));
                    $blockName = null;
                    $blockBody = [];
                    continue;
                }
                $blockBody[] = $line;
                continue;
            }

            if (! preg_match('/^@([\w\\\\-]+)\s*(.*)$/', $trimmed, $match)) {
                continue;
            }

            $name = strtolower($match[1]);
            $rest = trim($match[2]);

            if (in_array($name, ['papyrus-responseexample-start', 'papyrus-description-start'], true)) {
                $blockName = str_replace('-start', '', $name);
                $blockValue = $rest;
                $blockLine = $number;
                continue;
            }

            $value = '';
            $description = $rest;
            if ($rest !== '') {
                $parts = preg_split('/\s+/', $rest, 2);
                $value = $parts[0];
                $description = $parts[1] ?? '';
            }

            $tags[$name][] = new TagValue($name, $value, $description, $number);

            if ($name === 'throws' && $value !== '') {
                $throws[ltrim($value, '\\')] = $description;
            }
        }

        return [$tags, $throws];
    }
}
