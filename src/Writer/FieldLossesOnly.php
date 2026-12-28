<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use WeakReference;

/**
 * Whether a write lost nothing but attributes that its reports name. Such a source needs no further look for a loss and
 * no repair.
 *
 * @internal
 */
final class FieldLossesOnly
{
    /**
     * @var string
     */
    private const FIELD = '~^(?:/children/\d+)+/(?:attrs|lang|dir|scope)$~D';

    /**
     * The last tree with such a write.
     *
     * @var \WeakReference<\MarkupCarve\Carve\Ast\Node>|null
     */
    private ?WeakReference $tree = null;

    private string $source = '';

    public function __construct(private readonly CompareSession $compare)
    {
    }

    /**
     * Whether `$read`, the read-back of `$written`, is `$tree` without the attributes that the reports name.
     */
    public function in(Node $tree, WriteResult $written, Node $read): bool
    {
        $lost = [];
        foreach ($written->diagnostics as $entry) {
            if ($entry->code->value !== 'field-unspellable' || preg_match(self::FIELD, (string)$entry->path) !== 1) {
                return false;
            }
            $path = (string)$entry->path;
            $lost[$path] = true;
            while (($path = substr($path, 0, (int)strrpos($path, '/'))) !== '' && !isset($lost[$path])) {
                $lost[$path] = false;
            }
        }
        if ($lost === [] || !$this->compare->prints()->provenBeside($read, $tree, $lost)) {
            return false;
        }
        [$this->tree, $this->source] = [WeakReference::create($tree), $written->source];

        return true;
    }

    /**
     * Whether `in()` held for `$tree` and the source of `$written`.
     */
    public function covers(Node $tree, WriteResult $written): bool
    {
        return $this->tree?->get() === $tree && $this->source === $written->source;
    }
}
