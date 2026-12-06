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
        $this->collect(AttributionPart::split($attribution));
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
            $usable = $part->text !== '' && ($kind !== 'post_id' && $kind !== 'id' || self::digits($part->text));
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
        $leading = $lead !== null && $lead->quoted && $lead->index === 0 && self::digits($lead->text) ? array_shift($this->texts) : null;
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

    private static function digits(string $value): bool
    {
        return $value !== '' && strspn($value, '0123456789') === strlen($value);
    }
}
