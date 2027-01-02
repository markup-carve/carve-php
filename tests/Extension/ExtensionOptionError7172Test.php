<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use Closure;
use MarkupCarve\Carve\CarveException;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Extension\FencedRender;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Extension\Navigation;
use MarkupCarve\Carve\Extension\Transforms;
use MarkupCarve\Carve\OptionErrorReason;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7172: a refused extension option is a `CarveOptionError` named after the extension (C2-T-080).
 */
final class ExtensionOptionError7172Test extends TestCase
{
    /**
     * @return array<string, array{0: \Closure(): mixed, 1: string, 2: string, 3: \MarkupCarve\Carve\OptionErrorReason}>
     */
    public static function refusals(): array
    {
        return [
            'unknown option' => [
                static fn (): mixed => Name::ColorSwatch->create(['colour' => true]),
                'color_swatch',
                '/color_swatch/colour',
                OptionErrorReason::UnknownOption,
            ],
            'empty key' => [
                static fn (): mixed => Name::Tabs->create(['' => 1]),
                'tabs',
                '/tabs/',
                OptionErrorReason::UnknownOption,
            ],
            'key with a slash' => [
                static fn (): mixed => Name::ColorSwatch->create(['a/b' => 1]),
                'color_swatch',
                '/color_swatch/a~1b',
                OptionErrorReason::UnknownOption,
            ],
            'wrong type of a level' => [
                static fn (): mixed => Name::HeadingPermalinks->create(['levels' => [1, '2']]),
                'heading_permalinks',
                '/heading_permalinks/levels',
                OptionErrorReason::InvalidValue,
            ],
            'wrong type of a scheme' => [
                static fn (): mixed => Name::Autolink->create(['allowed_schemes' => [1]]),
                'autolink',
                '/autolink/allowed_schemes',
                OptionErrorReason::InvalidValue,
            ],
            'wrong type' => [
                static fn (): mixed => Name::ExternalLinks->create(['nofollow' => 'yes']),
                'external_links',
                '/external_links/nofollow',
                OptionErrorReason::InvalidValue,
            ],
            'unknown enum value' => [
                static fn (): mixed => Name::ColorSwatch->create(['shape' => 'star']),
                'color_swatch',
                '/color_swatch/shape',
                OptionErrorReason::InvalidValue,
            ],
            'missing required option' => [
                static fn (): mixed => Name::FencedRender->create([]),
                'fenced_render',
                '/fenced_render/language',
                OptionErrorReason::InvalidValue,
            ],
            'tabs mode' => [
                static fn (): mixed => Name::Tabs->create(['mode' => 'grid']),
                'tabs',
                '/tabs/mode',
                OptionErrorReason::InvalidValue,
            ],
            'tabs unknown key' => [
                static fn (): mixed => Name::Tabs->create(['style' => 'css']),
                'tabs',
                '/tabs/style',
                OptionErrorReason::UnknownOption,
            ],
            'img_fence language' => [
                static fn (): mixed => Name::ImgFence->create(['language' => []]),
                'img_fence',
                '/img_fence/language',
                OptionErrorReason::InvalidValue,
            ],
            'wikilinks template' => [
                static fn (): mixed => Name::Wikilinks->create(['url_template' => 3]),
                'wikilinks',
                '/wikilinks/url_template',
                OptionErrorReason::InvalidValue,
            ],
            'wikilinks new window' => [
                static fn (): mixed => Name::Wikilinks->create(['new_window' => 'yes']),
                'wikilinks',
                '/wikilinks/new_window',
                OptionErrorReason::InvalidValue,
            ],
            'plantuml class' => [
                static fn (): mixed => Name::Plantuml->create(['css_class' => 'a b']),
                'plantuml',
                '/plantuml/css_class',
                OptionErrorReason::InvalidValue,
            ],
            'fenced render language' => [
                static fn (): mixed => FencedRender::bundle(''),
                'fenced_render',
                '/fenced_render/language',
                OptionErrorReason::InvalidValue,
            ],
            'external link host' => [
                static fn (): mixed => Navigation::externalLinks(internalHosts: [3]),
                'external_links',
                '/external_links/internal_hosts',
                OptionErrorReason::InvalidValue,
            ],
            'tab width' => [
                static fn (): mixed => Transforms::tabNormalize(17),
                'tab_normalize',
                '/tab_normalize/width',
                OptionErrorReason::InvalidValue,
            ],
        ];
    }

    #[DataProvider('refusals')]
    public function testARefusedOptionIsACarveOptionError(
        Closure $call,
        string $option,
        string $path,
        OptionErrorReason $reason,
    ): void {
        try {
            $call();
        } catch (CarveException $error) {
            self::assertInstanceOf(CarveOptionError::class, $error);
            self::assertSame($option, $error->option);
            self::assertSame($path, $error->path);
            self::assertSame($reason, $error->reason);

            return;
        }
        self::fail('The option was accepted.');
    }

    public function testTheMessageKeepsItsText(): void
    {
        $this->expectExceptionMessage('option color_swatch: Unknown Carve extension option "colour" for "color_swatch".');

        Name::ColorSwatch->create(['colour' => true]);
    }
}
