<?php

namespace Langsys\Laravel\Tests\Release;

use League\CommonMark\CommonMarkConverter;
use PHPUnit\Framework\TestCase;

/**
 * .github/scripts/announce-release.sh announces a version in the Langsys Logs
 * channel in Mattermost, as the langsys bot (spec rule REL-1), or that a
 * release failed, and in a dry run prints the message instead of posting it.
 * The release workflow runs it after tagging and releasing a version, and
 * when a release fails; CI and a manual run run it as a dry run.
 *
 * The script runs here as it does on GitHub, against stand-ins: a `gh` that
 * serves the tag's release, the run's start and jobs, and the pull request
 * that merged HEAD, PHP's own web server playing both Packagist and a
 * Mattermost that answers 201 only to the exact post, and wrappers around jq
 * and curl that record what each call was given. CI runs these tests on
 * Linux, whose 128 KiB limit on one argument the script must respect.
 */
class ReleaseAnnouncementTest extends TestCase
{
    private const PACKAGE = 'langsys/langsys-php-laravel';
    /** A release's post, laid out as the Langsys API's deploy notice is: the heading, the facts, then the notes under a Changes heading. */
    private const HEADER = '##### langsys/langsys-php-laravel - :rocket: Release v2.0.0 successful';
    private const FACTS = "`Version` 2.0.0\n"
        . "`Registry` [Packagist](https://packagist.org/packages/langsys/langsys-php-laravel#v2.0.0)\n"
        . '`Release notes` [GitHub](https://github.com/langsys/langsys-php-laravel/releases/tag/v2.0.0)';
    private const CHANGES = "\n\n**Changes:**\n";

    /**
     * Every secret holds this, so a test can see that none is printed: the
     * server's address in its host name, which curl's own errors would name,
     * and in its path.
     */
    private const SECRET = 'SECRET-7f3a';
    private const TOKEN = 'bot-token-SECRET-7f3a';
    private const CHANNEL = 'channel-SECRET-7f3a';

    /** Notes holding what would break a JSON or shell string they were pasted into. */
    private const RISKY = "Quotes \" ' and `ticks` \$(touch /tmp/langsys-laravel-pwned) \${HOME} \\ %s\r\nLine two\r\n";

    /** @var string */
    private static $dir = '';
    /** @var resource|null */
    private static $server;
    /** @var int */
    private static $port;
    /** @var int */
    private static $closedPort;
    /** @var resource|null A socket that accepts connections and never answers. */
    private static $silent;
    /** @var string */
    private static $silentAddress;

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/langsys-laravel-announce-' . getmypid() . '-' . mt_rand();
        mkdir(self::$dir . '/bin', 0777, true);

        // gh, serving $FAKE_RELEASE's file, a 404 for "404", or failing, and
        // recording whether a secret reached its environment. Every tool the
        // stand-ins run themselves is named by its full path.
        // A run's jobs come from $FAKE_JOBS, filtered by --jq as gh filters
        // them, and the run itself from $FAKE_RUN. The pull requests that
        // merged HEAD come from $FAKE_PULLS, an error for "fail", and none
        // without it.
        file_put_contents(self::$dir . '/bin/gh', implode("\n", [
            '#!/bin/sh',
            'echo "$*" >> "$GH_LOG"',
            self::secretInEnvironment('gh'),
            'case "$*" in',
            '    *"/actions/runs/"*"/jobs"*)',
            '        [ -f "${FAKE_JOBS:-}" ] || { echo "gh: Server Error (HTTP 500)" >&2; exit 1; }',
            '        exec ' . escapeshellarg(trim((string) shell_exec('command -v jq'))) . ' -r "$4" "$FAKE_JOBS" ;;',
            '    *"/actions/runs/"*)',
            '        [ -f "${FAKE_RUN:-}" ] || { echo "gh: Server Error (HTTP 500)" >&2; exit 1; }',
            '        exec /bin/cat "$FAKE_RUN" ;;',
            '    *"/commits/"*"/pulls")',
            '        [ "${FAKE_PULLS:-}" = fail ] && { echo "gh: Server Error (HTTP 502)" >&2; exit 1; }',
            '        [ -f "${FAKE_PULLS:-}" ] && exec /bin/cat "$FAKE_PULLS"',
            '        echo "[]"; exit 0 ;;',
            'esac',
            'case "$FAKE_RELEASE" in',
            '    404) echo \'{"message": "Not Found"}\'; echo "gh: Not Found (HTTP 404)" >&2; exit 1 ;;',
            '    ""|fail) echo "gh: Server Error (HTTP 500)" >&2; exit 1 ;;',
            'esac',
            'cat "$FAKE_RELEASE"',
            '',
        ]));
        chmod(self::$dir . '/bin/gh', 0755);

        // jq and curl, each logging the longest argument and the size of the
        // environment it was given, whether an argument or the environment
        // held a secret, and, for curl, a post.
        foreach (['jq', 'curl'] as $tool) {
            $real = trim((string) shell_exec('command -v ' . $tool));
            file_put_contents(self::$dir . '/bin/' . $tool, implode("\n", [
                '#!/bin/sh',
                'longest=0',
                'for a in "$@"; do',
                '    [ "${#a}" -gt "$longest" ] && longest=${#a}',
                '    case "$a" in *' . self::SECRET . '*|*' . strtolower(self::SECRET) . '*) echo "' . $tool . ' secret in an argument" >> "$CALLS_LOG" ;; esac',
                '    [ "$a" = --data-binary ] && echo "' . $tool . ' post" >> "$CALLS_LOG"',
                'done',
                self::secretInEnvironment($tool),
                'echo "' . $tool . ' $longest $(/usr/bin/env | /usr/bin/wc -c | /usr/bin/tr -d \' \')" >> "$CALLS_LOG"',
                'exec ' . escapeshellarg($real) . ' "$@"',
                '',
            ]));
            chmod(self::$dir . '/bin/' . $tool, 0755);
        }

        file_put_contents(self::$dir . '/packagist.json', json_encode(['packages' => [self::PACKAGE => [
            ['version' => 'v2.0.0', 'version_normalized' => '2.0.0.0'],
            ['version' => 'v2.1.0', 'version_normalized' => '2.1.0.0'],
        ]]]));
        file_put_contents(self::$dir . '/expect.json', json_encode(['token' => self::TOKEN, 'channel' => self::CHANNEL]));

        // Mattermost answers 201 only to the exact post, 400 to anything else;
        // a path starting /sNNN answers NNN, for a server that refuses. Under
        // /late, Packagist lists no version on its first read.
        file_put_contents(self::$dir . '/router.php', <<<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && preg_match('#^/s(\d{3})/#', $path, $m)) {
    $expect = json_decode(file_get_contents(__DIR__ . '/expect.json'), true);
    $headers = array_change_key_case(getallheaders(), CASE_LOWER);
    $post = [
        'path' => $path,
        'authorization' => $headers['authorization'] ?? '',
        'type' => $headers['content-type'] ?? '',
        'body' => file_get_contents('php://input'),
    ];
    file_put_contents(__DIR__ . '/posts.log', json_encode($post) . "\n", FILE_APPEND);
    $body = json_decode($post['body'], true);
    $exact = preg_match('#/api/v4/posts$#', $path)
        && $post['authorization'] === 'Bearer ' . $expect['token']
        && $post['type'] === 'application/json'
        && is_array($body) && array_keys($body) === ['channel_id', 'message']
        && $body['channel_id'] === $expect['channel'] && is_string($body['message']);
    http_response_code($m[1] === '201' ? ($exact ? 201 : 400) : (int) $m[1]);
    header('Content-Type: application/json');
    echo '{"id": "post"}';
    return true;
}
if (preg_match('#^(/late)?/p2/langsys/langsys-php-laravel\.json$#', $path, $m)) {
    header('Content-Type: application/json');
    if (!empty($m[1])) {
        $reads = (int) @file_get_contents(__DIR__ . '/late.count') + 1;
        file_put_contents(__DIR__ . '/late.count', (string) $reads);
        if ($reads < 2) {
            echo '{"packages": {"langsys/langsys-php-laravel": []}}';
            return true;
        }
    }
    readfile(__DIR__ . '/packagist.json');
    return true;
}
http_response_code(404);
return true;
PHP
        );

        self::$port = self::freePort();
        do {
            self::$closedPort = self::freePort();
        } while (self::$closedPort === self::$port);
        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, self::$dir . '/router.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        for ($i = 0; $i < 100; $i++) {
            $probe = @fsockopen('127.0.0.1', self::$port, $errno, $error, 0.1);
            if ($probe) {
                fclose($probe);
                break;
            }
            usleep(50000);
        }

        self::$silent = stream_socket_server('tcp://127.0.0.1:0');
        self::$silentAddress = stream_socket_get_name(self::$silent, false);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
        if (self::$silent) {
            fclose(self::$silent);
            self::$silent = null;
        }
        ScriptRun::removeTree(self::$dir);
    }

    protected function setUp(): void
    {
        ScriptRun::requireTools('bash', 'jq', 'curl');
        foreach (['posts.log', 'calls.log', 'gh.log', 'late.count'] as $log) {
            @unlink(self::$dir . '/' . $log);
        }
        ScriptRun::removeTree(self::$dir . '/tmp');
        mkdir(self::$dir . '/tmp');
    }

    public function testATagPackagistListsIsAnnouncedOnceAsTheBot(): void
    {
        $run = $this->announce($this->release('v2.0.0', 'Short notes.'));

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertStringContainsString('Posted langsys/langsys-php-laravel v2.0.0 to Langsys Logs', $run['output']);
        $this->assertStringNotContainsString('::warning::', $run['output']);
        $this->assertSame(['api repos/langsys/langsys-php-laravel/releases/tags/v2.0.0'], $run['gh']);
        $this->assertCount(1, $run['posts']);
        $this->assertSame('/s201/' . self::SECRET . '/api/v4/posts', $run['posts'][0]['path']);
        $this->assertSame('Bearer ' . self::TOKEN, $run['posts'][0]['authorization']);
        $this->assertSame('application/json', $run['posts'][0]['type']);
        $this->assertSame(
            ['channel_id' => self::CHANNEL, 'message' => self::HEADER . "\n" . self::FACTS . self::CHANGES . 'Short notes.'],
            json_decode($run['posts'][0]['body'], true)
        );
        $this->assertStringNotContainsStringIgnoringCase(self::SECRET, $run['output']);
        $this->assertContains('curl post', $run['calls'], 'The post went around the recorder.');
        $this->assertSame([], preg_grep('/secret/', $run['calls']), 'A program the script ran was handed a secret.');
    }

    /** A real run is the default: a caller that sets no DRY_RUN posts. */
    public function testARunWithoutDryRunPosts(): void
    {
        $run = $this->announce($this->release('v2.0.0', 'Notes.'), ['DRY_RUN' => null]);

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertStringNotContainsString('::warning::', $run['output']);
        $this->assertCount(1, $run['posts']);
    }

    /** The script polls: a version Packagist lists only on a later read is announced once it does. */
    public function testAVersionPackagistListsOnALaterReadIsAnnounced(): void
    {
        $run = $this->announce($this->release('v2.0.0', 'Notes.'), [
            'PACKAGIST_REPO' => 'http://127.0.0.1:' . self::$port . '/late',
            'PACKAGIST_WAIT' => '10',
            'PACKAGIST_POLL' => '1',
        ]);

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertStringContainsString('Packagist lists langsys/langsys-php-laravel v2.0.0', $run['output']);
        $this->assertSame('2', file_get_contents(self::$dir . '/late.count'));
        $this->assertCount(1, $run['posts']);
    }

    /** A Mattermost that accepts the connection and never answers ends the post at its timeout, with a warning. */
    public function testAMattermostThatNeverAnswersEndsThePostAtItsTimeout(): void
    {
        $port = substr(self::$silentAddress, strrpos(self::$silentAddress, ':') + 1);
        $start = microtime(true);
        $run = $this->announce($this->release('v2.0.0', 'Notes.'), [
            'MATTERMOST_BASE_URL' => 'http://' . strtolower(self::SECRET) . '.localhost:' . $port . '/s201/' . self::SECRET . '/api/v4',
            'MATTERMOST_TIMEOUT' => '1',
        ]);

        $this->assertLessThan(10.0, microtime(true) - $start);
        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertStringContainsString('::warning::Langsys Logs could not be sent langsys/langsys-php-laravel v2.0.0', $run['output']);
        $this->assertStringNotContainsStringIgnoringCase(self::SECRET, $run['output']);
    }

    /** A real run that lacks a secret says so at once, before waiting for Packagist. */
    public function testARealRunWithoutASecretWarnsBeforeWaiting(): void
    {
        $start = microtime(true);
        $run = $this->announce($this->release('v9.9.9', 'Notes.'), [
            'MATTERMOST_BOT_TOKEN' => '',
            'PACKAGIST_WAIT' => '20',
            'PACKAGIST_POLL' => '1',
        ]);

        $this->assertLessThan(5.0, microtime(true) - $start);
        $this->assertStringContainsString('::warning::The Mattermost bot secrets MATTERMOST_BOT_TOKEN are not set', $run['output']);
        $this->assertSame([], $run['posts']);
    }

    /** A tag with no GitHub release reads as a release with empty notes. */
    public function testATagWithNoReleaseIsAnnouncedWithoutNotes(): void
    {
        $run = $this->announce('404', ['TAG' => 'v2.0.0']);

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertCount(1, $run['posts'], $run['output']);
        $this->assertSame(self::HEADER . "\n" . self::FACTS, json_decode($run['posts'][0]['body'], true)['message']);
    }

    /**
     * The post reads as the Langsys API's deploy notice: the heading, the
     * Version, Registry, Release notes and Duration lines, a blank line,
     * **Changes:** and the notes. The duration is the whole seconds since the
     * run's start, which a dry run reads from its own run, against a gh that
     * answers that lookup.
     */
    public function testThePostIsLaidOutAsTheDeployNotice(): void
    {
        $run = $this->announce($this->release('v2.0.0', 'Notes.'), ['DRY_RUN' => 'true', 'GITHUB_RUN_ID' => '777', 'FAKE_RUN' => $this->runStartedAgo(42)]);
        $message = $this->printedPayload($run['output'])['message'];

        $lines = explode("\n", $message);
        $this->assertSame(self::HEADER, $lines[0]);
        $this->assertSame(explode("\n", self::FACTS), array_slice($lines, 1, 3));
        $this->assertMatchesRegularExpression('/^`Duration` \d+s$/', $lines[4]);
        $this->assertSame(['', '**Changes:**', 'Notes.'], array_slice($lines, 5));
        $this->assertDuration(42, $message);
        $this->assertContains('api repos/langsys/langsys-php-laravel/actions/runs/777', $run['gh']);

        $run = $this->announce($this->release('v2.0.0', ''), ['GITHUB_RUN_ID' => '777', 'FAKE_RUN' => $this->runStartedAgo(5)]);
        $this->assertMatchesRegularExpression('/\n`Release notes` \[GitHub\]\([^)]*\)\n`Duration` \d+s\z/', json_decode($run['posts'][0]['body'], true)['message'], 'Empty notes leave the post ending at the Duration line.');
    }

    /** A run whose start cannot be read, or a run outside GitHub, with none to read, posts without the Duration line. */
    public function testAPostWithoutTheRunsStartHasNoDuration(): void
    {
        $cases = [
            'the run cannot be read' => ['777', null],
            'the start is no time' => ['777', 'yesterday'],
            'no run, outside GitHub' => [null, gmdate('Y-m-d\TH:i:s\Z', time() - 42)],
        ];

        foreach ($cases as $case => [$id, $at]) {
            $env = ['GITHUB_RUN_ID' => $id, 'FAKE_RUN' => $at === null ? null : $this->runStartedAgo(0, $at)];
            $run = $this->announce($this->release('v2.0.0', 'Notes.'), $env);
            $this->assertSame(0, $run['exit'], "$case\n" . $run['output']);
            $this->assertStringNotContainsString('::warning::', $run['output'], $case);
            $this->assertSame(self::HEADER . "\n" . self::FACTS . self::CHANGES . 'Notes.', json_decode($run['posts'][0]['body'], true)['message'], $case);
        }
    }

    public function testAServerAddressEndingInASlashPostsToTheSameEndpoint(): void
    {
        $base = 'http://' . strtolower(self::SECRET) . '.localhost:' . self::$port . '/s201/' . self::SECRET . '/api/v4/';
        $run = $this->announce($this->release('v2.0.0', 'Notes.'), ['MATTERMOST_BASE_URL' => $base]);

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertStringNotContainsString('::warning::', $run['output']);
        $this->assertSame(['/s201/' . self::SECRET . '/api/v4/posts'], array_column($run['posts'], 'path'));
    }

    /** The notes come last, under the facts and a Changes heading, which empty notes leave out. */
    public function testTheNotesAsAnnounced(): void
    {
        $zw = "\u{200B}";
        $fence = "Intro\n```php\n";
        $cases = [
            'none leave the post ending at its last fact' => ['', null],
            'only blank lines and carriage returns leave the post ending at its last fact' => ["\r\n\n  \r\n", null],
            'carriage returns and trailing blank lines go' => ["One\r\nTwo\r\n\r\n", "One\nTwo"],
            'exactly 3,000 code points stay whole' => [str_repeat('é', 3000), str_repeat('é', 3000)],
            'more are cut at 3,000 code points, not bytes' => [str_repeat('é', 3001), str_repeat('é', 3000) . '…'],
            'a character outside the BMP is one code point, never split' => [str_repeat('😀', 3001), str_repeat('😀', 3000) . '…'],
            'a cut inside a code block adds nothing after the ellipsis' => [$fence . str_repeat('x', 3100), $fence . str_repeat('x', 3000 - strlen($fence)) . '…'],
            'every @all, @channel and @here notifies no one, in any case and inside a word' => [
                'Ping @channel, @Here and @ALL: also @allison and me@here.com.',
                "Ping @{$zw}channel, @{$zw}Here and @{$zw}ALL: also @{$zw}allison and me@{$zw}here.com.",
            ],
            'other @ words stay as written' => ['Needs @babel/core and @alice.', 'Needs @babel/core and @alice.'],
            // Mattermost decodes character references before it looks for
            // mentions, and joins the text around them.
            'a mention written with character references notifies no one' => [
                'Ping &#64;channel, &#x040;here, &commat;all, @&#99;hannel, &#0064;&#X41;ll and @H&#x45;re.',
                "Ping &#64;{$zw}channel, &#x040;{$zw}here, &commat;{$zw}all, @{$zw}&#99;hannel, &#0064;{$zw}&#X41;ll and @{$zw}H&#x45;re.",
            ],
            'another @ word written with a reference stays as written' => ['Needs &#64;babel/core.', 'Needs &#64;babel/core.'],
            // Mattermost decodes a reference only when it ends in ;, and
            // reads any number of leading zeros.
            'a reference without its semicolon is plain text' => ['See &#64channel and @&#99hannel.', 'See &#64channel and @&#99hannel.'],
            'a reference with many leading zeros still counts' => ['Ping &#00000000064;here.', "Ping &#00000000064;{$zw}here."],
            'a mention the cut ends on still notifies no one' => [str_repeat('a', 2996) . '@allison more', str_repeat('a', 2996) . "@{$zw}all…"],
            'a line that reads as a workflow command is text' => ['::error::not a command', '::error::not a command'],
        ];

        foreach ($cases as $case => [$body, $notes]) {
            $this->assertSame(
                self::HEADER . "\n" . self::FACTS . ($notes === null ? '' : self::CHANGES . $notes),
                $this->dryRunMessage($this->release('v2.0.0', $body)),
                $case
            );
        }
    }

    /**
     * However the cut leaves a code block or a list, both of Mattermost's
     * renderers show the links among the facts above the notes as links:
     * CommonMark, as its mobile apps read a post, and its fork of marked, as
     * the web and desktop apps do (tests/Release/marked). Nothing follows the
     * ellipsis.
     */
    public function testACutLeavesTheLinksAsLinks(): void
    {
        ScriptRun::requireTools('node');
        $cases = [
            'inside a fenced code block' => "Intro\n```php\n" . str_repeat("echo 1;\n", 500),
            'inside one under a list item' => "- Item:\n\n  ```php\n" . str_repeat("  echo 1;\n", 400),
            'inside one on a list item\'s marker line' => "- ```bash\n" . str_repeat("  echo 1\n", 400),
            'inside a list item\'s paragraph' => "- Item\n  " . str_repeat('word ', 700),
        ];

        foreach ($cases as $case => $body) {
            $message = $this->dryRunMessage($this->release('v2.0.0', $body));
            $this->assertStringEndsWith('…', $message, $case);
            $renderings = [
                'CommonMark' => (string) (new CommonMarkConverter())->convert($message),
                'marked' => $this->renderWithMarked($message),
            ];
            foreach ($renderings as $renderer => $html) {
                $this->assertStringContainsString('<a href="https://packagist.org/packages/langsys/langsys-php-laravel#v2.0.0">Packagist</a>', $html, "$case, $renderer");
                $this->assertStringContainsString('<a href="https://github.com/langsys/langsys-php-laravel/releases/tag/v2.0.0">GitHub</a>', $html, "$case, $renderer");
            }
        }
    }

    /**
     * The control: below notes cut inside a code block at the margin, or just
     * after its closing fence, the links would sit in a code block, as
     * CommonMark reads the post. Mattermost's marked fork shows a block left
     * open at the end of a post as plain text, so only CommonMark can show it.
     */
    public function testLinksBelowCutNotesWouldBeCode(): void
    {
        $cases = [
            'cut inside a code block' => "Intro\n```php\n" . str_repeat("echo 1;\n", 500),
            'cut just after its closing fence' => str_repeat('a', 2990) . "\n```php\n```",
        ];

        foreach ($cases as $case => $body) {
            $message = $this->dryRunMessage($this->release('v2.0.0', $body));
            $above = self::HEADER . "\n" . self::FACTS . self::CHANGES;
            $this->assertStringStartsWith($above, $message, $case);
            $below = self::HEADER . "\n" . substr($message, strlen($above)) . "\n\n" . self::FACTS;

            $this->assertStringContainsString('<a href=', (string) (new CommonMarkConverter())->convert($message), $case);
            $this->assertStringNotContainsString('<a href=', (string) (new CommonMarkConverter())->convert($below), $case);
        }
    }

    /**
     * The version is out when a real run starts, so nothing in it fails: what
     * would cost the post is a warning naming no host and no token.
     */
    public function testAProblemInARealRunIsAWarning(): void
    {
        $release = $this->release('v2.0.0', 'Notes.');
        $secrets = 'The Mattermost bot secrets %s are not set, so Langsys Logs was not told';
        $notPosted = 'Langsys Logs could not be sent langsys/langsys-php-laravel v2.0.0';
        $cases = [
            'Mattermost answers 500' => [$release, ['STATUS' => 500], $notPosted, 1],
            'nothing listens at Mattermost' => [$release, ['STATUS' => 'closed'], $notPosted, 0],
            'the server is not set' => [$release, ['MATTERMOST_BASE_URL' => ''], sprintf($secrets, 'MATTERMOST_BASE_URL'), 0],
            'the token is not set' => [$release, ['MATTERMOST_BOT_TOKEN' => ''], sprintf($secrets, 'MATTERMOST_BOT_TOKEN'), 0],
            'the channel is not set' => [$release, ['MATTERMOST_BOT_CHANNEL_ID' => ''], sprintf($secrets, 'MATTERMOST_BOT_CHANNEL_ID'), 0],
            'no secret is set, though a dry run would be told they are' => [
                $release,
                ['MATTERMOST_BASE_URL' => '', 'MATTERMOST_BOT_TOKEN' => '', 'MATTERMOST_BOT_CHANNEL_ID' => ''],
                sprintf($secrets, 'MATTERMOST_BASE_URL, MATTERMOST_BOT_TOKEN, MATTERMOST_BOT_CHANNEL_ID'),
                0,
            ],
            'Packagist never lists the version' => [
                $this->release('v9.9.9', 'Notes.'),
                ['PACKAGIST_WAIT' => '2', 'PACKAGIST_POLL' => '1'],
                'Packagist does not list langsys/langsys-php-laravel v9.9.9 yet, so Langsys Logs was not told',
                0,
            ],
            'the release cannot be read' => ['fail', ['TAG' => 'v2.0.0'], 'The release of v2.0.0 could not be read, so Langsys Logs was not told', 0],
            'no tag is given' => [$release, ['TAG' => ''], 'No tag was given, so Langsys Logs was not told', 0],
            'a tag that is not a version\'s, such as one with a line break' => [$release, ['TAG' => "v1\n::error::x"], 'The tag given is not a version tag, so Langsys Logs was not told', 0],
            'no package is given' => [$release, ['PACKAGE' => null], 'PACKAGE is not set, so Langsys Logs was not told', 0],
            'no repository is given' => [$release, ['GITHUB_REPOSITORY' => null], 'GITHUB_REPOSITORY is not set, so Langsys Logs was not told', 0],
        ];

        foreach ($cases as $case => [$given, $env, $warning, $postsSent]) {
            $run = $this->announce($given, $env);

            $this->assertSame(0, $run['exit'], "$case\n" . $run['output']);
            $this->assertStringContainsString('::warning::' . $warning, $run['output'], $case);
            $this->assertDoesNotMatchRegularExpression('/^::error::/m', $run['output'], $case);
            $this->assertStringNotContainsStringIgnoringCase(self::SECRET, $run['output'], $case);
            $this->assertCount($postsSent, $run['posts'], $case);
        }
    }

    /**
     * A Packagist that accepts the connection and never answers ends each
     * read at its own timeout, never retried, so the wait ends on time.
     */
    public function testAPackagistThatNeverAnswersEndsEachReadAtItsOwnTimeout(): void
    {
        $start = microtime(true);
        $run = $this->announce($this->release('v2.0.0', 'Notes.'), [
            'PACKAGIST_REPO' => 'http://' . self::$silentAddress,
            'PACKAGIST_TIMEOUT' => '1',
            'PACKAGIST_WAIT' => '2',
            'PACKAGIST_POLL' => '1',
        ]);

        // About 3 seconds; a read on the default 20-second timeout takes 20.
        $this->assertLessThan(10.0, microtime(true) - $start);
        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertStringContainsString('::warning::Packagist does not list langsys/langsys-php-laravel v2.0.0 yet, so Langsys Logs was not told', $run['output']);
        $this->assertSame([], $run['posts']);
    }

    /**
     * curl reads the address and the token from a config file, as quoted
     * strings: a quote or a backslash in a secret reaches Mattermost whole.
     */
    public function testASecretWithAQuoteOrABackslashReachesMattermostWhole(): void
    {
        $token = 'bot-"tok\\en\\-SECRET-7f3a';
        $run = $this->announce($this->release('v2.0.0', 'Notes.'), ['MATTERMOST_BOT_TOKEN' => $token]);

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertCount(1, $run['posts'], $run['output']);
        $this->assertSame('Bearer ' . $token, $run['posts'][0]['authorization']);
    }

    /** A real run reads the secrets' values and never what a dry run is told. */
    public function testARealRunReadsTheSecretsNotWhetherTheyAreSaidToBeSet(): void
    {
        $run = $this->announce($this->release('v2.0.0', 'Notes.'), [
            'HAS_MATTERMOST_BASE_URL' => 'false',
            'HAS_MATTERMOST_BOT_TOKEN' => 'false',
            'HAS_MATTERMOST_BOT_CHANNEL_ID' => 'false',
        ]);

        $this->assertStringNotContainsString('::warning::', $run['output']);
        $this->assertCount(1, $run['posts']);
    }

    /** A dry run is CI's check that the step works, so a problem that would cost the post fails it. */
    public function testADryRunFailsWhereARealRunWouldLoseThePost(): void
    {
        $cases = [
            'the tag\'s release cannot be read' => ['fail', ['TAG' => 'v2.0.0'], 'The release of v2.0.0 could not be read'],
            'the latest release cannot be read' => ['fail', ['TAG' => ''], 'The latest release could not be read'],
            'a tag that is not a version\'s, such as one with a line break' => ['fail', ['TAG' => "v1\n::error::x"], 'The tag given is not a version tag'],
        ];

        foreach ($cases as $case => [$given, $env, $error]) {
            $run = $this->announce($given, ['DRY_RUN' => 'true'] + $env);

            $this->assertSame(1, $run['exit'], "$case\n" . $run['output']);
            $this->assertStringContainsString('::error::' . $error, $run['output'], $case);
            $this->assertDoesNotMatchRegularExpression('/^::error::x/m', $run['output'], $case);
        }
    }

    /**
     * What a dry run cannot do itself, it reports, and prints the payload. It
     * is told only whether each secret is set, never a value.
     */
    public function testADryRunReportsWhatARealRunWouldDo(): void
    {
        $none = ['MATTERMOST_BASE_URL' => '', 'MATTERMOST_BOT_TOKEN' => '', 'MATTERMOST_BOT_CHANNEL_ID' => ''];
        $cases = [
            'the secrets are set, and no value is needed' => [$none, 'v2.0.0', 'Dry run: the Mattermost bot secrets are set.'],
            'two secrets are not set, though their values are' => [
                ['HAS_MATTERMOST_BOT_TOKEN' => 'false', 'HAS_MATTERMOST_BOT_CHANNEL_ID' => ''],
                'v2.0.0',
                '::warning::Dry run: the Mattermost bot secrets MATTERMOST_BOT_TOKEN, MATTERMOST_BOT_CHANNEL_ID are not set.',
            ],
            'Packagist does not list the version' => [[], 'v9.9.9', '::warning::Packagist does not list langsys/langsys-php-laravel v9.9.9; a real run would not announce it'],
        ];

        foreach ($cases as $case => [$env, $tag, $report]) {
            $run = $this->announce($this->release($tag, 'Notes.'), ['DRY_RUN' => 'true'] + $env);

            $this->assertSame(0, $run['exit'], "$case\n" . $run['output']);
            $this->assertStringContainsString($report, $run['output'], $case);
            $this->assertNotNull($this->printedPayload($run['output']), $case);
            $this->assertSame([], $run['posts'], $case);
            $this->assertStringNotContainsStringIgnoringCase(self::SECRET, $run['output'], $case);
        }
    }

    /** With no tag, as in CI, a dry run announces the latest release, read by its tag as a real run reads a release. */
    public function testADryRunWithNoTagAnnouncesTheLatestRelease(): void
    {
        $run = $this->announce($this->release('v2.1.0', 'Notes of 2.1.0.'), ['DRY_RUN' => 'true', 'TAG' => '']);

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertSame([
            'api repos/langsys/langsys-php-laravel/releases/latest',
            'api repos/langsys/langsys-php-laravel/releases/tags/v2.1.0',
        ], $run['gh']);
        $this->assertStringContainsString('Packagist lists langsys/langsys-php-laravel v2.1.0', $run['output']);
        $this->assertStringNotContainsString('::warning::', $run['output']);
        $this->assertSame(
            str_replace('2.0.0', '2.1.0', self::HEADER . "\n" . self::FACTS) . self::CHANGES . 'Notes of 2.1.0.',
            $this->printedPayload($run['output'])['message']
        );
    }

    /**
     * The dry run prints the payload with workflow commands stopped, under a
     * token no release can know in advance, and the channel as its secret's
     * name: a run outside GitHub masks nothing.
     */
    public function testADryRunPrintsThePayloadWithWorkflowCommandsStopped(): void
    {
        $tokens = [];
        foreach ([1, 2] as $attempt) {
            $output = $this->announce($this->release('v2.0.0', '::error::not a command'), ['DRY_RUN' => 'true'])['output'];
            $this->assertMatchesRegularExpression('/^::stop-commands::([0-9a-f]{32})\n\{.*\n\}\n::\1::\n\z/ms', strstr($output, '::stop-commands::'));
            $this->assertStringNotContainsString('::error::', strstr($output, '::stop-commands::', true));
            $this->assertSame('<MATTERMOST_BOT_CHANNEL_ID>', $this->printedPayload($output)['channel_id']);
            preg_match('/::stop-commands::([0-9a-f]{32})/', $output, $m);
            $tokens[] = $m[1];
        }

        $this->assertNotSame($tokens[0], $tokens[1]);
    }

    /**
     * Notes holding quotes, backticks, $(…), carriage returns and more than
     * 128 KiB of multi-byte text arrive intact, cut on a code point, in
     * seconds. Linux refuses one argument or one environment variable over
     * 128 KiB, so the notes go as neither: Linux would refuse them outright,
     * and anywhere the wrappers record what each jq and curl call was given.
     */
    public function testNotesBeyondWhatOneArgumentHoldsArriveIntact(): void
    {
        $kept = str_replace("\r", '', self::RISKY);
        $start = microtime(true);
        $run = $this->announce($this->release('v2.0.0', self::RISKY . str_repeat('é', 70000)));

        $this->assertLessThan(10.0, microtime(true) - $start);
        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertCount(1, $run['posts'], $run['output']);
        $this->assertSame(
            self::HEADER . "\n" . self::FACTS . self::CHANGES . $kept . str_repeat('é', 3000 - strlen($kept)) . '…',
            json_decode($run['posts'][0]['body'], true)['message']
        );
        $this->assertFileDoesNotExist('/tmp/langsys-laravel-pwned');

        $sizes = preg_grep('/^\w+ \d+ \d+$/', $run['calls']);
        $this->assertNotEmpty($sizes);
        foreach ($sizes as $call) {
            [$tool, $longest, $environment] = explode(' ', $call);
            $this->assertLessThan(4096, (int) $longest, "$tool was given the notes as an argument.");
            $this->assertLessThan(65536, (int) $environment, "$tool was given the notes in its environment.");
        }
    }

    /** The control: the same notes pasted into the JSON by hand break it. */
    public function testNotesPastedIntoJsonByHandBreakIt(): void
    {
        $this->assertNull(json_decode('{"message": "' . self::RISKY . str_repeat('é', 70000) . '"}', true));
    }

    /**
     * Every pass over the whole notes is linear: jq's regular expressions take
     * many seconds over 125,000 characters of carriage returns, and over long
     * runs of white space with text after them.
     */
    public function testLongNotesAreReadQuickly(): void
    {
        $cases = [
            'carriage returns throughout' => substr(str_repeat("- a change\r\n", 10417), 0, 125000),
            'long runs of white space' => str_repeat("  \r\n", 30000) . 'x',
            'mentions throughout' => str_repeat('@all ', 25000),
        ];

        foreach ($cases as $case => $body) {
            $start = microtime(true);
            $this->dryRunMessage($this->release('v2.0.0', $body));
            $this->assertLessThan(5.0, microtime(true) - $start, $case);
        }
    }

    /**
     * A release that failed is reported with the run's page and the job that
     * failed, as the bot, with the version once the run knew it, whatever
     * HEAD's markers say, through the same post as an announcement.
     */
    public function testAFailedReleaseIsReported(): void
    {
        $run = $this->notice("Merge it\n\n[bump:minor] [skip notification]", ['Tests / PHP 8.2 · Laravel 11.*', 'Release']);

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertStringContainsString('Posted the failure notice for langsys/langsys-php-laravel to Langsys Logs', $run['output']);
        $this->assertSame([
            'api --paginate repos/langsys/langsys-php-laravel/commits/<HEAD>/pulls',
            'api repos/langsys/langsys-php-laravel/actions/runs/4242/jobs?per_page=100 --jq [.jobs[] | select(.conclusion == "failure") | .name][0] // empty',
            'api repos/langsys/langsys-php-laravel/actions/runs/4242',
        ], $run['gh']);
        $this->assertCount(1, $run['posts']);
        $this->assertSame('Bearer ' . self::TOKEN, $run['posts'][0]['authorization']);
        $this->assertSame(
            ['channel_id' => self::CHANNEL, 'message' => "##### langsys/langsys-php-laravel - :rotating_light: Release failed\n"
                . "`Failed at` Tests / PHP 8.2 · Laravel 11.*\n"
                . '`Run` [4242](https://github.com/langsys/langsys-php-laravel/actions/runs/4242)'],
            json_decode($run['posts'][0]['body'], true),
            'Before the run has its version, the notice has no Version line; a run whose start cannot be read, no Duration line.'
        );
        $this->assertSame([], preg_grep('/secret/', $run['calls']), 'A program the script ran was handed a secret.');

        $run = $this->notice("Merge it\n\n[bump:minor]", ['Release'], ['VERSION' => '2.1.0', 'FAKE_RUN' => $this->runStartedAgo(42)]);
        $message = json_decode($run['posts'][0]['body'], true)['message'];
        $this->assertMatchesRegularExpression('/\n`Duration` (\d+)s\z/', $message);
        $this->assertSame(
            "##### langsys/langsys-php-laravel - :rotating_light: Release v2.1.0 failed\n"
            . "`Version` 2.1.0\n"
            . "`Failed at` Release\n"
            . '`Run` [4242](https://github.com/langsys/langsys-php-laravel/actions/runs/4242)',
            preg_replace('/\n`Duration` \d+s\z/', '', $message)
        );
        $this->assertDuration(42, $message);
    }

    /**
     * Whether HEAD withheld its release is read from its text, as the release
     * reads it: through the pull request that merged it, whose merge commit
     * GitHub wrapped, so a sentence that names [bump:none] withholds nothing.
     * A notice whose pull request cannot be read is posted.
     */
    public function testTheFailureNoticeReadsHeadThroughItsPullRequest(): void
    {
        $sentence = 'To merge without releasing, a pull request ends its description with [bump:none]';
        $wrapped = "Add a feature (#7)\n\nTo merge without releasing, a pull request ends its description with\n[bump:none]";

        $run = $this->notice($wrapped, ['Release'], [], null, ['number' => 7, 'body' => $sentence]);
        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertCount(1, $run['posts'], $run['output']);

        $run = $this->notice($wrapped, ['Release']);
        $this->assertSame([], $run['posts'], 'With no pull request, the message is the text, and its [bump:none] withholds the release.');

        $run = $this->notice($wrapped, ['Release'], [], null, 'fail');
        $this->assertCount(1, $run['posts'], 'A pull request that cannot be read withholds nothing.');

        $run = $this->notice("Hold (#7)\n\n[bump:none]", ['Release'], [], null, ['number' => 7, 'body' => '[bump:none]']);
        $this->assertSame([], $run['posts'], $run['output']);
    }

    /** A merge carrying [bump:none] released nothing, so no failure is reported, unless its commit carries a version tag. */
    public function testAMergeThatReleasesNothingReportsNoFailure(): void
    {
        $run = $this->notice("Merge it\n\n[bump:none] [deploy_summary]", ['Tests / PHP 8.2 · Laravel 11.*']);
        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertStringContainsString('[bump:none] on HEAD: this merge released nothing, so no failure is reported', $run['output']);
        $this->assertSame([], $run['posts']);

        $run = $this->notice("Merge it\n\nWe never say [bump:none] in a sentence.", ['Release']);
        $this->assertCount(1, $run['posts'], 'A marker named in a sentence withheld the notice.');

        $run = $this->notice("Merge it\n\n[bump:none] [version:2.1.0]", ['Release']);
        $this->assertCount(1, $run['posts'], 'An explicit version outranks [bump:none].');

        $run = $this->notice("Merge it\n\n[bump:none]", ['Release'], [], 'v2.0.1');
        $this->assertCount(1, $run['posts'], 'A re-run of a tagged commit releases it whatever its markers say.');
    }

    /** What a failure notice cannot learn, it does without; what would cost the post is a warning. */
    public function testAFailureNoticeNeverFails(): void
    {
        $run = $this->notice("Merge it", null);
        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertStringEndsWith("\n`Failed at` the release\n`Run` [4242](https://github.com/langsys/langsys-php-laravel/actions/runs/4242)", json_decode($run['posts'][0]['body'], true)['message']);

        $cases = [
            'no run is named' => [['GITHUB_RUN_ID' => null], 'GITHUB_RUN_ID is not a run\'s id, so Langsys Logs was not told'],
            'a run id that is no number' => [['GITHUB_RUN_ID' => "1\n::error::x"], 'GITHUB_RUN_ID is not a run\'s id, so Langsys Logs was not told'],
            'a version that is no version' => [['VERSION' => '2.0.0 [x](y)'], 'The version given is not a version, so Langsys Logs was not told'],
            'Mattermost answers 500' => [['STATUS' => 500], 'Langsys Logs could not be sent the failure notice for langsys/langsys-php-laravel'],
            'the token is not set' => [['MATTERMOST_BOT_TOKEN' => ''], 'The Mattermost bot secrets MATTERMOST_BOT_TOKEN are not set, so Langsys Logs was not told'],
        ];
        foreach ($cases as $case => [$env, $warning]) {
            $run = $this->notice("Merge it", ['Release'], $env);
            $this->assertSame(0, $run['exit'], "$case\n" . $run['output']);
            $this->assertStringContainsString('::warning::' . $warning, $run['output'], $case);
            $this->assertDoesNotMatchRegularExpression('/^::error::/m', $run['output'], $case);
            $this->assertStringNotContainsStringIgnoringCase(self::SECRET, $run['output'], $case);
        }
    }

    // ------------------------------------------------------------------

    private static function secretInEnvironment(string $tool): string
    {
        return '/usr/bin/env | grep -qi ' . escapeshellarg(self::SECRET) . ' && echo "' . $tool . ' secret in its environment" >> "$CALLS_LOG"';
    }

    private static function freePort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = stream_socket_get_name($probe, false);
        fclose($probe);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    /** A release as GitHub's API gives it. */
    private function release(string $tag, string $body, bool $flagged = false): array
    {
        return [
            'tag_name' => $tag,
            'body' => $body,
            'prerelease' => $flagged,
            'html_url' => 'https://github.com/langsys/langsys-php-laravel/releases/tag/' . $tag,
        ];
    }

    /**
     * Run the script as the workflow does. $release is what the stand-in gh
     * serves: a release, '404' for a tag with none, or 'fail'. Mattermost
     * answers with STATUS (201 to the exact post unless given), or does not
     * listen for 'closed'. A variable given as null is not set.
     *
     * @param array|string $release
     * @return array{exit: int, output: string, posts: array, calls: string[], gh: string[]}
     */
    private function announce($release, array $env = []): array
    {
        $file = self::$dir . '/release.json';
        @unlink($file);
        if (is_array($release)) {
            file_put_contents($file, json_encode($release));
        }

        $status = $env['STATUS'] ?? 201;
        $cwd = $env['CWD'] ?? self::$dir;
        unset($env['STATUS'], $env['CWD']);
        $port = $status === 'closed' ? self::$closedPort : self::$port;

        $env += [
            'PATH' => self::$dir . '/bin:' . getenv('PATH'),
            'HOME' => self::$dir,
            'GITHUB_REPOSITORY' => self::PACKAGE,
            'PACKAGE' => self::PACKAGE,
            'TAG' => is_array($release) ? $release['tag_name'] : 'v2.0.0',
            'FAKE_RELEASE' => is_array($release) ? $file : $release,
            'GH_LOG' => self::$dir . '/gh.log',
            'CALLS_LOG' => self::$dir . '/calls.log',
            'MATTERMOST_BASE_URL' => 'http://' . strtolower(self::SECRET) . '.localhost:' . $port . '/s' . (is_int($status) ? $status : 201) . '/' . self::SECRET . '/api/v4',
            'MATTERMOST_BOT_TOKEN' => self::TOKEN,
            'MATTERMOST_BOT_CHANNEL_ID' => self::CHANNEL,
            'HAS_MATTERMOST_BASE_URL' => 'true',
            'HAS_MATTERMOST_BOT_TOKEN' => 'true',
            'HAS_MATTERMOST_BOT_CHANNEL_ID' => 'true',
            'DRY_RUN' => 'false',
            'PACKAGIST_REPO' => 'http://127.0.0.1:' . self::$port,
            'PACKAGIST_WAIT' => '0',
            'TMPDIR' => self::$dir . '/tmp',
        ];

        $run = ScriptRun::run('announce-release.sh', $cwd, $env);
        $this->assertSame([], array_values(array_diff(scandir(self::$dir . '/tmp'), ['.', '..'])), 'The run left files behind, the token among them.');

        $posts = [];
        foreach ($this->takeLog('posts.log') as $line) {
            $posts[] = json_decode($line, true);
        }

        return $run + ['posts' => $posts, 'calls' => $this->takeLog('calls.log'), 'gh' => $this->takeLog('gh.log')];
    }

    /** A run as GitHub's API gives it, started $seconds ago, or at $at. */
    private function runStartedAgo(int $seconds, ?string $at = null): string
    {
        $file = self::$dir . '/run.json';
        file_put_contents($file, json_encode(['id' => 777, 'run_started_at' => $at ?? gmdate('Y-m-d\TH:i:s\Z', time() - $seconds)]));

        return $file;
    }

    /** The post's Duration line gives about the seconds since the run's start: the test's own time adds a few. */
    private function assertDuration(int $seconds, string $message): void
    {
        $this->assertMatchesRegularExpression('/\n`Duration` (\d+)s(\n|\z)/', $message);
        preg_match('/\n`Duration` (\d+)s/', $message, $m);
        $this->assertGreaterThanOrEqual($seconds, (int) $m[1]);
        $this->assertLessThan($seconds + 10, (int) $m[1]);
    }

    /**
     * Run the failure notice as the release workflow does, from a checkout
     * whose HEAD has the message given, and a tag when one is given. The run's
     * jobs that failed are named in $failed; null makes the jobs unreadable.
     * $pull is the pull request GitHub lists as merging HEAD (its number and
     * description), or 'fail' for a lookup that fails; without one GitHub
     * lists none. In the gh log, HEAD's commit reads as <HEAD>.
     *
     * @param array{number: int, body: string}|string|null $pull
     */
    private function notice(string $message, ?array $failed, array $env = [], ?string $tag = null, $pull = null): array
    {
        $repo = self::$dir . '/repo';
        ScriptRun::removeTree($repo);
        mkdir($repo);
        file_put_contents(self::$dir . '/message', $message);
        $git = 'HOME=' . escapeshellarg(self::$dir) . ' GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null'
            . ' GIT_AUTHOR_NAME=Dev GIT_AUTHOR_EMAIL=dev@example.com GIT_COMMITTER_NAME=Dev GIT_COMMITTER_EMAIL=dev@example.com'
            . ' git -C ' . escapeshellarg($repo);
        exec("$git init -q && $git commit -q --allow-empty --cleanup=verbatim -F " . escapeshellarg(self::$dir . '/message')
            . ($tag === null ? '' : " && $git tag " . escapeshellarg($tag)) . " && $git rev-parse HEAD 2>&1", $out, $status);
        $this->assertSame(0, $status, implode("\n", $out));
        $head = end($out);

        $pulls = self::$dir . '/pulls.json';
        @unlink($pulls);
        if (is_array($pull)) {
            file_put_contents($pulls, json_encode([$pull + ['merge_commit_sha' => $head, 'merged_at' => '2026-12-11T12:00:00Z']]));
        }

        $jobs = self::$dir . '/jobs.json';
        @unlink($jobs);
        if ($failed !== null) {
            $list = [['name' => 'Tests / Parse all sources against the 8.1 floor', 'conclusion' => 'success']];
            foreach ($failed as $name) {
                $list[] = ['name' => $name, 'conclusion' => 'failure'];
            }
            file_put_contents($jobs, json_encode(['jobs' => $list]));
        }

        $run = $this->announce('fail', $env + [
            'NOTICE' => 'failure',
            'TAG' => null,
            'GITHUB_RUN_ID' => '4242',
            'FAKE_JOBS' => $failed === null ? null : $jobs,
            'FAKE_PULLS' => $pull === 'fail' ? 'fail' : (is_array($pull) ? $pulls : null),
            'CWD' => $repo,
        ]);

        return ['gh' => str_replace($head, '<HEAD>', $run['gh'])] + $run;
    }

    private function takeLog(string $name): array
    {
        $path = self::$dir . '/' . $name;
        if (!is_file($path)) {
            return [];
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        unlink($path);

        return $lines;
    }

    private function dryRunMessage(array $release): string
    {
        $run = $this->announce($release, ['DRY_RUN' => 'true']);
        $this->assertSame(0, $run['exit'], $run['output']);
        $payload = $this->printedPayload($run['output']);
        $this->assertIsArray($payload, $run['output']);
        $this->assertSame(['channel_id', 'message'], array_keys($payload));

        return $payload['message'];
    }

    /** HTML as Mattermost's fork of marked renders the Markdown. */
    private function renderWithMarked(string $markdown): string
    {
        $process = proc_open(
            ['node', __DIR__ . '/marked/render.js'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        fwrite($pipes[0], $markdown);
        fclose($pipes[0]);
        $html = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $errors);

        return $html;
    }

    private function printedPayload(string $output): ?array
    {
        $printed = ScriptRun::stopped($output);

        return $printed === null ? null : json_decode($printed, true);
    }
}
