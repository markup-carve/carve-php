<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * How `Tabs::bundle()` and `CodeGroup::bundle()` write their tabs: `Css` with radio inputs and no script, `Aria`
 * with tab roles and a host script that switches panels.
 */
enum TabsMode: string
{
    case Css = 'css';
    case Aria = 'aria';
}
