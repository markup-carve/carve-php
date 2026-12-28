<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Writer\NodeKeys;
use MarkupCarve\Carve\Writer\PlanSession;
use PHPUnit\Framework\TestCase;

/**
 * An extension with a closure cannot be serialized. The memo keys of a write name it by its identity and everything
 * beside it by content: the trees and layouts a write probes are freed while the memo lives, and PHP reuses their ids.
 */
final class MemoKeyIdentityTest extends TestCase
{
    public function testAFreedTreeDoesNotLendItsKeyToTheNextOne(): void
    {
        $keys = new NodeKeys();
        $options = ['extensions' => [$this->extension(static fn (): null => null)]];
        $seen = [];
        foreach (['a', 'b', 'c'] as $value) {
            $tree = new Document([new Paragraph([new Text($value)])]);
            $seen[spl_object_id($tree)][PlanSession::key([$tree, $options], $keys)] = true;
            unset($tree);
        }

        self::assertCount(1, $seen, 'PHP gave each tree the id of the one before.');
        self::assertCount(3, reset($seen));
    }

    public function testAFreedLayoutDoesNotLendItsKeyToTheNextOne(): void
    {
        $keys = new NodeKeys();
        $options = ['extensions' => [$this->extension(static fn (): null => null)]];
        $seen = [];
        foreach (['a', 'b', 'c'] as $source) {
            $layout = new Layout([], source: $source);
            $seen[PlanSession::key([$layout, $options], $keys)] = true;
            unset($layout);
        }

        self::assertCount(3, $seen);
    }

    public function testTwoExtensionsNeverShareAKey(): void
    {
        $keys = new NodeKeys();
        $seen = [];
        for ($at = 0; $at < 3; $at++) {
            $seen[PlanSession::key([['extensions' => [$this->extension(static fn (): int => $at)]]], $keys)] = true;
        }

        self::assertCount(3, $seen);
    }

    public function testTheSameInputsKeepTheirKey(): void
    {
        $keys = new NodeKeys();
        $options = ['extensions' => [$this->extension(static fn (): null => null)]];
        $key = static fn (): string => PlanSession::key([new Document([new Paragraph([new Text('a')])]), $options], $keys);

        self::assertSame($key(), $key());
    }

    public function testAnExtensionWithAClosureThatClaimsNothingChangesNoOutput(): void
    {
        $source = "p\n\n[n]: _\n[^n]: _r_\n\nk\\\n2 %%\n\n---l\n---\na) _";

        self::assertSame(
            "p\n\n[n]: _\n\n[^n]: \\_r_\n\nk\\\n2 %%\n\n---l\n---\n\na) _\n",
            Carve::format($source, new Options(extensions: [$this->extension(static fn (): null => null)])),
        );
    }

    private function extension(Closure $transform): ExtensionDefinition
    {
        return new ExtensionDefinition('x.unused', '1', [], new Matcher(BlockExtensionForm::Div, 'unused'), transform: $transform);
    }
}
