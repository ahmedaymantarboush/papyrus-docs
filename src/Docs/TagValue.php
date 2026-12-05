<?php

namespace AhmedTarboush\PapyrusDocs\Docs;

/**
 * TagValue — one docblock tag occurrence.
 */
class TagValue
{
    public function __construct(
        public readonly string $name,
        public readonly string $value = '',
        public readonly string $description = '',
        public readonly int $line = 0,
        public readonly ?string $body = null,
    ) {
    }

    /** All whitespace-separated tokens of value + description. */
    public function tokens(): array
    {
        $all = trim($this->value . ' ' . $this->description);

        return $all === '' ? [] : preg_split('/\s+/', $all);
    }

    public function token(int $index): ?string
    {
        return $this->tokens()[$index] ?? null;
    }

    /** Everything after the first $count tokens. */
    public function rest(int $count): string
    {
        return implode(' ', array_slice($this->tokens(), $count));
    }

    public function toArray(): array
    {
        return [
            'name'        => $this->name,
            'value'       => $this->value,
            'description' => $this->description,
            'line'        => $this->line,
            'body'        => $this->body,
        ];
    }
}
