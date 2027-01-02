<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Extension\Details;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Option\CodeBlockRenderer;
use MarkupCarve\Carve\Option\LintRule;
use MarkupCarve\Carve\Option\Platform;
use MarkupCarve\Carve\Option\Rules;
use MarkupCarve\Carve\Option\RuleSetting;
use MarkupCarve\Carve\Option\RuleState;
use MarkupCarve\Carve\Option\Social;
use MarkupCarve\Carve\Option\SocialKind;
use MarkupCarve\Carve\Option\SocialRequest;
use MarkupCarve\Carve\Option\SocialResolver;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * carve-php#6882: the public options take typed values and show no engine conversions.
 */
final class TypedOptionShapesTest extends TestCase
{
    /**
     * @var string
     */
    private const DETAILS = "::: details \"More\"\nBody.\n:::\n";

    public function testACatalogNameEnablesTheSameExtensionAsItsBundle(): void
    {
        $byName = new Options(extensions: [Name::Details]);

        self::assertContainsOnlyInstancesOf(ExtensionDefinition::class, $byName->extensions);
        self::assertSame(
            Carve::render(self::DETAILS, new Options(extensions: [Details::bundle()])),
            Carve::render(self::DETAILS, $byName),
        );
        self::assertStringContainsString('<details', Carve::render(self::DETAILS, $byName));
    }

    public function testAStringPlatformIsRefused(): void
    {
        self::assertCount(1, Carve::lint("@name\n", new Options(platforms: [Platform::Github])));
        $this->expectException(CarveOptionError::class);
        $this->expectExceptionMessage('platforms');
        /** @phpstan-ignore argument.type */
        new Options(platforms: ['github']);
    }

    public function testAStringExtensionIsRefused(): void
    {
        $this->expectException(CarveOptionError::class);
        /** @phpstan-ignore argument.type */
        new Options(extensions: ['carve.details']);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function nonStateRules(): array
    {
        return ['boolean' => [true], 'string' => ['off']];
    }

    #[DataProvider('nonStateRules')]
    public function testARuleIsARuleState(mixed $state): void
    {
        try {
            /** @phpstan-ignore argument.type */
            new Options(rules: ['platform-mention-token' => $state]);
            self::fail('a rule state other than RuleState must be refused');
        } catch (CarveOptionError $error) {
            self::assertSame('/rules', $error->path);
        }
        $rules = (new Options(rules: ['platform-mention-token' => RuleState::Off]))->rules;
        self::assertSame(RuleState::Off, $rules['platform-mention-token']);
    }

    public function testTypedLintRuleSettingsKeepTheStringMapBehavior(): void
    {
        $typed = new Options(rules: new Rules([new RuleSetting(LintRule::PlatformMentionToken, RuleState::Off)]));
        $strings = new Options(rules: ['platform-mention-token' => RuleState::Off]);
        self::assertSame($strings->rules, $typed->rules);
    }

    public function testACodeBlockRendererObjectAndAClosureWriteTheSameHtml(): void
    {
        $renderer = new class implements CodeBlockRenderer {
            public function render(CodeBlock $node, string $defaultHtml): ?string
            {
                return $node->syntax === 'php' ? '<pre data-lang="php">' . strlen($node->value) . '</pre>' : null;
            }
        };
        $closure = static fn (CodeBlock $node, string $defaultHtml): ?string => $renderer->render($node, $defaultHtml);
        $source = "```php\n\$x;\n```\n\n```\nplain\n```\n";

        $html = Carve::render($source, new Options(codeBlockRenderer: $renderer));
        self::assertSame($html, Carve::render($source, new Options(codeBlockRenderer: $closure)));
        self::assertStringStartsWith('<pre data-lang="php">4</pre>', $html);
        self::assertStringContainsString('<pre><code>plain', $html);
        self::assertInstanceOf(CodeBlockRenderer::class, (new Options(codeBlockRenderer: $closure))->codeBlockRenderer);
    }

    public function testAClosureCodeBlockRendererThatReturnsNoTextIsAnOptionError(): void
    {
        $this->expectException(CarveOptionError::class);
        Carve::render("```\nx\n```\n", new Options(codeBlockRenderer: static fn (): int => 1));
    }

    public function testASocialResolverGetsATypedRequestWithTheContextUnchanged(): void
    {
        $context = new JsonValue('{"tenant":1}');
        $seen = [];
        $resolver = new class ($seen) implements SocialResolver {
            /**
             * @param list<\MarkupCarve\Carve\Option\SocialRequest> $seen
             */
            public function __construct(private array &$seen)
            {
            }

            public function resolve(SocialRequest $request): ?string
            {
                $this->seen[] = $request;

                return $request->kind === SocialKind::Mention ? '/u/' . $request->name : null;
            }
        };
        $social = new Social(resolveMention: $resolver, resolveTag: $resolver, context: $context);
        $html = Carve::render("@ann #tag\n", new Options(social: $social));

        self::assertStringContainsString('href="/u/ann"', $html);
        self::assertCount(2, $seen);
        self::assertSame([SocialKind::Mention, SocialKind::Tag], [$seen[0]->kind, $seen[1]->kind]);
        self::assertSame(['ann', 'tag'], [$seen[0]->name, $seen[1]->name]);
        self::assertSame($context, $seen[0]->context);
    }

    public function testAClosureSocialResolverReceivesTheRequestObject(): void
    {
        $html = Carve::render("@ann\n", new Options(social: new Social(
            resolveMention: static fn (SocialRequest $request): string => '/p/' . $request->name
                . '/' . ($request->context === null ? 'none' : 'set'),
        )));

        self::assertStringContainsString('href="/p/ann/none"', $html);
    }

    public function testThePublicClassShowsNoEngineConversion(): void
    {
        $public = array_map(
            static fn (ReflectionMethod $method): string => $method->getName(),
            (new ReflectionClass(Options::class))->getMethods(ReflectionMethod::IS_PUBLIC),
        );
        sort($public);

        self::assertSame(['__construct', 'defaults', 'withHeadingShift', 'withProfile', 'withRawHtml'], $public);
    }
}
