<?php

namespace AhmedTarboush\PapyrusDocs\Docs;

/**
 * ParsedDoc — the single parsed-documentation model.
 *
 * Every doc source (PHP docblocks, Doxygen XML) produces one of these, so the
 * inference layer never has to know where a tag came from.
 */
class ParsedDoc
{
    /**
     * @param  array<string, TagValue[]>  $tags     lowercased tag name => occurrences
     * @param  array<string, string>      $throws   exception class => reason
     */
    public function __construct(
        public readonly string $summary = '',
        public readonly string $description = '',
        public readonly array $tags = [],
        public readonly array $throws = [],
        public readonly string $raw = '',
        public readonly string $source = 'docblock',
    ) {
    }

    public function tag(string $name): ?TagValue
    {
        $tags = $this->tags[strtolower($name)] ?? [];

        return $tags[0] ?? null;
    }

    /** @return TagValue[] */
    public function tags(string $name): array
    {
        return $this->tags[strtolower($name)] ?? [];
    }

    public function has(string $name): bool
    {
        return ! empty($this->tags[strtolower($name)]);
    }

    /** The body of the first block tag with this name (e.g. a response example). */
    public function body(string $name): ?string
    {
        foreach ($this->tags($name) as $tag) {
            if ($tag->body !== null) {
                return $tag->body;
            }
        }

        return null;
    }

    public function group(): ?string
    {
        $tag = $this->tag('group');

        return $tag?->value !== '' && $tag?->value !== null ? $tag->value : null;
    }

    public function isEmpty(): bool
    {
        return $this->summary === '' && $this->description === '' && $this->tags === [];
    }

    public function withTags(array $tags): self
    {
        return new self($this->summary, $this->description, $tags, $this->throws, $this->raw, $this->source);
    }
}
