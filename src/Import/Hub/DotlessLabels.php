<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Environment\EnvironmentBuilderInterface;
use League\CommonMark\Event\DocumentPreParsedEvent;
use League\CommonMark\Parser\InlineParserContext;
use League\CommonMark\Reference\ReferenceInterface;
use League\CommonMark\Reference\ReferenceMapInterface;

/**
 * Finds the definition of a label with an i for a reference spelled with a dotless i, which the library's case fold
 * keeps apart.
 *
 * @internal
 */
final class DotlessLabels
{
    /**
     * @var int
     */
    private const MAX_LABEL = 999;

    /**
     * The map itself: a look into the one of the inline parser counts against the expansion limit of the document.
     */
    private ?ReferenceMapInterface $map = null;

    /**
     * The lookup for an input that can hold a dotless i.
     */
    public static function register(EnvironmentBuilderInterface $environment, string $input): ?self
    {
        if (!str_contains($input, 'ı')) {
            return null;
        }
        $labels = new self();
        $environment->addEventListener(DocumentPreParsedEvent::class, [$labels, 'onDocumentPreParsed']);

        return $labels;
    }

    public function onDocumentPreParsed(DocumentPreParsedEvent $event): void
    {
        $this->map = $event->getDocument()->getReferenceMap();
    }

    /**
     * Both labels that can name a definition, the one behind the `]` at the cursor and the text in front of it, get
     * their alias before the library looks.
     */
    public function alias(InlineParserContext $context): void
    {
        $cursor = $context->getCursor();
        $opener = $context->getDelimiterStack()->getLastBracket();
        if ($opener === null || $this->map === null) {
            return;
        }
        $labels = [];
        $length = $cursor->getPosition() - $opener->getPosition();
        // A longer label names no definition.
        if ($length <= self::MAX_LABEL) {
            $labels[] = $cursor->getSubstring($opener->getPosition(), $length);
        }
        if (preg_match('/\G\]\[((?:[^\[\]\\\\]|\\\\.)++)\]/s', $cursor->getLine(), $m, 0, $cursor->getBytePosition()) === 1) {
            $labels[] = $m[1];
        }
        foreach ($labels as $label) {
            $found = str_contains($label, 'ı') && !$this->map->contains($label) ? self::find($this->map, $label) : null;
            if ($found !== null) {
                $this->map->add($found);
            }
        }
    }

    /**
     * The definition a label names, as an alias where only the dotless i tells the two apart.
     */
    public static function find(ReferenceMapInterface $map, string $label): ?ReferenceInterface
    {
        $reference = $map->get($label);
        if ($reference !== null || !str_contains($label, 'ı')) {
            return $reference;
        }
        $used = $map->get(str_replace('ı', 'i', $label));

        return $used === null ? null : new ReferenceAlias($label, $used instanceof ReferenceAlias ? $used->original : $used);
    }
}
