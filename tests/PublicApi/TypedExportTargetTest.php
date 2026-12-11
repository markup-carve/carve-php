<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Export\ExportHost;
use MarkupCarve\Carve\Export\ExportTarget;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

/**
 * Exporters register for an `ExportTarget` case, and the host names the case it writes (carve#8042 F12).
 */
final class TypedExportTargetTest extends TestCase
{
    public function testTheHostNamesTheTargetCase(): void
    {
        $definition = new ExtensionDefinition(
            'carve.x',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'x'),
            transform: static fn (Claim $claim): InlineExtension => new InlineExtension([], 'carve.x', '1', fallback: [new Text('x')]),
        );
        foreach (ExportTarget::cases() as $target) {
            $definition = $definition->withExporter(
                $target,
                static fn (InlineExtension $node, ExportHost $host): string => '<' . $host->target->value . '>',
            );
        }
        $options = new Options(extensions: [$definition]);
        $tree = Carve::parse(":x[y]\n", $options);
        foreach (ExportTarget::cases() as $target) {
            self::assertStringContainsString('<' . $target->value . '>', Carve::writeTo($target->value, $tree, $options));
        }
    }

    public function testAnExporterMapKeyThatNamesNoTargetIsRefused(): void
    {
        $this->expectException(CarveOptionError::class);
        new ExtensionDefinition('carve.x', '1', exporters: ['html' => static fn (): string => 'x']);
    }
}
