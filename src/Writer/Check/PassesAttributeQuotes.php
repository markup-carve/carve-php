<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use Closure;

/**
 * C2-W-088: the repair of a group that loses a smart quote to a quoted attribute shape (`AttributeQuotes`).
 *
 * @internal
 */
trait PassesAttributeQuotes
{
    /**
     * Escapes the quotes in the texts of each such shape and keeps that form where the group reads back. It comes before
     * the authored source and the plain fallback, so a tree and its written source are repaired alike. The step is
     * optional, so it starts only where the budget (C2-W-133) leaves room for the fallback behind it.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $lead
     * @param \MarkupCarve\Carve\Writer\Check\Check $failed The parse that did not read back.
     */
    private function restoreAttributeQuotes(array $group, bool $lead, Check $failed): bool
    {
        return !$this->losesOnlyAttributes($failed->losses, $group) && $this->escapeAttributeQuotes($group, $lead);
    }

    /**
     * The same repair for a group whose passes ended with a loss before that step, as those with a note can.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    public function restoreLostQuotes(array $group, bool $first): void
    {
        $w = $this->w;
        if ($w->lossLog === [] || $w->quotesTried || $w->refused() || $w->exhausted() || $this->losesOnlyAttributes($w->lossLog, $group)) {
            return;
        }
        [$log, $lost, $keys] = [$w->lossLog, $w->lost, $w->lostKeys];
        [$w->lossLog, $w->lost, $w->lostKeys] = [[], [], []];
        if ($this->escapeAttributeQuotes($group, $first && !$w->blankFirst)) {
            $w->plainFallback = null;

            return;
        }
        [$w->lossLog, $w->lost, $w->lostKeys] = [$log, $lost, $keys];
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $lead
     */
    private function escapeAttributeQuotes(array $group, bool $lead): bool
    {
        $this->w->quotesTried = true;
        $texts = (new AttributeQuotes())->texts($group);

        return $texts !== [] && $this->keepsForm($group, $lead, function () use ($texts): void {
            $this->escapeQuotes($texts);
        });
    }

    /**
     * Makes `$change` and keeps the form where the group reads back.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $lead
     * @param \Closure(): void $change
     */
    private function keepsForm(array $group, bool $lead, Closure $change): bool
    {
        if (!$this->roomForRetry()) {
            return false;
        }
        $saved = $this->save();
        $change();
        $this->rewrite($group);
        if ($this->w->exhausted() || !$this->stageBReadsBack($group, $lead)) {
            $this->restore($saved);

            return false;
        }
        $settled = $this->save();
        $this->finishStageBLint($group, $lead);
        if ($this->w->exhausted()) {
            $this->restore($settled);
            $this->w->lintChecked = false;
        }

        return true;
    }

    /**
     * Escapes every quote of each text in place of the brace at its end.
     *
     * @param array<\MarkupCarve\Carve\Writer\Check\Node> $texts
     */
    private function escapeQuotes(array $texts): void
    {
        $missing = [];
        foreach ($texts as $text) {
            $value = $text->value ?? '';
            if (str_ends_with($value, '{')) {
                $this->w->roundState()->removeEscape(new Escape($text, strlen($value) - 1));
            }
            $held = array_fill_keys($this->w->escapesOf($text), true);
            preg_match_all('/["\']/', $value, $quotes, PREG_OFFSET_CAPTURE);
            foreach ($quotes[0] as [, $at]) {
                if (!isset($held[$at])) {
                    $missing[] = new Escape($text, $at);
                }
            }
        }
        $this->w->roundState()->addEscapes($missing);
    }

    /**
     * Whether the last parse holds the group but for attributes. A lost attribute can hide the lost quote it belongs to,
     * so that parse decides.
     *
     * @param list<array{\MarkupCarve\Carve\Writer\Check\Node, string|null}> $losses
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    private function losesOnlyAttributes(array $losses, array $group): bool
    {
        foreach ($losses as [, $field]) {
            if ($field !== 'attrs') {
                return false;
            }
        }

        return $losses !== [] && $this->w->parsed !== null
            && $this->w->roundState()->groupEqual($group, $this->w->parsed->children());
    }
}
