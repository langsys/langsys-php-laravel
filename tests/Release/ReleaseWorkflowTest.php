<?php

namespace Langsys\Laravel\Tests\Release;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The workflows that release and announce (spec rules REL-1 and REL-2). A
 * test of a script passes whatever wraps it, so the wrapping is read here:
 * what starts each run, the order of its steps, what each step is handed, and
 * the shell the workflow runs inline, run against a stand-in gh.
 */
class ReleaseWorkflowTest extends TestCase
{
    private const SECRETS = ['MATTERMOST_BASE_URL', 'MATTERMOST_BOT_TOKEN', 'MATTERMOST_BOT_CHANNEL_ID'];

    /** @var string */
    private $dir = '';

    protected function tearDown(): void
    {
        ScriptRun::removeTree($this->dir);
    }

    /** A push to main is released; CI runs on its own only for pull requests and by hand. */
    public function testAPushToMainIsReleasedAndRunsTheCiOnce(): void
    {
        $release = $this->workflow('release.yml');
        $ci = $this->workflow('ci.yml');

        $this->assertSame(['main'], $release['on']['push']['branches']);
        $this->assertSame(['./.github/workflows/ci.yml'], [$release['jobs']['ci']['uses']]);
        $this->assertSame("github.event_name == 'push'", $release['jobs']['ci']['if']);
        $this->assertSame('ci', $release['jobs']['release']['needs']);
        $this->assertSame("github.event_name == 'push'", $release['jobs']['release']['if']);
        $this->assertArrayHasKey('workflow_call', $ci['on']);
        $this->assertArrayHasKey('pull_request', $ci['on']);
        $this->assertArrayNotHasKey('push', $ci['on'], 'CI would run twice on a merge.');
    }

    /**
     * Pushes release one at a time, in the order they reached main: the whole
     * run, its tests included, waits in one queue, never cancelled, so a later
     * merge with quicker tests cannot release first. A pull request's or a
     * manual run's group is its own id, so it never waits in the queue. No
     * job has a group of its own, and neither does CI, whose group would
     * apply inside the release run.
     */
    public function testPushesReleaseOneAfterTheOtherInOrder(): void
    {
        $release = $this->workflow('release.yml');

        $this->assertSame(
            ['group' => "\${{ github.event_name == 'push' && 'release' || github.run_id }}", 'queue' => 'max'],
            $release['concurrency']
        );
        foreach ($release['jobs'] as $name => $job) {
            $this->assertArrayNotHasKey('concurrency', $job, $name);
        }
        $this->assertArrayNotHasKey('concurrency', $this->workflow('ci.yml'));
    }

    /**
     * Each job holds what it reads and writes: the release job the tag and
     * release, which pull request merged a commit and the run's start; the
     * failure notice the run's jobs and start, and HEAD's pull request; the
     * pull request's dry run the pull requests of the commits it reads; the
     * announcement's dry runs the run's start.
     */
    public function testEachJobHoldsWhatItReads(): void
    {
        $jobs = $this->workflow('release.yml')['jobs'];

        $this->assertSame(['contents' => 'write', 'pull-requests' => 'read', 'actions' => 'read'], $jobs['release']['permissions']);
        $this->assertSame(['contents' => 'read', 'actions' => 'read', 'pull-requests' => 'read'], $jobs['failure-notice']['permissions']);
        $this->assertSame(['contents' => 'read', 'pull-requests' => 'read'], $jobs['release-dry-run']['permissions']);
        $this->assertSame(['contents' => 'read', 'actions' => 'read'], $jobs['announce-dry-run']['permissions']);
        $this->assertSame(['contents' => 'read', 'actions' => 'read'], $this->workflow('ci.yml')['jobs']['announce-dry-run']['permissions']);
        foreach (['release' => 1, 'release-dry-run' => 1] as $name => $step) {
            $this->assertSame('${{ github.token }}', $jobs[$name]['steps'][$step]['env']['GH_TOKEN'], "$name hands gh no token.");
        }
        $this->assertMatchesRegularExpression('/^\s*listed=\$\(gh api --paginate /m', $this->script('release-markers.sh'));
    }

    /**
     * A called workflow's jobs get no permission its caller does not grant,
     * and one that asks for more makes the push's whole run invalid: it never
     * starts, so the merge is never released, and a pull request's checks,
     * which run ci.yml on its own, never show it. The CI call grants every
     * permission ci.yml or one of its jobs asks for.
     */
    public function testTheCiCallGrantsWhatCiAsksFor(): void
    {
        $granted = $this->workflow('release.yml')['jobs']['ci']['permissions'];
        $ci = $this->workflow('ci.yml');
        $asked = [['workflow', $ci['permissions']]];
        foreach ($ci['jobs'] as $name => $job) {
            $asked[] = [$name, $job['permissions'] ?? []];
        }

        $rank = ['none' => 0, 'read' => 1, 'write' => 2];
        foreach ($asked as [$who, $permissions]) {
            $this->assertIsArray($permissions, "$who names its permissions one by one.");
            foreach ($permissions as $scope => $level) {
                $this->assertGreaterThanOrEqual($rank[$level], $rank[$granted[$scope] ?? 'none'], "$who asks for $scope: $level, which the call does not grant.");
            }
        }
        $this->assertSame('read', $granted['actions'], 'The control: CI\'s dry run asks for actions: read.');
    }

    /** Every job that reads tags checks out the whole history: a shallow clone holds no tags, and a run would count from nothing. */
    public function testEveryJobThatReadsTagsClonesInFull(): void
    {
        $jobs = $this->workflow('release.yml')['jobs'];

        foreach (['release', 'release-dry-run', 'failure-notice'] as $name) {
            $this->assertSame('actions/checkout@v4', $jobs[$name]['steps'][0]['uses'], $name);
            $this->assertSame(0, $jobs[$name]['steps'][0]['with']['fetch-depth'], $name);
        }
    }

    /**
     * A failed release is reported from a job that runs only when the tests
     * or the release failed, with the version once the run knew it, and that
     * never fails anything itself. The release job hands on the version alone:
     * no output carries the summary.
     */
    public function testAFailedReleaseIsReported(): void
    {
        $jobs = $this->workflow('release.yml')['jobs'];
        $job = $jobs['failure-notice'];
        $step = $this->scriptStep($job, 'announce-release.sh');

        $this->assertSame(['ci', 'release'], $job['needs']);
        $this->assertSame("failure() && github.event_name == 'push'", $job['if']);
        $this->assertTrue($step['continue-on-error']);
        $this->assertIsInt($step['timeout-minutes']);
        $expected = [
            'GH_TOKEN' => '${{ github.token }}',
            'PACKAGE' => $this->packageName(),
            'VERSION' => '${{ needs.release.outputs.version }}',
            'NOTICE' => 'failure',
        ];
        foreach (self::SECRETS as $name) {
            $expected[$name] = "\${{ secrets.$name }}";
        }
        $this->assertSameVariables($expected, $step['env']);
        $this->assertTheAnnouncementReads(array_keys($step['env']));
        $this->assertSame(['version' => '${{ steps.version.outputs.version }}'], $jobs['release']['outputs']);
    }

    /**
     * One run, in order: the version, then the tag and release, which on
     * Packagist is the publish, then the announcement, each only when the
     * steps before it succeeded.
     */
    public function testTheReleaseJobsStepsComeInOrder(): void
    {
        $steps = $this->workflow('release.yml')['jobs']['release']['steps'];
        $runs = array_map(function ($step) {
            return trim($step['run'] ?? $step['uses']);
        }, $steps);

        $this->assertSame('actions/checkout@v4', $runs[0]);
        $this->assertSame('bash .github/scripts/release-version.sh', $runs[1]);
        $this->assertStringContainsString('gh release create', $runs[2]);
        $this->assertSame('bash .github/scripts/announce-release.sh', $runs[3]);
        $this->assertCount(4, $steps);

        $this->assertSame('version', $steps[1]['id']);
        $this->assertSame("steps.version.outputs.version != ''", $steps[2]['if']);
        $this->assertSame("steps.version.outputs.version != '' && steps.version.outputs.notify == 'true'", $steps[3]['if']);
        foreach ($steps as $step) {
            $this->assertDoesNotMatchRegularExpression('/always\(\)|failure\(\)|cancelled\(\)/', (string) ($step['if'] ?? ''));
        }
        $this->assertSame($steps[1]['env']['NOTES_FILE'], $steps[2]['env']['NOTES_FILE']);
        $this->assertSame('${{ steps.version.outputs.tag }}', $steps[2]['env']['TAG']);
    }

    /**
     * The announcement never fails a release, outlasts the wait for
     * Packagist, and is handed each secret under the name the script reads.
     */
    public function testTheAnnouncementStepNeverFailsTheRelease(): void
    {
        $step = $this->workflow('release.yml')['jobs']['release']['steps'][3];
        preg_match('/\$\{PACKAGIST_WAIT:-(\d+)\}/', $this->script('announce-release.sh'), $wait);

        $this->assertTrue($step['continue-on-error']);
        $this->assertGreaterThan((int) $wait[1], 60 * (int) $step['timeout-minutes']);
        $expected = [
            'GH_TOKEN' => '${{ github.token }}',
            'PACKAGE' => $this->packageName(),
            'TAG' => '${{ steps.version.outputs.tag }}',
        ];
        foreach (self::SECRETS as $name) {
            $expected[$name] = "\${{ secrets.$name }}";
        }
        $this->assertSameVariables($expected, $step['env']);
        $this->assertTheAnnouncementReads(array_keys($step['env']));
    }

    /** A manual run with a tag prints its announcement, handed only whether each secret is set. */
    public function testAManualRunIsADryRunHandedNoSecret(): void
    {
        $release = $this->workflow('release.yml');
        $job = $release['jobs']['announce-dry-run'];
        $step = $this->scriptStep($job, 'announce-release.sh');
        preg_match('/\$\{PACKAGIST_WAIT:-(\d+)\}/', $this->script('announce-release.sh'), $wait);

        $this->assertTrue($release['on']['workflow_dispatch']['inputs']['tag']['required']);
        $this->assertSame("github.event_name == 'workflow_dispatch'", $job['if']);
        $this->assertArrayNotHasKey('continue-on-error', $job);
        $this->assertArrayNotHasKey('continue-on-error', $step);
        $this->assertGreaterThan((int) $wait[1], 60 * (int) $step['timeout-minutes']);
        $this->assertSameVariables($this->secretsSet() + [
            'GH_TOKEN' => '${{ github.token }}',
            'PACKAGE' => $this->packageName(),
            'TAG' => '${{ inputs.tag }}',
            'DRY_RUN' => 'true',
        ], $step['env']);
        $this->assertTheAnnouncementReads(array_keys($step['env']));
    }

    /** CI runs the announcement's dry run against the latest release, handed no secret, and fails when it fails. */
    public function testCiRunsTheAnnouncementsDryRun(): void
    {
        $job = $this->workflow('ci.yml')['jobs']['announce-dry-run'];
        $step = $this->scriptStep($job, 'announce-release.sh');

        $this->assertArrayNotHasKey('if', $job);
        $this->assertArrayNotHasKey('if', $step);
        $this->assertArrayNotHasKey('continue-on-error', $job);
        $this->assertArrayNotHasKey('continue-on-error', $step);
        $this->assertIsInt($step['timeout-minutes']);
        $this->assertSameVariables($this->secretsSet() + [
            'GH_TOKEN' => '${{ github.token }}',
            'PACKAGE' => $this->packageName(),
            'DRY_RUN' => 'true',
            'PACKAGIST_WAIT' => '0',
        ], $step['env']);
        $this->assertTheAnnouncementReads(array_keys($step['env']));
    }

    /** A pull request prints what merging it would release, from its description as the script reads it. */
    public function testAPullRequestPrintsWhatMergingReleases(): void
    {
        $release = $this->workflow('release.yml');
        $job = $release['jobs']['release-dry-run'];
        $step = $this->scriptStep($job, 'release-version.sh');

        $this->assertSame(['main'], $release['on']['pull_request']['branches']);
        $this->assertContains('edited', $release['on']['pull_request']['types'], 'A marker added to the description would show nothing.');
        $this->assertSame("github.event_name == 'pull_request'", $job['if']);
        $this->assertSame(0, $job['steps'][0]['with']['fetch-depth']);
        $this->assertSame('true', $step['env']['DRY_RUN']);
        $this->assertSame(['contents', 'pull-requests'], array_keys($job['permissions']));
        $this->assertNotContains('write', $job['permissions'], 'A pull request\'s run writes nothing.');
    }

    /**
     * The notes, and the messages they come from, never pass through a
     * workflow, where an expression would paste them into a step's
     * environment or its shell: the scripts read the release, the commits, the
     * description and the push's before from git and from files. The only
     * part of the event a workflow names is its name, so toJSON(github.event)
     * is refused as well.
     */
    public function testNoExpressionHandsTheNotesOrTheirMessagesToAStep(): void
    {
        foreach (glob(ScriptRun::root() . '/.github/workflows/*.yml') as $file) {
            $this->assertDoesNotMatchRegularExpression(
                '/github\.event(?!_name\b)|\.body\b|\.message\b/',
                file_get_contents($file),
                basename($file)
            );
        }
    }

    /** A manual run prints dry runs only, never a release. */
    public function testAManualRunReleasesNothing(): void
    {
        $jobs = $this->workflow('release.yml')['jobs'];

        foreach (['ci', 'release', 'failure-notice'] as $name) {
            $this->assertStringContainsString("github.event_name == 'push'", $jobs[$name]['if'], $name);
        }
    }

    /** Only the release workflow publishes: nothing else runs on a release or a tag. */
    public function testNoOtherWorkflowPublishes(): void
    {
        foreach (glob(ScriptRun::root() . '/.github/workflows/*.yml') as $file) {
            $this->assertFalse($this->publishes($this->workflow(basename($file))['on']), basename($file));
        }
    }

    /** The check above reads a workflow's events however its `on:` is written. */
    public function testAWorkflowThatPublishesIsFoundWhicheverWayItsTriggersAreWritten(): void
    {
        $cases = [
            'release' => true,
            '[push, release]' => true,
            '{release: {types: [published]}}' => true,
            '{release: }' => true,
            '{push: {tags: [v*]}}' => true,
            'push' => false,
            '[push, pull_request]' => false,
            '{push: {branches: [main]}}' => false,
        ];

        foreach ($cases as $on => $publishes) {
            $this->assertSame($publishes, $this->publishes(Yaml::parse("on: $on")['on']), "on: $on");
        }
    }

    /**
     * The tag and release are made once: a re-run of a released commit
     * leaves its release alone, and makes one only where the tag has none.
     */
    public function testTheTagAndReleaseAreMadeOnlyIfMissing(): void
    {
        $step = $this->workflow('release.yml')['jobs']['release']['steps'][2];

        $run = $this->runInline($step['run'], ['TAG' => 'v2.0.0', 'NOTES_FILE' => '/tmp/notes.md', 'GITHUB_SHA' => 'abc123'], 'missing');
        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertSame(['release view v2.0.0', 'release create v2.0.0 --target abc123 --title v2.0.0 --notes-file /tmp/notes.md'], $run['gh']);

        $run = $this->runInline($step['run'], ['TAG' => 'v2.0.0', 'NOTES_FILE' => '/tmp/notes.md', 'GITHUB_SHA' => 'abc123'], 'exists');
        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertSame(['release view v2.0.0'], $run['gh']);
        $this->assertStringContainsString('v2.0.0 already has its release', $run['output']);
    }

    // ------------------------------------------------------------------

    private function workflow(string $name): array
    {
        return Yaml::parse(file_get_contents(ScriptRun::root() . '/.github/workflows/' . $name));
    }

    /**
     * Whether a workflow's `on:` starts it on a release or on a pushed tag.
     * GitHub takes the events as one name, a list of names, or a map of each
     * name to its filters.
     */
    private function publishes($on): bool
    {
        $events = is_array($on) && !array_is_list($on) ? $on : array_fill_keys((array) $on, null);

        return array_key_exists('release', $events) || isset($events['push']['tags']);
    }

    private function script(string $name): string
    {
        return file_get_contents(ScriptRun::root() . '/.github/scripts/' . $name);
    }

    private function packageName(): string
    {
        return json_decode(file_get_contents(ScriptRun::root() . '/composer.json'), true)['name'];
    }

    /** What a dry run is handed for each secret. */
    private function secretsSet(): array
    {
        $set = [];
        foreach (self::SECRETS as $name) {
            $set['HAS_' . $name] = "\${{ secrets.$name != '' }}";
        }

        return $set;
    }

    private function assertSameVariables(array $expected, array $actual): void
    {
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
    }

    /**
     * Each variable is read by the announcement script: directly, through the
     * loop over the secrets' names for HAS_*, or, for GH_TOKEN, by the gh it
     * runs.
     */
    private function assertTheAnnouncementReads(array $names): void
    {
        $code = preg_replace('/^\s*#.*$/m', '', $this->script('announce-release.sh'));
        foreach ($names as $name) {
            if ($name === 'GH_TOKEN') {
                $this->assertMatchesRegularExpression('/^\s*(if ! )?gh api /m', $code, 'Nothing reads GH_TOKEN.');
            } elseif (strpos($name, 'HAS_') === 0) {
                $this->assertStringContainsString('has="HAS_$name"', $code, "Nothing reads $name.");
                $this->assertMatchesRegularExpression('/^for name in .*\b' . substr($name, 4) . '\b/m', $code, "Nothing reads $name.");
            } else {
                $this->assertMatchesRegularExpression('/\$\{?!?' . $name . '\b/', $code, "The script never reads $name.");
            }
        }
    }

    /** The one step of a job that runs the given script. */
    private function scriptStep(array $job, string $script): array
    {
        $steps = array_values(array_filter($job['steps'], function ($step) use ($script) {
            return isset($step['run']) && trim($step['run']) === 'bash .github/scripts/' . $script;
        }));
        $this->assertCount(1, $steps);

        return $steps[0];
    }

    /**
     * Run a step's inline shell as Actions does (bash -e), against a gh that
     * records its arguments: `release view` succeeds when $state is
     * "exists".
     *
     * @return array{exit: int, output: string, gh: string[]}
     */
    private function runInline(string $shell, array $env, string $state): array
    {
        ScriptRun::requireTools('bash');
        $this->dir = $this->dir ?: sys_get_temp_dir() . '/langsys-laravel-workflow-' . getmypid() . '-' . mt_rand();
        @mkdir($this->dir . '/bin', 0777, true);
        @unlink($this->dir . '/gh.log');
        file_put_contents($this->dir . '/bin/gh', implode("\n", [
            '#!/bin/sh',
            'echo "$*" >> "$GH_LOG"',
            'case "$1 $2" in',
            '    "release view") [ "$GH_STATE" = exists ] || { echo "release not found" >&2; exit 1; } ;;',
            'esac',
            '',
        ]));
        chmod($this->dir . '/bin/gh', 0755);
        file_put_contents($this->dir . '/step.sh', $shell);

        $process = proc_open(
            ['bash', '-e', $this->dir . '/step.sh'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $this->dir,
            $env + ['PATH' => $this->dir . '/bin:' . getenv('PATH'), 'GH_LOG' => $this->dir . '/gh.log', 'GH_STATE' => $state]
        );
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);
        $gh = is_file($this->dir . '/gh.log') ? file($this->dir . '/gh.log', FILE_IGNORE_NEW_LINES) : [];

        return ['exit' => $exit, 'output' => $output, 'gh' => $gh];
    }
}
