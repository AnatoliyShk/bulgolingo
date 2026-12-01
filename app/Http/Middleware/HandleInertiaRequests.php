<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;
use Tighten\Ziggy\Ziggy;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default. `theme` and `ziggy` let the
     * SSR server render what the browser will: the theme comes from the cookie
     * app.blade.php mirrors from localStorage, and the route list is sent only
     * on a full page load, as the browser has its own from @routes.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'appName' => config('app.name'),
            'theme' => $request->cookie('theme') === 'light' ? 'light' : 'dark',
            'ziggy' => fn () => $request->inertia() ? null : [...(new Ziggy)->toArray(), 'location' => $request->url()],
            'auth' => [
                'user' => $request->user(),
                'isAdmin' => $request->user()?->isAdmin() ?? false,
                'isAdminVisitor' => $request->user()?->isAdminVisitor() ?? false,
            ],
        ];
    }
}
