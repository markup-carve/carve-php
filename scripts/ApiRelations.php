<?php

declare(strict_types=1);

final class ApiRelations
{
    /**
     * @param string $name
@param array<string, scalar|array|null> $schema
     */
    public function __construct(private readonly string $name, private readonly array $schema)
    {
    }

    public function emit(): string
    {
        $body = $this->dependencies();
        $special = $this->specific();
        if ($body === '' && $special === '') {
            return '';
        }

        return "\n    private function validateRelations(): void\n    {\n" . $body . $special . "    }\n";
    }

    /**
     * The condition under which a paragraph's relations can fail: each rule reads its caption or its role first.
     */
    public function trigger(): ?string
    {
        if ($this->name !== 'Paragraph') {
            return null;
        }
        $fields = array_unique([...array_keys($this->schema['dependentRequired'] ?? []), 'role']);

        return implode(' || ', array_map(static fn (string $field): string => "\$$field !== null", $fields));
    }

    private function dependencies(): string
    {
        $body = '';
        $dependencies = $this->schema['dependentRequired'] ?? [];
        $anchor = array_key_first($dependencies);
        foreach ($dependencies as $field => $required) {
            foreach ($required as $other) {
                if ($field !== $anchor && $other !== $anchor && in_array($other, $dependencies[$anchor] ?? [], true)) {
                    continue;
                }
                $body .= "        if (\$this->$field !== null && \$this->$other === null) {\n"
                    . "            throw new \\MarkupCarve\\Carve\\Ast\\CarveNodeError(self::class, '$other', 'Missing $other for $field');\n        }\n";
            }
        }

        return $body;
    }

    private function specific(): string
    {
        if ($this->name === 'IncludeNode' && isset($this->schema['if'], $this->schema['then'])) {
            return $this->includeRules();
        }
        if (!isset($this->schema['allOf']) || $this->schema['allOf'] === []) {
            return '';
        }

        return match ($this->name) {
            'Image' => $this->imageRules(),
            'Math' => $this->mathRules(),
            'InlineExtension' => $this->inlineExtensionRules(),
            'Paragraph' => $this->paragraphRules(),
            'BlockExtension' => $this->blockExtensionRules(),
            default => throw new RuntimeException("Unsupported cross-field schema in {$this->name}"),
        };
    }

    private function includeRules(): string
    {
        return <<<'PHP'
        if ($this->caption !== null && ($this->options === null || $this->options->code === null)) {
            throw new \MarkupCarve\Carve\Ast\CarveNodeError(self::class, 'options', 'A captioned include requires a code option');
        }
PHP
            . "\n";
    }

    private function imageRules(): string
    {
        return <<<'PHP'
        if (($this->decorative === true && $this->alt !== null)
            || ($this->alt === null && $this->decorative === false)) {
            throw new \MarkupCarve\Carve\Ast\CarveNodeError(self::class, 'alt', 'Image alt and decorative are inconsistent');
        }
PHP
            . "\n";
    }

    private function mathRules(): string
    {
        return <<<'PHP'
        if (!$this->display && ($this->number !== null || $this->numberPrefix !== null)) {
            throw new \MarkupCarve\Carve\Ast\CarveNodeError(self::class, 'number', 'Inline math cannot have a number');
        }
PHP
            . "\n";
    }

    private function inlineExtensionRules(): string
    {
        return <<<'PHP'
        if (str_contains($this->name, '.') && ($this->fallback === null || $this->version === null)) {
            throw new \MarkupCarve\Carve\Ast\CarveNodeError(self::class, 'fallback', 'Namespaced extension requires fallback and version');
        }
PHP
            . "\n";
    }

    private function paragraphRules(): string
    {
        return <<<'PHP'
        if ($this->role !== null) {
            $count = 0;
            foreach ($this->children as $child) {
                $primary = $this->role === \MarkupCarve\Carve\Ast\Enum\ParagraphRole::Image
                    ? $child instanceof Image
                    : ($child instanceof Math && $child->display);
                if ($primary) {
                    ++$count;
                } elseif (!$child instanceof SoftBreak && !$child instanceof Comment) {
                    throw new \MarkupCarve\Carve\Ast\CarveNodeError(self::class, 'children', 'Invalid paragraph role child');
                }
            }
            if ($count !== 1) {
                throw new \MarkupCarve\Carve\Ast\CarveNodeError(self::class, 'children', 'Paragraph role requires one primary child');
            }
        }
PHP
            . "\n";
    }

    private function blockExtensionRules(): string
    {
        return <<<'PHP'
        if ($this->name === 'carve.tabs' || $this->name === 'carve.tab') {
            if ($this->version !== '1' || $this->children !== [] || $this->slots === null
                || ($this->props !== null && !$this->props->isEmptyObject())) {
                throw new \MarkupCarve\Carve\Ast\CarveNodeError(self::class, '', 'Invalid tabs extension');
            }
            $slots = $this->slots->items;
            if ($this->name === 'carve.tabs') {
                if ($this->source !== null && ($this->source->form !== \MarkupCarve\Carve\Ast\Enum\BlockExtensionForm::Div || $this->source->name !== 'tabs')) {
                    throw new \MarkupCarve\Carve\Ast\CarveNodeError(self::class, 'source', 'Invalid tabs source');
                }
                if (array_keys($slots) !== ['tabs'] || $slots['tabs'] === []) {
                    throw new \MarkupCarve\Carve\Ast\CarveNodeError(self::class, 'slots', 'Tabs need a nonempty tabs slot');
                }
                foreach ($slots['tabs'] as $tab) {
                    if (!$tab instanceof BlockExtension || $tab->name !== 'carve.tab') {
                        throw new \MarkupCarve\Carve\Ast\CarveNodeError(self::class, 'slots', 'Tabs slot contains a non-tab');
                    }
                }
            } else {
                if ($this->source !== null && ($this->source->form !== \MarkupCarve\Carve\Ast\Enum\BlockExtensionForm::Div || $this->source->name !== 'tab')) {
                    throw new \MarkupCarve\Carve\Ast\CarveNodeError(self::class, 'source', 'Invalid tab source');
                }
                if (!isset($slots['body']) || array_diff(array_keys($slots), ['body', 'title']) !== []) {
                    throw new \MarkupCarve\Carve\Ast\CarveNodeError(self::class, 'slots', 'Tab needs body slot');
                }
            }
        }
PHP
            . "\n";
    }
}
