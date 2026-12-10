<?php

declare(strict_types=1);

/** Emits a typed, single-child path-copy method for a generated node kind. */
final readonly class ApiChildMethod
{
    public function __construct(private string $listType, private bool $nullable)
    {
        if (!str_starts_with($listType, 'list<') || !str_ends_with($listType, '>')) {
            throw new InvalidArgumentException('A node child slot must be a typed list');
        }
    }

    public function emit(): string
    {
        $type = substr($this->listType, 5, -1);
        $children = $this->nullable ? '$this->children ?? []' : '$this->children';

        return "\n    public function withChild(int \$index, $type \$child): self\n"
            . "    {\n"
            . "        \$children = $children;\n"
            . "        if (!array_key_exists(\$index, \$children)) {\n"
            . "            throw new \\OutOfBoundsException('Child index is out of range');\n"
            . "        }\n"
            . "        \$children[\$index] = \$child;\n\n"
            . "        return \$this->withChildren(\$children);\n"
            . "    }\n";
    }
}
