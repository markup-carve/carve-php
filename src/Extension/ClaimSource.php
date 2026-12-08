<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * C2-X-024: the source record of a claimed core node, which the extension node keeps for the writer.
 */
final readonly class ClaimSource
{
    /**
     * @param \MarkupCarve\Carve\Extension\ClaimForm $form
     * @param string $name
     * @param string $body The div body, the fence content or the inline content as source text.
     * @param string|null $title The div title as source text.
     * @param string|null $groupLabel The tabs group label.
     */
    public function __construct(
        public ClaimForm $form,
        public string $name,
        public string $body,
        public ?string $title = null,
        public ?string $groupLabel = null,
    ) {
    }

    /**
     * @internal The engine reads the record of a claimed node.
     *
     * @param array<string, string> $record
     */
    public static function fromRecord(array $record): self
    {
        return new self(
            ClaimForm::from($record['form'] ?? 'div'),
            $record['name'] ?? '',
            $record['body'] ?? '',
            $record['title'] ?? null,
            $record['groupLabel'] ?? null,
        );
    }

    /**
     * The record as the AST `source` field writes it.
     *
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return array_filter(
            [
                'form' => $this->form->value,
                'name' => $this->name,
                'body' => $this->body,
                'title' => $this->title,
                'groupLabel' => $this->groupLabel,
            ],
            static fn (?string $value): bool => $value !== null,
        );
    }
}
