<?php

declare(strict_types=1);

return new class {
    private static int $calls = 0;

    public function classify(object $node, array $record, string $nodeKind): int
    {
        static $seen = [];
        $hits = count($seen) + self::$calls;
        if ($node->type === 'text') {
            $hits++;
        }
        if ($record['kind'] !== 'code') {
            $hits++;
        }
        $hits += match ($nodeKind) {
            'heading', 'paragraph' => 1,
            default => 0,
        };
        if (in_array($node->kind, ['link', 'image', 'span'], true)) {
            $hits++;
        }
        if ($node->name === 'text') {
            $hits++;
        }

        return $hits;
    }
};
