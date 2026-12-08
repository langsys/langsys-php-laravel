<?php

namespace Langsys\Laravel\Tests;

use Langsys\Laravel\Cache\LaravelCacheAdapter;
use Langsys\Laravel\LangsysServiceProvider;
use Langsys\Laravel\Tests\Fakes\FakeClient;
use Langsys\Laravel\Tests\Fakes\RecordingClient;
use Langsys\SDK\Client;
use Langsys\SDK\Http\HttpClient;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    /**
     * A closed port on this machine. A request the SDK was not supposed to make
     * fails here in about a millisecond instead of reaching a real project.
     */
    protected const UNREACHABLE_API = 'http://127.0.0.1:9';

    /** The host every Langsys SDK defaults to. Tests never call it: they call the local API or a fake. */
    private const PRODUCTION_HOST = 'api.langsys.dev';

    protected FakeClient $fakeClient;

    /** @var list<string> The production URLs a client was aimed at this test, which fails it. */
    private array $productionClients = [];

    protected function getPackageProviders($app): array
    {
        return [LangsysServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
        $app['config']->set('langsys.api_key', 'test-key');
        $app['config']->set('langsys.project_id', 'test-project');
        $app['config']->set('cache.default', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Registered before any client exists, so every client the container builds is checked.
        $this->app->extend(Client::class, fn (Client $client) => $this->offProduction($client));

        $this->fakeClient = new FakeClient();
        $this->app->instance(Client::class, $this->fakeClient);
    }

    /**
     * Tests never call the production API. A client aimed at it fails the test before it sends
     * anything; one that needs a server uses the local API (`https://api.langsys2.test/api`) or a
     * fake. The test fails even where the code under test swallows the exception.
     */
    protected function offProduction(Client $client): Client
    {
        $url = (string) $client->getConfig()->getApiUrl();

        if (strcasecmp((string) parse_url($url, PHP_URL_HOST), self::PRODUCTION_HOST) === 0) {
            $this->productionClients[] = $url;

            throw new \LogicException("A test built a Langsys client aimed at the production API ($url). Tests call the local API, https://api.langsys2.test/api, or a fake.");
        }

        return $client;
    }

    /** The production URLs a client was aimed at, clearing the record: for the guard's own firing control. */
    protected function takeProductionClients(): array
    {
        [$urls, $this->productionClients] = [$this->productionClients, []];

        return $urls;
    }

    protected function assertPostConditions(): void
    {
        $this->assertSame([], $this->productionClients, 'A Langsys client was aimed at the production API.');

        parent::assertPostConditions();
    }

    /**
     * Hands Laravel's translator the app's missing-key handler, or answers false on a Laravel with
     * none: `Lang::handleMissingKeysUsing()` arrived in 10.33, and the lowest-dependencies leg runs
     * 10.0, where a miss prints the line itself and nothing is told.
     */
    protected function missingKeyHandler(\Closure $handler): bool
    {
        if (!method_exists(\Illuminate\Translation\Translator::class, 'handleMissingKeysUsing')) {
            return false;
        }

        $this->app['translator']->handleMissingKeysUsing($handler);

        return true;
    }

    /**
     * The real SDK Client for evidence that has to be the SDK's own code path
     * rather than FakeClient's stand-in for it. Catalogs are seeded into the
     * Laravel cache it reads through, and the API base is a closed local port.
     *
     * @param array<string, array<string, array<string, ?string>>> $catalogs locale => category => phrase => translation
     * @param array<string, mixed> $options constructor options over these, such as the provider's `runtime_registration`
     */
    protected function offlineClient(array $catalogs = [], array $options = []): RecordingClient
    {
        $client = new RecordingClient('test-key', 'test-project', $options + [
            'api_url'                   => self::UNREACHABLE_API,
            'cache'                     => new LaravelCacheAdapter($this->app['cache']->store('array'), 'langsys:', 3600, 'test-project'),
            'warn_runtime_requirements' => false,
        ]);

        foreach ($catalogs as $locale => $catalog) {
            $client->getCache()->set(self::_catalogKey($locale), self::_heldCatalog($catalog));
        }

        $this->offProduction($client);

        return $client;
    }

    /** Moves the shared catalog on, as a later request would find it. */
    protected function seedCatalog(string $locale, array $catalog): void
    {
        $this->app->make(Client::class)->getCache()->set(self::_catalogKey($locale), self::_heldCatalog($catalog));
    }

    /**
     * A catalog the SDK fetched at `$fetchedAt`, held in the cache the client reads: fresh or due
     * by the time since then.
     *
     * @param array<string, array<string, ?string>> $catalog category => phrase => translation
     */
    protected function holdCatalog(Client $client, string $locale, array $catalog, int $fetchedAt): void
    {
        $client->getCache()->set(self::_catalogKey($locale), self::_heldCatalog($catalog, $fetchedAt));
    }

    /**
     * The SDK's own catalog key. If its shape changes, seeded catalogs stop
     * being found, lookups fall through to the closed port and degrade to
     * source text — so tests seeding through here go red rather than passing
     * against nothing.
     */
    private static function _catalogKey(string $locale): string
    {
        return 'catalog_test-project_' . $locale . '_' . HttpClient::CAPABILITIES;
    }

    /**
     * The entry the SDK writes for a catalog it fetched: no ETag, so nothing
     * is revalidated, and by default fetched this second, so the catalog is
     * fresh and decides misses as a live one does (CACHE-3).
     *
     * @param array<string, array<string, ?string>> $catalog
     * @return array{etag: null, fetched_at: int, catalog: array<string, array<string, ?string>>}
     */
    private static function _heldCatalog(array $catalog, ?int $fetchedAt = null): array
    {
        return ['etag' => null, 'fetched_at' => $fetchedAt ?? time(), 'catalog' => $catalog];
    }
}
