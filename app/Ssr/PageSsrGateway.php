<?php

namespace App\Ssr;

use Inertia\Ssr\HttpGateway;
use Inertia\Ssr\Response;

/**
 * Server-renders only the pages listed here; every other page keeps rendering
 * in the browser alone. A page joins the list once its whole component tree
 * leaves `window` and `document` to `onMounted` and event handlers.
 */
class PageSsrGateway extends HttpGateway
{
    public const PAGES = [
        'Welcome',
        'LearningPath/Index',
        'Exercise/Show',
    ];

    public function dispatch(array $page): ?Response
    {
        return in_array($page['component'], self::PAGES, true) ? parent::dispatch($page) : null;
    }
}
