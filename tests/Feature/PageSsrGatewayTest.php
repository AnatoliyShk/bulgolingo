<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Inertia\Ssr\Gateway;
use Tests\TestCase;

class PageSsrGatewayTest extends TestCase
{
    /**
     * A listed page goes to the SSR server; any other is left to the browser
     * without the server being asked.
     */
    public function test_only_listed_pages_are_server_rendered(): void
    {
        config(['inertia.ssr.enabled' => true, 'inertia.ssr.ensure_bundle_exists' => false]);
        Http::fake(['*/render' => Http::response(['head' => ['<title>x</title>'], 'body' => '<div id="app"></div>'])]);
        $gateway = app(Gateway::class);

        $this->assertSame('<div id="app"></div>', $gateway->dispatch(['component' => 'Exercise/Show'])?->body);
        $this->assertNull($gateway->dispatch(['component' => 'Admin/Index']));
        Http::assertSentCount(1);
    }
}
