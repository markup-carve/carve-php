<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use Closure;

/**
 * @internal
 */
final class TextRunEmitter
{
    public function __construct(private Context $context)
    {
    }

    /**
     * @param list<\MarkupCarve\Carve\Lint\TextRunRecord> $runs
     * @param \Closure(string, null, int, int): bool $needed
     * @param \Closure(\MarkupCarve\Carve\Lint\TextRunRecord): void $emit
     */
    public function emit(array $runs, Closure $needed, Closure $emit): void
    {
        $groups = [];
        $selected = [];
        $source = $this->context->source;
        $templates = str_contains($source, '{{');
        foreach ($runs as $run) {
            $active = $needed('text_run', null, $run->start, $run->end);
            if (!$active && !$templates) {
                continue;
            }
            $text = substr($source, $run->start, $run->end - $run->start);
            if (str_contains($text, '{') || ($templates && str_contains($text, '}}'))) {
                $path = $run->path;
                while ($run->leaf === 'paragraph' && $path !== '' && ($this->context->nodeTypes[$path] ?? '') !== 'paragraph') {
                    $path = Support::parent($path) ?? '';
                }
                $group = $groups[$path ?: $run->path] ??= new TemplateGroup();
                $group->add($run, $text);
            } else {
                $run->template_text = $run->text = $text;
            }
            if ($active) {
                $selected[] = $run;
            }
        }
        foreach ($groups as $group) {
            $group->finish();
        }
        foreach ($selected as $run) {
            $emit($run);
        }
    }
}
