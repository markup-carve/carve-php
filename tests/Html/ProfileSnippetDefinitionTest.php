<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\PlainTextExporter;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-163, C2-H-129: a snippet definition outside the profile is reported, and the output does not change.
 */
final class ProfileSnippetDefinitionTest extends TestCase
{
    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function documents(): array
    {
        return [
            'used' => ["{\$v}: b\n\n{{ \$v }}\n", ['/children/0']],
            'unused' => ["x\n\n{\$v}: b\n", ['/children/1']],
            'its content is not reported again' => ["{\$v}: *b* ![i](/i)\n\nx\n", ['/children/0']],
            'two definitions' => ["{\$v}: b\n\n{\$w}: c\n\nx\n", ['/children/0', '/children/1']],
            'abbreviation' => ["*[HTML]: x\n\ny\n", []],
        ];
    }

    /**
     * @param string $source
     * @param list<string> $paths
     */
    #[DataProvider('documents')]
    public function testTheDefinitionIsReported(string $source, array $paths): void
    {
        $tree = Carve::parse($source);
        foreach ([RenderProfile::Comment, RenderProfile::Minimal] as $profile) {
            foreach ([new Options(profile: $profile), new Options(profile: $profile, roundtrip: true)] as $options) {
                self::assertSame($paths, $this->paths(Carve::renderWithDiagnostics($source, $options)->diagnostics));
                self::assertSame($paths, $this->paths(Carve::renderWithDiagnostics($tree, $options)->diagnostics));
            }
            foreach ([['profile' => $profile->value], ['profile' => $profile->value, 'roundtrip' => true]] as $options) {
                self::assertSame($paths, $this->paths(Engine::renderWithDiagnostics($source, $options)->diagnostics));
            }
            foreach ([new MarkdownExporter(), new PlainTextExporter(), new AnsiExporter()] as $exporter) {
                self::assertSame($paths, $this->paths($exporter->export($tree, new Options(profile: $profile))->diagnostics));
            }
        }
    }

    public function testAProfileThatAdmitsTheDefinitionReportsNothing(): void
    {
        $result = Carve::renderWithDiagnostics("{\$v}: b\n\n{{ \$v }}\n", new Options(profile: RenderProfile::Article));

        self::assertSame('<p>b</p>', $result->html);
        self::assertSame([], $result->diagnostics);
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return list<string|null>
     */
    private function paths(array $diagnostics): array
    {
        return array_values(array_map(static function (Diagnostic $one): ?string {
            self::assertSame('profile-construct-degraded', $one->code->value);
            self::assertStringEndsWith(' does not allow: snippet_definition.', $one->message);

            return $one->path;
        }, $diagnostics));
    }
}
