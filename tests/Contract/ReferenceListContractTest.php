<?php

namespace Langsys\Laravel\Tests\Contract;

use Illuminate\Support\Facades\Cache;
use Langsys\Laravel\Facades\Langsys;

/**
 * REF-1 against the contract fixture, as a binding meets it: a reference list the API answered is
 * held in the application's cache, so a later request answers it with no request of its own, and a
 * call naming no display locale reads the list in the locale Laravel serves. The case's currency
 * route fails once the first list is held, so an answer after that came from the hold; the control
 * reads past the hold and meets the failure.
 */
class ReferenceListContractTest extends ContractTestCase
{
    protected static string $seed = 'reference-lists';

    public function testAListIsHeldAcrossRequestsInTheApplicationsCache(): void
    {
        $world = $this->world('reader');
        $this->useWorld($world, 'read');

        $held = Langsys::getCurrencies('es-ES');
        $this->assertNotSame([], $held, 'Control: the clone answers the list.');

        $this->update($world, ['faults' => [['method' => 'GET', 'path' => '/currencies/es-es', 'status' => 503, 'times' => 5]]]);

        // A later request: a Client built afresh over the same cache.
        $this->useWorld($world, 'read');
        $this->assertSame($held, Langsys::getCurrencies('es-ES'), 'The held list, with no request.');

        // No display locale: the one Laravel serves.
        $this->app->setLocale('es-ES');
        $this->assertSame($held, Langsys::getCurrencies());

        // Control: past the hold, the failing route answers, and the list is empty.
        Cache::flush();
        $this->useWorld($world, 'read');
        $this->assertSame([], Langsys::getCurrencies('es-ES'));
    }
}
