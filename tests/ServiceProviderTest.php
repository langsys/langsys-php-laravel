<?php

namespace Langsys\Laravel\Tests;

use Langsys\Laravel\Cache\LaravelCacheAdapter;
use Langsys\Laravel\LangsysTranslator;
use Langsys\SDK\Client;
use ReflectionMethod;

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
     * CACHE-3 through Laravel's config: `langsys.cache.ttl` is how long the
     * core keeps a catalog fresh before it revalidates it. The core asks its
     * cache for that lifetime; a cache that doesn't say leaves it at the
     * core's own default of an hour, whatever the application configured. A
     * held catalog renders the same fresh or due, so the test reads the
     * core's answer itself.
     */
    public function testTheConfiguredTtlIsHowLongTheCoreKeepsACatalogFresh(): void
    {
        config()->set('langsys.cache.ttl', 60);
        $this->app->forgetInstance(Client::class);

        $freshness = (new ReflectionMethod(Client::class, 'catalogFreshness'))->invoke($this->app->make(Client::class));

        $this->assertSame(60, $freshness);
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
