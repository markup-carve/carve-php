<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Bbcode;

/**
 * The quote attribution reading of the 0.1 BBCode importer (carve#3341): a `name (date) #id` caption, and the fields it
 * leaves out, in source order.
 *
 * @internal
 */
final class QuoteAttribution
{
    /**
     * @var array
     */
    /**
     * @var array<string, string>
     */
    private const KNOWN = ['name' => 'name', 'author' => 'name', 'post_id' => 'post_id', 'id' => 'id', 'date' => 'date', 'time' => 'time'];

    /**
     * @var string
     */
    private const KEY = '/\G[A-Za-z_][A-Za-z0-9_-]*=/';

    /**
     * ASCII whitespace only, so every engine splits an attribution at the same places.
     *
     * @var string
     */
    private const SPACE = " \t\n\r\f";

    /**
     * The first usable field of each known kind.
     *
     * @var array<string, \MarkupCarve\Carve\Import\Bbcode\AttributionPart>
     */
    private array $first = [];

    /**
     * @var array<int, \MarkupCarve\Carve\Import\Bbcode\AttributionPart>
     */
    private array $texts = [];

    /**
     * @var array<int, \MarkupCarve\Carve\Import\Bbcode\DroppedField>
     */
    private array $drops = [];

    public readonly string $caption;

    /**
     * @var array<int, \MarkupCarve\Carve\Import\Bbcode\DroppedField>
     */
    public readonly array $dropped;

    public function __construct(string $attribution)
    {
        $this->collect($this->split($attribution));
        $id = $this->id();
        $text = implode(' ', array_map(static fn (AttributionPart $part): string => $part->text, $this->texts));
        $vbulletinId = null;
        if ($id === null && preg_match('/\A([\s\S]+);([0-9]+)\z/u', $text, $match) === 1) {
            $text = $match[1];
            $id = $vbulletinId = $match[2];
        }
        $name = isset($this->first['name']) ? $this->first['name']->text : $text;
        if (isset($this->first['name'])) {
            $this->dropUnnamed($vbulletinId);
        }
        $date = $this->date();
        $parts = array_filter(
            [$name, $date !== null ? '(' . $date . ')' : '', $id !== null ? '#' . $id : ''],
            static fn (string $part): bool => $part !== '',
        );
        $this->caption = implode(' ', $parts);
        usort($this->drops, static fn (DroppedField $a, DroppedField $b): int => $a->index <=> $b->index);
        $this->dropped = $this->drops;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Import\Bbcode\AttributionPart> $parts
     */
    private function collect(array $parts): void
    {
        foreach ($parts as $part) {
            if ($part->key === null) {
                if ($part->text !== '') {
                    $this->texts[] = $part;
                }

                continue;
            }
            $kind = self::KNOWN[strtolower($part->key)] ?? null;
            $usable = $part->text !== '' && ($kind !== 'post_id' && $kind !== 'id' || $this->digits($part->text));
            if ($kind === null || !$usable || isset($this->first[$kind])) {
                $this->dropField($part);
            } else {
                $this->first[$kind] = $part;
            }
        }
    }

    private function dropField(AttributionPart $part): void
    {
        $this->drops[] = new DroppedField((string)$part->key, false, $part->index);
    }

    /**
     * `post_id` outranks `id`, which outranks a leading quoted number; a leading number a field outranks is dropped as `id`.
     */
    private function id(): ?string
    {
        $lead = $this->texts[0] ?? null;
        $leading = $lead !== null && $lead->quoted && $lead->index === 0 && $this->digits($lead->text) ? array_shift($this->texts) : null;
        $postId = $this->first['post_id'] ?? null;
        $id = $this->first['id'] ?? null;
        if ($leading !== null && ($postId !== null || $id !== null)) {
            $this->drops[] = new DroppedField('id', false, $leading->index);
        }
        if ($postId !== null) {
            if ($id !== null) {
                $this->dropField($id);
            }

            return $postId->text;
        }

        return $id->text ?? $leading?->text;
    }

    /**
     * With a `name=` field, the other texts are dropped; adjacent bare words count as one.
     */
    private function dropUnnamed(?string $vbulletinId): void
    {
        $fields = [];
        $indexes = [];
        $previous = null;
        foreach ($this->texts as $part) {
            $last = count($fields) - 1;
            if (!$part->quoted && $previous !== null && !$previous->quoted && $previous->index + 1 === $part->index) {
                $fields[$last] .= ' ' . $part->text;
            } else {
                $fields[] = $part->text;
                $indexes[] = $part->index;
            }
            $previous = $part;
        }
        $last = count($fields) - 1;
        if ($vbulletinId !== null && $last >= 0) {
            $fields[$last] = substr($fields[$last], 0, -strlen($vbulletinId) - 1);
        }
        foreach ($fields as $at => $field) {
            if ($field !== '') {
                $this->drops[] = new DroppedField($field, true, $indexes[$at]);
            }
        }
    }

    /**
     * A Unix `time` gives the date and outranks `date`; any other `time` follows the date.
     */
    private function date(): ?string
    {
        $date = $this->first['date'] ?? null;
        $time = $this->first['time'] ?? null;
        if ($time === null) {
            return $date?->text;
        }
        if (preg_match('/\A[0-9]{9,11}\z/', $time->text) !== 1) {
            return $date !== null ? $date->text . ' ' . $time->text : $time->text;
        }
        if ($date !== null) {
            $this->dropField($date);
        }

        return gmdate('Y-m-d', (int)$time->text);
    }

    private function digits(string $value): bool
    {
        return $value !== '' && strspn($value, '0123456789') === strlen($value);
    }

    /**
     * @return array<int, \MarkupCarve\Carve\Import\Bbcode\AttributionPart>
     */
    private function split(string $text): array
    {
        $parts = [];
        $length = strlen($text);
        for ($at = 0; $at < $length;) {
            if (str_contains(self::SPACE, $text[$at])) {
                $at++;

                continue;
            }
            [$parts[], $at] = $this->at($text, $at, count($parts));
        }

        return $parts;
    }

    /**
     * @return array{\MarkupCarve\Carve\Import\Bbcode\AttributionPart, int}
     */
    private function at(string $text, int $at, int $index): array
    {
        if (preg_match(self::KEY, $text, $key, 0, $at) === 1) {
            $from = $at + strlen($key[0]);
            $close = $this->quotedEnd($text, $from);
            if ($close === null) {
                $to = $from + strcspn($text, self::SPACE, $from);

                return [new AttributionPart(substr($key[0], 0, -1), substr($text, $from, $to - $from), false, $index), $to];
            }

            return [new AttributionPart(substr($key[0], 0, -1), substr($text, $from + 1, $close - $from - 1), false, $index), $close + 1];
        }
        $close = $this->quotedEnd($text, $at);
        if ($close !== null) {
            return [new AttributionPart(null, substr($text, $at + 1, $close - $at - 1), true, $index), $close + 1];
        }
        $to = $at + strcspn($text, self::SPACE, $at);

        return [new AttributionPart(null, substr($text, $at, $to - $at), false, $index), $to];
    }

    private function quotedEnd(string $text, int $from): ?int
    {
        $quote = $text[$from] ?? '';
        if ($quote !== '"' && $quote !== "'") {
            return null;
        }
        $close = strpos($text, $quote, $from + 1);

        return $close === false ? null : $close;
    }
}
