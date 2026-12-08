<?php

namespace Langsys\Laravel\Tests\Fixtures\Http;

use Illuminate\Http\Request;

/** An application's HandleInertiaRequests: on a route, it makes the route an Inertia page. */
class InertiaMiddleware extends \Inertia\Middleware
{
    protected $rootView = 'app';

    /**
     * The app builds no assets, so its pages carry no version and a visit sends an empty
     * `X-Inertia-Version`. Inertia would otherwise version the pages by `app.asset_url`, which
     * Testbench's skeleton sets on some releases, and answer every visit with a 409.
     */
    public function version(Request $request): ?string
    {
        return null;
    }
}
