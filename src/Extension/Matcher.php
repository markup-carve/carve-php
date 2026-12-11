<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;

/**
 * C2-X-005: what an extension claims, a core form and its source name (`::: name`, a fence language, `:name[...]`).
 * The form is the `source.form` of the extension node the claim becomes: a div, fence or leaf claim a block, an inline
 * claim an inline extension.
 */
final readonly class Matcher
{
    public function __construct(public BlockExtensionForm|InlineExtensionForm $form, public string $name)
    {
    }
}
