<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use JsonException;
use MarkupCarve\Carve\Generated\Tables;
use stdClass;
use function count;
use function is_string;
use function strcspn;
use function strlen;

/**
 * JSON of whole trees. PHP reads and writes 512 levels by default, and `json_decode()` stops at about 1,660 nested
 * nodes whatever depth it is given ("Syntax error"), while an include chain or snippet copies nest deeper.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 *
 * @internal
 */
final class DeepJson
{
    /**
     * The levels a tree takes: three JSON levels per tree level at
     * most (object, slot list, a wrapper such as `caption`), the blocks of 17 files (C2-A-171) and the inlines of 17
     * snippet levels.
     *
     * @var int
     */
    public const TREE_DEPTH = 3 * (Tables::BLOCK_DEPTH + Tables::INLINE_DEPTH + 8) * (Tables::INCLUDE_DEPTH + 1);

    /**
     * The depth of every `json_encode()` and `json_decode()` that can hold a tree, with room for the envelope, patch or
     * result around it. `json_encode()` recurses in C and runs out of an 8 MB stack at about 22,500.
     *
     * @var int
     */
    public const DEPTH = self::TREE_DEPTH + 16;

    /**
     * Levels one `json_decode()` call reads for certain.
     *
     * @var int
     */
    private const PIECE = 1000;

    /**
     * `json_decode()` for a text that can hold a tree.
     *
     * @throws \JsonException
     *
     * @return \stdClass|array<array-key, Json>|string|float|int|bool|null
     */
    public static function decode(
        string $json,
        bool $associative = false,
        int $depth = self::DEPTH,
    ): stdClass|array|string|float|int|bool|null {
        try {
            /** @var Json $value */
            $value = json_decode($json, $associative, max(1, $depth), JSON_THROW_ON_ERROR);

            return $value;
        } catch (JsonException $e) {
            if ($e->getCode() !== JSON_ERROR_SYNTAX || strlen($json) <= 2 * self::PIECE) {
                throw $e;
            }

            return (new self($json, $associative, $depth))->pieces($e);
        }
    }

    /**
     * `json_encode()` for a value that can hold a tree. A float keeps the shortest digits that read back whatever the ini
     * setting `serialize_precision` is: TreeNumbers refuses any longer spelling.
     */
    public static function encode(mixed $value, int $flags = 0): string|false
    {
        $precision = (string)ini_get('serialize_precision');
        if ($precision === '-1') {
            return json_encode($value, $flags, self::DEPTH);
        }
        ini_set('serialize_precision', '-1');
        try {
            return json_encode($value, $flags, self::DEPTH);
        } finally {
            ini_set('serialize_precision', $precision);
        }
    }

    /**
     * The values read so far of the containers nested deeper than one piece, by the string that stands for each.
     *
     * @var array<string, \stdClass|array<array-key, Json>>
     */
    private array $values = [];

    private readonly string $mark;

    private int $read = 0;

    private function __construct(private readonly string $json, private readonly bool $associative, private readonly int $depth)
    {
        // Random, so no string of the text decodes to one, not even through its escapes.
        $this->mark = bin2hex(random_bytes(16)) . '-';
    }

    /**
     * Reads the text from the inside out: a container nested deeper than one piece is decoded with a string in place of
     * each deep member, which then takes its value.
     *
     * @throws \JsonException
     *
     * @return \stdClass|array<array-key, Json>|string|float|int|bool|null
     */
    private function pieces(JsonException $refusal): stdClass|array|string|float|int|bool|null
    {
        $open = [new DeepJsonContainer(0)];
        $length = strlen($this->json);
        for ($at = strcspn($this->json, '"[]{}'); $at < $length; $at += strcspn($this->json, '"[]{}', $at)) {
            $char = $this->json[$at];
            if ($char === '"') {
                $at = $this->afterString($at);

                continue;
            }
            if ($char === '[' || $char === '{') {
                $open[] = new DeepJsonContainer($at, 1);
                if (count($open) - 1 > $this->depth) {
                    throw new JsonException('Maximum stack depth exceeded', JSON_ERROR_DEPTH);
                }
                $at++;

                continue;
            }
            $at++;
            $closed = array_pop($open);
            $parent = $open[count($open) - 1] ?? throw $refusal;
            if ($closed->levels > self::PIECE) {
                if (($this->json[$at + strspn($this->json, " \t\r\n", $at)] ?? '') === ':') {
                    // The string would stand as a key.
                    throw $refusal;
                }
                $held = $this->held($closed->text . substr($this->json, $closed->from, $at - $closed->from));
                $parent->text .= substr($this->json, $parent->from, $closed->start - $parent->from) . '"' . $held . '"';
                $parent->from = $at;
            }
            $parent->levels = max($parent->levels, $closed->levels + 1);
        }
        if (count($open) !== 1 || $this->values === []) {
            throw $refusal;
        }
        /** @var Json $root */
        $root = json_decode($open[0]->text . substr($this->json, $open[0]->from), $this->associative, self::DEPTH, JSON_THROW_ON_ERROR);

        return is_string($root) ? $this->values[$root] ?? $root : $root;
    }

    private function afterString(int $at): int
    {
        for ($at++;; $at += 2) {
            $at += strcspn($this->json, '"\\', $at);
            if (($this->json[$at] ?? '"') === '"') {
                return $at + 1;
            }
        }
    }

    /**
     * Decodes one container and keeps it under the string returned.
     */
    private function held(string $json): string
    {
        /** @var \stdClass|array<array-key, Json> $value A container. */
        $value = json_decode($json, $this->associative, self::DEPTH, JSON_THROW_ON_ERROR);
        /** @var array<array-key, Json> $members */
        $members = $value instanceof stdClass ? get_object_vars($value) : $value;
        foreach ($members as $key => $member) {
            if (!is_string($member) || !isset($this->values[$member])) {
                continue;
            }
            $members[$key] = $this->values[$member];
            unset($this->values[$member]);
        }
        $name = $this->mark . ++$this->read;
        $this->values[$name] = $value instanceof stdClass ? (object)$members : $members;

        return $name;
    }
}
