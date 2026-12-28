<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Value\BlockExtensionPayloadItem;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Json\DeepJson;
use function is_string;

/**
 * The extension node of a claimed fence whose body is its payload, with the fence as its fallback (C2-X-016).
 *
 * @internal
 */
final readonly class FenceExtension
{
    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /**
     * @param string $name
     * @param string $format The payload media type.
     * @param bool $language The node carries the fence language in `props`.
     */
    public function __construct(private string $name, private string $format, private bool $language = true)
    {
    }

    /**
     * The fence body of a node this class built, without its final line break, as the client libraries read it.
     */
    public static function source(Node $node): string
    {
        $item = $node instanceof BlockExtension ? $node->payload[0] ?? null : null;
        $value = $item === null ? null : DeepJson::decode($item->value->json);
        $value = is_string($value) ? $value : '';

        return str_ends_with($value, "\n") ? substr($value, 0, -1) : $value;
    }

    public function of(Claim $claim): ?BlockExtension
    {
        $fence = $claim->typedNode();
        if (!$fence instanceof CodeBlock) {
            return null;
        }

        return new BlockExtension(
            [],
            $this->name,
            [$fence->withAttrs(null)->withLang(null)],
            '1',
            props: $this->language ? new JsonValue(json_encode(['language' => $claim->name], self::JSON)) : null,
            payload: [new BlockExtensionPayloadItem($this->format, new JsonValue(json_encode($fence->value, self::JSON)))],
        );
    }
}
