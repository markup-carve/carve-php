<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\EngineOptions as Options;
use Throwable;

/**
 * C2-H-126: the URL that `social` gives for a mention or a tag, shared by the HTML render and the Markdown export
 * (carve-js `src/social.ts`).
 *
 * @internal
 */
final class Social
{
    /**
     * The URL for `$name`, or null. A resolver is final, and its error stays inside.
     *
     * @param \MarkupCarve\Carve\EngineOptions $o
     * @param bool $mention
     * @param string $name
     *
     * @return string|null
     */
    public static function url(Options $o, bool $mention, string $name): ?string
    {
        $resolver = $mention ? $o->resolveMention : $o->resolveTag;
        if ($resolver !== null) {
            $request = ['kind' => $mention ? 'mention' : 'tag', 'name' => $name];
            if ($o->socialHasContext) {
                $request['context'] = $o->socialContext;
            }
            try {
                $url = $resolver($request);
            } catch (Throwable) {
                return null;
            }

            return is_string($url) && $url !== '' ? $url : null;
        }
        $template = $mention ? $o->mentionUrl : $o->tagUrl;
        if ($template === null) {
            return null;
        }
        $encoded = str_replace(['%21', '%27', '%28', '%29', '%2A'], ['!', "'", '(', ')', '*'], rawurlencode(Escape::clean($name)));
        $url = str_replace('{name}', $encoded, $template);

        return $url === '' ? null : $url;
    }
}
