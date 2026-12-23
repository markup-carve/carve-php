<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Inline\Chars;

/**
 * The link keys a content of the document is parsed again with (C2-I-072, C2-I-074).
 *
 * @internal
 */
final readonly class DocumentKeys
{
    /**
     * @var string
     */
    private const LETTERS = 'xqzjkvwybfghmpucldrnsioate0123456789XQZJKVWYBFGHMPUCLDRNSIOATE';

    /**
     * @var array<string, true> The folded keys.
     */
    public array $keys;

    /**
     * Stands for the first percent sign of a comment. No key holds it where a comment may start, so it completes none,
     * unless the keys take every letter.
     */
    public string $letter;

    /**
     * Whether a key holds a line comment behind other percent signs.
     */
    public bool $holdsLaterComment;

    public function __construct(Document $document)
    {
        $keys = [];
        $percentKeys = [];
        $laterComment = false;
        foreach ($document->children as $node) {
            // C2-I-078: a key that starts with an at-sign forms no reference.
            if (!$node instanceof LinkReferenceDefinition || $node->key === '' || $node->key[0] === '@') {
                continue;
            }
            $key = Chars::fold($node->key);
            $keys[$key] = true;
            if (str_contains($key, '%')) {
                $percentKeys[] = $key;
                $laterComment = $laterComment || preg_match('/%%.*(?:[ \t]|\xC2\xA0)%%/', $key) === 1;
            }
        }
        $this->holdsLaterComment = $laterComment;
        $free = self::LETTERS;
        foreach ($percentKeys as $key) {
            $free = $this->freeLetters($free, $key);
        }
        $this->letter = $free[0] ?? self::LETTERS[0];
        $this->keys = $keys;
    }

    /**
     * The letters that a key does not hold before a percent sign where a comment may start.
     */
    private function freeLetters(string $letters, string $key): string
    {
        $free = '';
        foreach ($letters === '' ? [] : str_split($letters) as $letter) {
            $taken = str_starts_with($key, $letter . '%') || str_contains($key, " {$letter}%")
                || str_contains($key, "\u{A0}{$letter}%");
            $free .= $taken ? '' : $letter;
        }

        return $free;
    }
}
