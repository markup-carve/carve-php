<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Ast\AstVersion;

/**
 * The AST envelope JSON of a document in the encoder's array form: the document with its AST version and extension
 * declarations lifted beside it.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final readonly class Envelope
{
    /**
     * @param array<string, DecodedValue> $document
     */
    public function json(array $document): string
    {
        $envelope = ['astVersion' => $document['astVersion'] ?? AstVersion::CURRENT, 'document' => $document];
        if (isset($document['extensions'])) {
            $envelope['extensions'] = $document['extensions'];
        }

        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

        return (new TreeNumbers())->shortest(json_encode($envelope, $flags, DeepJson::DEPTH));
    }
}
