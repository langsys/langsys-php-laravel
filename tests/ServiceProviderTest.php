<?php

namespace Langsys\Laravel\Tests;

use Langsys\Laravel\Cache\LaravelCacheAdapter;
use Langsys\Laravel\LangsysTranslator;
use Langsys\SDK\Client;

class ServiceProviderTest extends TestCase
{
    public function testClientSingletonIsBuiltFromConfigWithTheLaravelCacheAdapter(): void
    {
        $this->app->forgetInstance(Client::class);

        $client = $this->app->make(Client::class);

        $this->assertInstanceOf(Client::class, $client);
        $this->assertInstanceOf(LaravelCacheAdapter::class, $client->getCache());
        $this->assertSame($client, $this->app->make(Client::class));
    }

    public function testTranslatorAndHelperAreAvailable(): void
    {
        $this->assertInstanceOf(LangsysTranslator::class, $this->app->make(LangsysTranslator::class));
        $this->assertTrue(function_exists('t'));
    }

    public function testMiddlewareAliasesAreRegistered(): void
    {
        $aliases = $this->app['router']->getMiddleware();

        $this->assertArrayHasKey('langsys.locale', $aliases);
        $this->assertArrayHasKey('langsys.flush', $aliases);
        $this->assertArrayHasKey('langsys.translate-page', $aliases);
    }

    public function testConfigIsMerged(): void
    {
        $this->assertSame(getenv('LANGSYS_API_URL'), config('langsys.api_url'), 'The API is LANGSYS_API_URL, here the closed port phpunit.xml sets.');
        $this->assertSame('langsys:', config('langsys.cache.prefix'));
    }

    /** An app that sets no LANGSYS_API_URL reaches the production API; read from the shipped file, with the variable unset. */
    public function testTheShippedApiIsProductionsWhenNoneIsSet(): void
    {
        $set = getenv('LANGSYS_API_URL');
        putenv('LANGSYS_API_URL');
        unset($_ENV['LANGSYS_API_URL'], $_SERVER['LANGSYS_API_URL']);

        try {
            $shipped = (require __DIR__ . '/../config/langsys.php')['api_url'];
        } finally {
            putenv("LANGSYS_API_URL=$set");
            $_ENV['LANGSYS_API_URL'] = $_SERVER['LANGSYS_API_URL'] = $set;
        }

        $this->assertSame('https://api.langsys.dev/api', $shipped);
    }

    /**
     * CACHE-1 on the path an application actually takes: the adapter the
     * provider builds is scoped to the configured project, so clearing this
     * project's cache leaves another project on the same store and prefix
     * alone.
     */
    public function testTheProviderScopesTheCacheIndexToTheProject(): void
    {
        // Both adapters as the provider builds them, for two projects sharing one Laravel store.
        config()->set('langsys.project_id', 'another-project');
        $this->app->forgetInstance(Client::class);
        $other = $this->app->make(Client::class)->getCache();

        config()->set('langsys.project_id', 'test-project');
        $this->app->forgetInstance(Client::class);
        $cache = $this->app->make(Client::class)->getCache();

        $other->set('translations_another-project_es-es', ['UI' => ['Save' => 'Salvar']]);
        $cache->set('translations_test-project_es-es', ['UI' => ['Save' => 'Guardar']]);

        $cache->clear();

        $this->assertNull($cache->get('translations_test-project_es-es'), "Control: clear() must still evict this project's keys.");
        $this->assertSame(['UI' => ['Save' => 'Salvar']], $other->get('translations_another-project_es-es'));
    }

    /**
     * CACHE-3 and CACHE-2 through Laravel's config: `langsys.cache.ttl` is how
     * long a catalog stays fresh, read by the core from the cache the provider
     * builds. A catalog fetched two minutes ago is due under a TTL of a minute,
     * so the core tries to refresh it; with the API refusing, the catalog held
     * keeps serving and decides no misses. Under ten minutes the same catalog
     * is fresh, and decides them.
     */
    public function testTheConfiguredTtlIsHowLongACatalogStaysFresh(): void
    {
        foreach ([60 => [], 600 => ['Talk to sales']] as $ttl => $queued) {
            config()->set('langsys.cache.ttl', $ttl);
            $this->app->forgetInstance(Client::class);
            $client = $this->offlineClient([], ['cache' => $this->app->make(Client::class)->getCache()]);
            $this->holdCatalog($client, 'it-it', ['__uncategorized__' => ['Pricing' => 'Prezzi']], time() - 120);

            $this->assertSame('Prezzi', $client->translate('Pricing', 'it-IT'), "TTL $ttl: the catalog held serves.");

            $client->translate('Talk to sales', 'it-IT');

            $this->assertSame($queued, array_column($client->getPendingPhrases(), 'phrase'), $queued === []
                ? "TTL $ttl: a due catalog whose refresh failed decides no misses."
                : "Control, TTL $ttl: a fresh catalog decides misses.");
        }
    }

    /** cURL's error names the address it failed to reach: `127.0.0.1 port 9` in older libcurl builds, `127.0.0.1:9` in newer ones. */
    private const NAMES_THE_UNREACHABLE_API = '/127\.0\.0\.1(:| port )9\b/';

    /**
     * WIRE-5 through Laravel's config: `langsys.api_url` is where the SDK
     * connects, observed as the address a real connection attempt names.
     */
    public function testTheConfiguredApiUrlIsWhereTheSdkConnects(): void
    {
        config()->set('langsys.api_url', self::UNREACHABLE_API);
        $this->app->forgetInstance(Client::class);

        $this->expectExceptionMessageMatches(self::NAMES_THE_UNREACHABLE_API);

        $this->app->make(Client::class)->getTranslations('es-es');
    }

    /**
     * WIRE-5's ordering half: the URL is read when the Client is first built,
     * so changing it afterwards reaches nothing. A test double has to be
     * configured before anything translates.
     */
    public function testAnApiUrlChangedAfterTheClientIsBuiltIsNotUsed(): void
    {
        config()->set('langsys.api_url', self::UNREACHABLE_API);
        $this->app->forgetInstance(Client::class);
        $client = $this->app->make(Client::class);

        config()->set('langsys.api_url', 'http://127.0.0.1:10');

        $this->expectExceptionMessageMatches(self::NAMES_THE_UNREACHABLE_API);

        $client->getTranslations('es-es');
    }

    /**
     * getLocale() falls back to resolving the request itself when nothing has set a locale yet.
     * Laravel's response carries Vary, so that fallback must not send one through header() either.
     */
    public function testTheClientNeverSendsVaryItself(): void
    {
        $this->app->forgetInstance(Client::class);

        $options = (new \ReflectionProperty(Client::class, 'requestLocaleOptions'))->getValue($this->app->make(Client::class));

        $this->assertFalse($options['send_vary']);
        $this->assertSame('langsys_locale', $options['cookie'], 'The fallback reads the same cookie DetectLocale does.');
    }
}
