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
     */
    public static function decode(string $json, bool $associative = false, int $depth = self::DEPTH): mixed
    {
        try {
            return json_decode($json, $associative, max(1, $depth), JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            if ($e->getCode() !== JSON_ERROR_SYNTAX || strlen($json) <= 2 * self::PIECE) {
                throw $e;
            }

            return (new self($json, $associative, $depth))->pieces($e);
        }
    }

    /**
     * The values read so far of the containers nested deeper than one piece, by the string that stands for each.
     *
     * @var array<string, mixed>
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
     */
    private function pieces(JsonException $refusal): mixed
    {
        // Of the text and each open container: its start, the offset its rest is taken from, its text up to there with the
        // strings put in, and the levels below it.
        $open = [[0, 0, '', 0]];
        $length = strlen($this->json);
        for ($at = strcspn($this->json, '"[]{}'); $at < $length; $at += strcspn($this->json, '"[]{}', $at)) {
            $char = $this->json[$at];
            if ($char === '"') {
                $at = $this->afterString($at);

                continue;
            }
            if ($char === '[' || $char === '{') {
                $open[] = [$at, $at, '', 1];
                if (count($open) - 1 > $this->depth) {
                    throw new JsonException('Maximum stack depth exceeded', JSON_ERROR_DEPTH);
                }
                $at++;

                continue;
            }
            $at++;
            [$start, $from, $text, $levels] = array_pop($open);
            $parent = array_key_last($open) ?? throw $refusal;
            if ($levels > self::PIECE) {
                if (($this->json[$at + strspn($this->json, " \t\r\n", $at)] ?? '') === ':') {
                    // The string would stand as a key.
                    throw $refusal;
                }
                $held = $this->held($text . substr($this->json, $from, $at - $from));
                $open[$parent][2] .= substr($this->json, $open[$parent][1], $start - $open[$parent][1]) . '"' . $held . '"';
                $open[$parent][1] = $at;
            }
            $open[$parent][3] = max($open[$parent][3], $levels + 1);
        }
        if (count($open) !== 1 || $this->values === []) {
            throw $refusal;
        }
        $root = json_decode($open[0][2] . substr($this->json, $open[0][1]), $this->associative, self::DEPTH, JSON_THROW_ON_ERROR);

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
        $value = json_decode($json, $this->associative, self::DEPTH, JSON_THROW_ON_ERROR);
        $members = $value instanceof stdClass ? get_object_vars($value) : (array)$value;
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
