<?php

namespace Langsys\Laravel\Tests\Contract;

use Langsys\Laravel\Facades\Langsys;
use Langsys\Laravel\LangsysTranslator;
use Langsys\Laravel\Tests\TestCase;
use Langsys\SDK\Client;
use LogicException;
use RuntimeException;

/**
 * Tests that run against the contract fixture (CONF-2): a real Langsys API on an SDK test clone,
 * seeded before the run, reached through tests/contract-fixture/forwarder.mjs, vendored byte for
 * byte from langsys-js-typescript v0.7.4 at tree f72fab59caae1822687ca0a61f6711dcfefc4e6d.
 *
 * The Client under test is the one this package's provider builds from Laravel's config, over real
 * HTTP, through the Laravel cache adapter: the route an application takes. Each test class names
 * its seed module in `$seed`; a case takes a world of its own with world(), which names it to the
 * forwarder and confirms through the API that its seed landed before it acts, and useWorld() points
 * the application at it. A test asserts on what the API holds, read back through its routes as the
 * project's owner reads it: registered() is the phrases the project holds, own() the translations
 * it holds itself. There is no record of what the fixture received.
 *
 * LANGSYS_CONTRACT_TARGET names the clone's origin and LANGSYS_CONTRACT_CLONE_ROOT its langsys
 * checkout, and without them every test here errors: a contract test never passes by skipping.
 * NODE_EXTRA_CA_CERTS names the certificate a clone served over HTTPS uses, and
 * LANGSYS_CONTRACT_LOG the file the forwarder logs to. docs/local-testing.md says how to run them.
 * The landing check is langsys-php's, for the seed fields this package's worlds use.
 */
abstract class ContractTestCase extends TestCase
{
    /** The module in tests/contract-seeds/ that declares this class's worlds. */
    protected static string $seed;

    /** @var resource|null */
    private static $process;

    private static array $pipes = [];

    protected static ?string $apiUrl = null;

    protected static ?string $fixtureUrl = null;

    protected static ?SeedFile $seeds = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$seeds = SeedFile::load(static::$seed);
        $target = getenv('LANGSYS_CONTRACT_TARGET');
        $cloneRoot = getenv('LANGSYS_CONTRACT_CLONE_ROOT');

        if (!$target || !$cloneRoot) {
            throw new RuntimeException(
                'The contract tests run against an SDK test clone, a real Langsys API (CONF-2), and none is named. '
                . 'Set LANGSYS_CONTRACT_TARGET to its origin, LANGSYS_CONTRACT_CLONE_ROOT to its langsys checkout, and NODE_EXTRA_CA_CERTS '
                . 'to the certificate it serves with: docs/local-testing.md, "Contract tests". `vendor/bin/phpunit --testsuite no-clone` runs the rest.'
            );
        }

        $node = trim((string) shell_exec('command -v node 2>/dev/null'));

        if ($node === '') {
            throw new RuntimeException('The contract fixture needs Node 18 or later, and no node is on the PATH');
        }

        $command = [$node, dirname(__DIR__) . '/contract-fixture/forwarder.mjs', '--target', $target, '--clone-root', $cloneRoot];

        if ($log = getenv('LANGSYS_CONTRACT_LOG')) {
            array_push($command, '--log', $log);
        }

        self::$process = proc_open($command, [1 => ['pipe', 'w'], 2 => STDERR], self::$pipes);

        if (!is_resource(self::$process)) {
            throw new RuntimeException('The contract fixture could not be started');
        }

        $read = [self::$pipes[1]];
        $none = null;
        $line = stream_select($read, $none, $none, 20) ? fgets(self::$pipes[1]) : false;
        $ready = $line === false ? null : json_decode($line, true);

        if (!is_array($ready) || empty($ready['ready'])) {
            self::_stopForwarder();

            throw new RuntimeException('The contract fixture did not report ready within 20s: ' . var_export($line, true));
        }

        self::$apiUrl = $ready['base_url'];
        self::$fixtureUrl = $ready['fixture_url'];
    }

    public static function tearDownAfterClass(): void
    {
        self::_stopForwarder();
        parent::tearDownAfterClass();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('langsys.api_url', self::$apiUrl ?? self::UNREACHABLE_API);
        $app['config']->set('langsys.api_key', null);
        $app['config']->set('langsys.project_id', null);
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The Client the provider builds, not the test double TestCase binds.
        $this->app->forgetInstance(Client::class);
        $this->app->forgetInstance(LangsysTranslator::class);
    }

    /**
     * Take the next unused instance of a world, name it to the forwarder from its own address,
     * and confirm its seed landed before anything spends its faults.
     *
     * @param  array{caller?: string, faults?: array}  $setup
     */
    protected function world(string $name, array $setup = []): World
    {
        $world = self::$seeds->take($name);
        $caller = $setup['caller'] ?? $world->address;

        $this->_fixture('/setup', $world->names() + ['caller' => $caller, 'faults' => [], 'reference' => null]);
        $this->_confirmSeed($world);

        if (!empty($setup['faults'])) {
            $this->_fixture('/setup', $world->names() + ['caller' => $caller, 'faults' => $setup['faults'], 'reference' => null]);
        }

        return $world;
    }

    /** Change a case's setup, such as a move to another address; what it leaves out stays. */
    protected function update(World $world, array $setup): void
    {
        $this->_fixture('/setup', $world->names() + $setup);
    }

    /** Use this world's key and project for every Client built from now on, as a new process would. */
    protected function useWorld(World $world, string $key = 'write', string $project = 'p1'): void
    {
        config()->set('langsys.api_key', $world->key($key));
        config()->set('langsys.project_id', $world->project($project));
        $this->app->forgetInstance(Client::class);
        $this->app->forgetInstance(LangsysTranslator::class);
        // A facade keeps the instance it first resolved, and the translator holds its Client.
        Langsys::clearResolvedInstance(LangsysTranslator::class);
    }

    /**
     * The phrases the world's project `role` holds, [category|null, phrase] in the order the API
     * lists them, as its owner reads the catalog at its base locale; a phrase with no category is null.
     *
     * @return list<array{0: ?string, 1: string}>
     */
    protected function registered(World $world, string $role = 'p1'): array
    {
        $answer = $this->asUser($world, '/translations?' . http_build_query(['project_id' => $world->project($role), 'locale' => self::_baseLocale($world, $role)]), ['role' => $role]);

        if ($answer['status'] !== 200) {
            $this->fail("$role's catalog answered {$answer['status']}: " . json_encode($answer['body']));
        }

        $phrases = [];

        foreach (is_array($answer['body']['data'] ?? null) ? $answer['body']['data'] : [] as $category => $entries) {
            foreach (is_array($entries) ? $entries : [] as $name => $value) {
                if (!is_array($value)) {
                    $phrases[] = [$category === '__uncategorized__' ? null : (string) $category, (string) $name];
                }
            }
        }

        return $phrases;
    }

    /**
     * The translation each phrase of the world's project holds itself at `locale`, keyed
     * "category|phrase" (category '' for none), null where it holds none, read in the catalog's data
     * form under the world's key `key`. The data form flags a translation-memory match, the same
     * text translated elsewhere, `memory_translated`; such a match is not the phrase's own and
     * reads null.
     *
     * @return array<string, ?string>
     */
    protected function own(World $world, string $locale, string $key = 'write', string $role = 'p1'): array
    {
        $answer = $this->_http('GET', self::$apiUrl . '/translations/data?' . http_build_query(['project_id' => $world->project($role), 'locale' => $locale]), ['Accept: application/json', 'X-Authorization: ' . $world->key($key)]);

        if ($answer['status'] !== 200) {
            $this->fail("$role's catalog rows at $locale answered {$answer['status']}: {$answer['raw']}");
        }

        $own = [];

        foreach (is_array($answer['body']['data'] ?? null) ? $answer['body']['data'] : [] as $category => $rows) {
            foreach (is_array($rows) ? $rows : [] as $row) {
                if (($row['type'] ?? null) !== 'phrase') {
                    continue;
                }

                $translation = empty($row['memory_translated']) && isset($row['translation']) && $row['translation'] !== '' ? (string) $row['translation'] : null;
                $own[($category === '__uncategorized__' ? '' : $category) . '|' . $row['phrase']] = $translation;
            }
        }

        return $own;
    }

    /**
     * own() once the catalog holds every named phrase ("category|phrase"). The API copies a moved
     * item's translations as it accepts the registration; this waits a few seconds in case a clone
     * defers the work.
     *
     * @param  list<string>  $phrases
     * @return array<string, ?string>
     */
    protected function ownOnceHeld(World $world, string $locale, array $phrases, string $key = 'write'): array
    {
        $deadline = microtime(true) + 15;

        do {
            $own = $this->own($world, $locale, $key);
            $missing = array_values(array_diff($phrases, array_keys($own)));

            if ($missing === []) {
                return $own;
            }

            usleep(500000);
        } while (microtime(true) < $deadline);

        $this->fail('the catalog never held ' . implode(', ', $missing) . ': ' . json_encode($own, JSON_UNESCAPED_UNICODE));
    }

    /**
     * A call to the API's user routes as the seeded user who owns the world's project `role`.
     *
     * @return array{status: int, body: mixed}
     */
    protected function asUser(World $world, string $path, array $init = []): array
    {
        $user = $world->user($init['role'] ?? 'p1');
        $headers = ['Authorization: Bearer ' . $user['token'], 'x-device-id: ' . $user['device_id'], 'X-Langsys-Capabilities: icu'];
        $answer = $this->_http($init['method'] ?? (array_key_exists('body', $init) ? 'POST' : 'GET'), self::$apiUrl . $path, ['Accept: application/json', 'Content-Type: application/json', ...$headers], array_key_exists('body', $init) ? json_encode($init['body']) : null);

        return ['status' => $answer['status'], 'body' => $answer['body']];
    }

    /**
     * The hints the clone stored for the world's projects, in the order it accepted them.
     *
     * @return list<array{project_id: string, url: string}>
     */
    protected function hints(World $world): array
    {
        $query = implode('&', array_map(fn (string $project) => 'project=' . rawurlencode($project), $world->names()['projects']));
        $answer = $this->_http('GET', self::$fixtureUrl . '/state?' . $query, []);

        if ($answer['status'] !== 200) {
            $this->fail("fixture /state answered {$answer['status']}: {$answer['raw']}");
        }

        return $answer['body']['hints'] ?? [];
    }

    private static function _baseLocale(World $world, string $role): string
    {
        foreach ($world->declared['projects'] as $project) {
            if ($project['role'] === $role) {
                return self::_formatLocale($project['seed']['base_locale'] ?? 'en-us');
            }
        }

        throw new LogicException("{$world->name} has no project $role");
    }

    /**
     * Confirm through the API that a world's seed landed before its case acts, so a seed that did
     * not land fails as one instead of passing an absence vacuously, and that no run has written to
     * the world since, as its catalog and the hints stored for it show. Every read is the project's
     * owner's, from the case's own address: an owner's read is metered against no usage and counted
     * by no duplicate guard, so the case observes none of them.
     */
    private function _confirmSeed(World $world): void
    {
        $gaps = [];

        foreach ($world->declared['projects'] as $project) {
            array_push($gaps, ...$this->_projectGaps($world, $project));
        }

        if (($stored = $this->hints($world)) !== []) {
            $gaps[] = 'the clone holds ' . count($stored) . ' hint(s) for its projects, which its seed does not: a run has used this world, so reseed the clone';
        }

        if ($gaps !== []) {
            $this->fail("seed not landed: {$world->name} " . implode('; ', $gaps));
        }
    }

    /**
     * Where what the API holds for one of a world's projects differs from its seed, as the
     * project's owner reads it: its keys on every field the key listing returns; its settings as
     * its own read returns them; the catalog at its base locale, which holds exactly what the seed
     * declares, and at each target locale where it seeds phrases or blocks; and, as each item's
     * own, a block's markup.
     *
     * @return list<string>
     */
    private function _projectGaps(World $world, array $project): array
    {
        $role = $project['role'];
        $seed = $project['seed'];
        $base = self::_formatLocale($seed['base_locale'] ?? 'en-us');
        $targets = array_map([self::class, '_formatLocale'], $seed['target_locales'] ?? []);
        $owner = fn (string $path) => $this->asUser($world, $path, ['role' => $role]);
        $query = fn (string $locale) => http_build_query(['project_id' => $project['id'], 'locale' => $locale]);
        $gaps = [];

        // The keys, on every field the key listing returns.
        $listed = $owner('/api-keys?' . http_build_query(['project_id' => $project['id']]));

        if ($listed['status'] !== 200) {
            $gaps[] = "$role's key listing answered {$listed['status']}";
        } else {
            $rows = array_column(is_array($listed['body']['data'] ?? null) ? $listed['body']['data'] : [], null, 'id');

            foreach ($world->declared['keys'] as $key) {
                if ($key['project'] !== $project['id']) {
                    continue;
                }

                if (!isset($rows[$key['id']])) {
                    $gaps[] = "key {$key['role']} ({$key['id']}) is not listed";

                    continue;
                }

                $row = $rows[$key['id']];
                $held = ['type' => $row['type'], 'ip_allowlist' => $row['ip_allowlist'] ?? null, 'active' => $row['active'] ?? null, 'write_grant_secret' => isset($row['write_grant_secret_set_at'])];
                $seeded = ['type' => $key['type'], 'ip_allowlist' => $key['ip_allowlist'], 'active' => true, 'write_grant_secret' => $key['write_grant_secret']];

                if ($held !== $seeded) {
                    $gaps[] = "key {$key['role']} is " . json_encode($held) . ', seeded ' . json_encode($seeded);
                }
            }
        }

        $locales = !empty($seed['phrases']) || !empty($seed['blocks']) ? [$base, ...$targets] : [$base];

        foreach ($locales as $locale) {
            $answer = $owner('/translations?' . $query($locale));

            if ($answer['status'] !== 200) {
                $gaps[] = "$role's catalog at $locale answered {$answer['status']}";

                continue;
            }

            $data = is_array($answer['body']['data'] ?? null) ? $answer['body']['data'] : [];

            foreach (self::_catalogGaps($seed, $locale, $base, $data) as $gap) {
                $gaps[] = "$role: $gap";
            }

            if ($locale === $base && ($extras = self::_catalogExtras($seed, $data)) !== []) {
                $gaps[] = "$role holds " . implode(', ', $extras) . ', which its seed does not: a run has used this world, so reseed the clone';
            }
        }

        // The settings the project's own read returns, as the seeder writes them.
        $read = $owner('/projects/' . rawurlencode($project['id']));

        if ($read['status'] !== 200) {
            $gaps[] = "$role's project read answered {$read['status']}";
        } else {
            $data = $read['body']['data'] ?? [];
            $settings = $data['settings']['locales'] ?? [];
            $heldTargets = array_map([self::class, '_formatLocale'], $settings['target_locales'] ?? []);
            $seededTargets = $targets;
            sort($heldTargets);
            sort($seededTargets);
            $held = [
                'website_url'                   => $data['website_url'] ?? null,
                'base_locale'                   => self::_formatLocale($settings['base_locale'] ?? ''),
                'target_locales'                => $heldTargets,
                'discovery_base_locale_only'    => $settings['discovery_base_locale_only'] ?? false,
                'machine_translate_new_phrases' => $data['settings']['ai_translator']['machine_translate_new_phrases'] ?? null,
            ];
            $seeded = [
                'website_url'                   => $seed['website_url'] ?? null,
                'base_locale'                   => $base,
                'target_locales'                => $seededTargets,
                'discovery_base_locale_only'    => $seed['discovery_base_locale_only'] ?? false,
                'machine_translate_new_phrases' => $seed['machine_translate_new_phrases'] ?? false,
            ];

            if ($held !== $seeded) {
                $gaps[] = "$role's settings are " . json_encode($held) . ', seeded ' . json_encode($seeded);
            }
        }

        return $gaps;
    }

    /** Where a catalog read at `locale` differs from the phrases and blocks a project's seed declares. */
    private static function _catalogGaps(array $seed, string $locale, string $base, array $data): array
    {
        $gaps = [];
        $check = function (mixed $served, array $phrase, string $where) use (&$gaps, $locale, $base) {
            if (!is_array($served) || !array_key_exists($phrase['phrase'], $served)) {
                $gaps[] = "\"{$phrase['phrase']}\" $where is not served at $locale";

                return;
            }

            // An untranslatable phrase is served as null; at a target locale a seeded translation as given; otherwise the API decides.
            if (($phrase['translatable'] ?? true) === false) {
                $seeded = null;
            } elseif ($locale === $base || self::_seededAt($phrase, $locale) === null) {
                return;
            } else {
                $seeded = self::_seededAt($phrase, $locale);
            }

            if ($served[$phrase['phrase']] !== $seeded) {
                $gaps[] = "\"{$phrase['phrase']}\" $where is served at $locale as " . json_encode($served[$phrase['phrase']]) . ', seeded ' . json_encode($seeded);
            }
        };

        foreach ($seed['phrases'] ?? [] as $phrase) {
            $category = self::_servedCategory($phrase['category'] ?? null);
            $check($data[$category] ?? null, $phrase, "in $category");
        }

        foreach ($seed['blocks'] ?? [] as $block) {
            $served = $data[self::_servedCategory($block['category'] ?? null)][$block['custom_id']] ?? null;

            if (!is_array($served)) {
                $gaps[] = "block {$block['custom_id']} is not served at $locale";

                continue;
            }

            // A block is served whole: outside the base locale, unless every translatable phrase in it is translated there, each reads null.
            $phrases = $block['phrases'] ?? [];
            $whole = $locale === $base || array_filter($phrases, fn (array $phrase) => ($phrase['translatable'] ?? true) !== false && self::_seededAt($phrase, $locale) === null) === [];

            foreach ($phrases as $phrase) {
                $check($served, $whole ? $phrase : ['phrase' => $phrase['phrase'], 'translatable' => false], "in block {$block['custom_id']}");
            }
        }

        return $gaps;
    }

    /**
     * What a catalog read serves that a project's seed does not declare. A world a run has already
     * written to holds what that run registered, so its absences and first reads prove nothing
     * until the clone is reseeded.
     */
    private static function _catalogExtras(array $seed, array $data): array
    {
        $phrases = [];

        foreach ($seed['phrases'] ?? [] as $phrase) {
            $phrases[json_encode([self::_servedCategory($phrase['category'] ?? null), $phrase['phrase']])] = true;
        }

        $blocks = [];

        foreach ($seed['blocks'] ?? [] as $block) {
            $blocks[json_encode([self::_servedCategory($block['category'] ?? null), $block['custom_id']])] = array_column($block['phrases'] ?? [], 'phrase');
        }

        $extras = [];

        foreach ($data as $category => $entries) {
            foreach (is_array($entries) ? $entries : [] as $name => $value) {
                $key = json_encode([(string) $category, (string) $name]);

                if (!is_array($value)) {
                    if (!isset($phrases[$key])) {
                        $extras[] = "\"$name\" in $category";
                    }

                    continue;
                }

                if (!isset($blocks[$key])) {
                    $extras[] = "block $name in $category";

                    continue;
                }

                foreach (array_keys($value) as $phrase) {
                    if (!in_array((string) $phrase, $blocks[$key], true)) {
                        $extras[] = "\"$phrase\" in block $name";
                    }
                }
            }
        }

        return $extras;
    }

    /** The translation a seeded phrase is given at a locale, if any. */
    private static function _seededAt(array $phrase, string $locale): ?string
    {
        foreach ($phrase['translations'] ?? [] as $given => $text) {
            if (self::_formatLocale($given) === $locale) {
                return $text;
            }
        }

        return null;
    }

    /** The category the catalog serves a seeded item under. */
    private static function _servedCategory(?string $category): string
    {
        return $category === null || $category === '' ? '__uncategorized__' : $category;
    }

    /** A locale as the clone stores it. */
    private static function _formatLocale(string $locale): string
    {
        return strtolower(str_replace('_', '-', $locale));
    }

    private function _fixture(string $path, array $body): void
    {
        $answer = $this->_http('POST', self::$fixtureUrl . $path, ['Content-Type: application/json'], json_encode($body));

        if ($answer['status'] < 200 || $answer['status'] >= 300) {
            $this->fail("fixture $path answered {$answer['status']}: {$answer['raw']}");
        }
    }

    /** @return array{status: int, body: mixed, raw: string} */
    private function _http(string $method, string $url, array $headers, ?string $body = null): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 60,
        ]);

        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }

        $raw = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        $raw = $raw === false ? '' : (string) $raw;

        return ['status' => $status, 'body' => json_decode($raw, true), 'raw' => $raw];
    }

    private static function _stopForwarder(): void
    {
        if (is_resource(self::$process)) {
            proc_terminate(self::$process);
            proc_close(self::$process);
        }

        self::$process = null;
    }
}
