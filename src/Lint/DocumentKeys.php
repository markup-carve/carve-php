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
     * @var array<string, true> The folded keys.
     */
    public array $keys;

    /**
     * Stands for the first percent sign of a comment. No key holds it before a percent sign, so it completes none; empty
     * where every candidate is taken.
     */
    public string $letter;

    /**
     * Whether a key holds a line comment behind other percent signs.
     */
    public bool $holdsLaterComment;

    public bool $holdsBar;

    public function __construct(Document $document)
    {
        $keys = [];
        $taken = [];
        $laterComment = false;
        $bar = false;
        foreach ($document->children as $node) {
            if (!$node instanceof LinkReferenceDefinition) {
                continue;
            }
            $key = Chars::fold($node->key);
            $keys[$key] = true;
            $bar = $bar || str_contains($key, '|');
            if (str_contains($key, '%')) {
                preg_match_all('/[a-z0-9](?=%)/', $key, $letters);
                $taken += array_fill_keys($letters[0], '');
                $laterComment = $laterComment || preg_match('/%%.*(?:[ \t]|\xC2\xA0)%%/s', $key) === 1;
            }
        }
        $this->keys = $keys;
        $this->letter = strtr('xqzjkvwybfghmpucldrnsioate0123456789', $taken)[0] ?? '';
        $this->holdsLaterComment = $laterComment;
        $this->holdsBar = $bar;
    }
}
