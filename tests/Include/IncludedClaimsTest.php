<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Include;

use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ClaimForm;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Generated\Option\Includes;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Include\IncludeFailure;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6658 (C1b final): a parse with an include resolver and extensions takes the typed parse, which claims the
 * nodes of included files (C2-X-005).
 */
final class IncludedClaimsTest extends TestCase
{
    public function testAClaimInAnIncludedFileIsReadOnTheTypedParse(): void
    {
        $options = self::options(['a.crv' => "::: details \"T\"\nin\n:::\n"], 'carve.details');
        $parse = new TypedParse((new OptionsConverter($options))->toInternalFor(['parse', 'resolve']));

        self::assertTrue($parse->takes("{{ a.crv }}\n"));
        $include = $parse->parse("{{ a.crv }}\n", true)->tree->children[0];
        self::assertInstanceOf(IncludeNode::class, $include);
        $extension = $include->children[0] ?? null;
        self::assertInstanceOf(BlockExtension::class, $extension);
        self::assertSame('carve.details', $extension->name);
        // The extension node takes the claimed node's position, in the included file.
        self::assertSame('a.crv', $extension->pos?->file);
        self::assertSame(1, $extension->pos->startLine);
    }

    public function testASlotCopyInAnIncludedFileStaysUnresolvedAsOneInTheSource(): void
    {
        $source = "[k]: /a\n\n::: details\n{{ a.crv }}\n:::\n";
        $included = Carve::parse($source, self::options(['a.crv' => "see [x][k]\n"], 'carve.details'));
        $inline = Carve::parse("[k]: /a\n\n::: details\nsee [x][k]\n:::\n", new Options(extensions: Opts::standard('carve.details')));

        $hrefs = static function (string $json): array {
            [$before, $after] = explode('"slots"', $json, 2);

            return [substr_count($before, '"href"'), substr_count($after, '"href"')];
        };
        self::assertSame($hrefs(Carve::encodeTree($inline)), $hrefs(Carve::encodeTree($included)));
    }

    public function testTheLayoutOfAnIncludeTakesTheTypedParse(): void
    {
        $options = self::options(['a.crv' => "# Title\n\nbody\n"]);
        $parse = new TypedParse((new OptionsConverter($options))->toInternalFor(['parse', 'resolve']));

        self::assertTrue($parse->takesLayout("{{ a.crv }}\n"));
        $result = Carve::parseWithLayout("Before.\n\n{{ a.crv }}\n", $options);
        self::assertInstanceOf(IncludeNode::class, $result->tree->children[1]);
        self::assertSame([], $result->diagnostics);
    }

    public function testALayoutWhoseIncludeTheTypedParseRefusesTakesTheEngineParse(): void
    {
        // A section of a file with findings is still read by the engine parse (`TypedIncludeFallback`).
        $options = self::options(['a.crv' => "# Intro {#intro}\n\n[k]: /a\n\n[k]: /b\n\nsee [x][k]\n"]);
        $result = Carve::parseWithLayout("{{ a.crv #intro }}\n", $options);

        self::assertInstanceOf(IncludeNode::class, $result->tree->children[0]);
    }

    public function testATransformInAnIncludedFileGetsAPositionedNodeInAParseWithoutPositions(): void
    {
        $positions = [];
        $definition = new ExtensionDefinition(
            'test.box',
            '1',
            matcher: new Matcher(ClaimForm::Div, 'box'),
            transform: static function (Claim $claim) use (&$positions): BlockExtension {
                $div = $claim->typedNode();
                self::assertInstanceOf(Div::class, $div);
                $positions[] = $div->pos;

                return new BlockExtension([], 'test.box', $div->children, '1');
            },
        );
        $options = new Options(
            extensions: [$definition],
            includes: self::options(['a.crv' => "para\n\n::: box\ninner\n:::\n"])->includes,
        );
        $tree = Carve::parse("{{ a.crv }}\n", $options, false);

        self::assertCount(1, $positions);
        self::assertSame('a.crv', $positions[0]?->file);
        self::assertSame(3, $positions[0]->startLine);
        self::assertStringNotContainsString('"pos"', Carve::encodeTree($tree));
    }

    /**
     * @param array<string, string> $files
     * @param string $extensions
     */
    private static function options(array $files, string ...$extensions): Options
    {
        $includes = new Includes(
            resolver: static fn (IncludeRequest $request): IncludeResponse => isset($files[$request->path])
                ? new IncludeResponse($files[$request->path], $request->path)
                : new IncludeResponse(failure: IncludeFailure::NotFound),
        );

        return $extensions === []
            ? new Options(includes: $includes)
            : new Options(includes: $includes, extensions: Opts::standard(...$extensions));
    }
}
