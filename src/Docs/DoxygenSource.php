<?php

namespace AhmedTarboush\PapyrusDocs\Docs;

use SimpleXMLElement;

/**
 * DoxygenSource — Doxygen XML as a second documentation source.
 *
 * Some projects describe their API in Doxygen comments that never reach the
 * PHP docblock (a C++ core, a generated header, a companion service). Doxygen
 * XML is read into the same ParsedDoc the docblock parser produces, so every
 * directive the generator already understands — @papyrus-status,
 * @papyrus-response, @papyrus-bodyParam, @papyrus-description — works from
 * either source. A real docblock always wins over Doxygen for the same method.
 */
class DoxygenSource
{
    /** @var array<string, ParsedDoc>|null */
    protected ?array $docs = null;

    public function __construct(protected ?string $path = null)
    {
    }

    public function path(): ?string
    {
        return $this->path ?? config('papyrus.doxygen.path');
    }

    public function enabled(): bool
    {
        $path = $this->path();

        return is_string($path) && $path !== '' && is_dir($path);
    }

    /**
     * Every documented member, keyed by "Class::method".
     *
     * @return array<string, ParsedDoc>
     */
    public function docs(): array
    {
        if ($this->docs !== null) {
            return $this->docs;
        }

        $this->docs = [];

        if (! $this->enabled()) {
            return $this->docs;
        }

        foreach (glob(rtrim((string) $this->path(), '/') . '/*.xml') ?: [] as $file) {
            $xml = @simplexml_load_file($file);
            if (! $xml instanceof SimpleXMLElement) {
                continue;
            }

            foreach ($xml->xpath('//compounddef') ?: [] as $compound) {
                $class = (string) ($compound->compoundname ?? '');
                if ($class === '') {
                    continue;
                }

                foreach ($compound->xpath('.//memberdef[@kind="function"]') ?: [] as $member) {
                    $name = (string) ($member->name ?? '');
                    if ($name === '') {
                        continue;
                    }

                    $this->docs[$class . '::' . $name] = $this->parseMember($member);
                }
            }
        }

        return $this->docs;
    }

    public function for(string $class, string $method): ?ParsedDoc
    {
        return $this->docs()[$class . '::' . $method] ?? null;
    }

    /**
     * The Doxyfile ALIASES needed for Papyrus directives to survive Doxygen.
     */
    public function aliasesSnippet(): string
    {
        return implode("\n", [
            '# Papyrus directives, carried through Doxygen as-is:',
            'ALIASES += papyrus-status{1}="\\papyrus-status \\1"',
            'ALIASES += papyrus-description{1}="\\papyrus-description \\1"',
            'ALIASES += papyrus-response{1}="\\papyrus-response \\1"',
            'ALIASES += papyrus-bodyParam{1}="\\papyrus-bodyParam \\1"',
            'ALIASES += papyrus-queryParam{1}="\\papyrus-queryParam \\1"',
            'ALIASES += papyrus-header{1}="\\papyrus-header \\1"',
            'ALIASES += papyrus-responseExample{1}="\\papyrus-responseExample \\1"',
        ]);
    }

    protected function parseMember(SimpleXMLElement $member): ParsedDoc
    {
        // SimpleXML's ?? treats an element with child elements as unset, so
        // the sections are picked out with xpath instead.
        $brief = $this->text($this->section($member, 'briefdescription'));
        $detailed = $this->text($this->section($member, 'detaileddescription'));

        $summary = trim($brief) !== '' ? trim($brief) : $this->firstSentence($detailed);
        $description = trim($detailed);
        $tags = [];

        foreach ($member->xpath('.//simplesect') ?: [] as $section) {
            $kind = (string) ($section['kind'] ?? '');
            $text = $this->text($section);

            if (in_array($kind, ['par', 'note', 'return'], true)) {
                continue;
            }

            $tags[$kind][] = new TagValue($kind, $text);
        }

        foreach ($member->xpath('.//parameterlist[@kind="param"]/parameteritem') ?: [] as $item) {
            $names = $item->xpath('.//parameternamelist/parametername') ?: [];
            $name = $names !== [] ? trim((string) $names[0]) : '';
            $desc = $this->text($this->section($item, 'parameterdescription'));
            if ($name === '') {
                continue;
            }
            $tags['param'][] = new TagValue('param', $name, $desc);
        }

        // Doxygen does not know Papyrus commands even when they are declared as
        // ALIASES; they survive as text in the description. Read them back.
        $this->extractDirectives($this->raw($this->section($member, 'detaileddescription')), $tags);

        $throws = [];
        foreach ($member->xpath('.//parameterlist[@kind="exception"]/parameteritem') ?: [] as $item) {
            $names = $item->xpath('.//parameternamelist/parametername') ?: [];
            $class = $names !== [] ? trim((string) $names[0]) : '';
            if ($class === '') {
                continue;
            }
            $throws[$class] = $this->text($this->section($item, 'parameterdescription'));
        }

        return new ParsedDoc(
            summary: $summary,
            description: $description,
            tags: $tags,
            throws: $throws,
            raw: trim($summary . "\n" . $description),
            source: 'doxygen',
        );
    }

    /**
     * Pull `\papyrus-status 203`-style directives out of raw Doxygen text.
     *
     * @param  array<string, TagValue[]>  $tags
     */
    protected function extractDirectives(string $raw, array &$tags): void
    {
        if (trim($raw) === '') {
            return;
        }

        preg_match_all('/[\\\\@](papyrus-[A-Za-z]+)[ \t]+([^\n]*)/', $raw, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $name = strtolower($match[1]);
            $value = trim(preg_replace('/\s+/', ' ', $match[2]) ?? '');

            foreach ($tags[$name] ?? [] as $existing) {
                if ($existing->value === $value) {
                    continue 2;
                }
            }

            $tags[$name][] = new TagValue($name, $value);
        }
    }

    protected function section(SimpleXMLElement $member, string $name): ?SimpleXMLElement
    {
        $found = $member->xpath($name);

        return $found === false || $found === [] ? null : $found[0];
    }

    protected function firstSentence(string $text): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }

        $position = strpos($text, '. ');

        return $position === false ? $text : substr($text, 0, $position + 1);
    }

    /**
     * The element's text with its child markup removed but its line structure
     * kept, so directives written on their own line stay separate.
     */
    protected function raw(?SimpleXMLElement $node): string
    {
        if (! $node instanceof SimpleXMLElement) {
            return '';
        }

        $xml = $node->asXML();
        if ($xml === false) {
            return '';
        }

        return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1);
    }

    protected function text(?SimpleXMLElement $node): string
    {
        return trim(preg_replace('/\s+/', ' ', $this->raw($node)) ?? '');
    }
}
