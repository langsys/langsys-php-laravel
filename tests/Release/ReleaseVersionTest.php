<?php

namespace Langsys\Laravel\Tests\Release;

use PHPUnit\Framework\TestCase;

/**
 * .github/scripts/release-version.sh works out what a push to main releases
 * (spec rule REL-2): the version, the summary that becomes the GitHub
 * release's notes and the announcement's, and whether Langsys Logs is told.
 * Each case builds a git history and reads what the script makes of it, which
 * is what the Langsys API's deploy-server.sh makes of the same messages
 * (Steps 2 and 19).
 */
class ReleaseVersionTest extends TestCase
{
    /** A file only release on merge has: the script that reads the markers. */
    private const RELEASE_ON_MERGE = '.github/scripts/release-version.sh';

    /** @var string */
    private $dir = '';
    /** @var string */
    private $repo = '';
    /** @var int */
    private $clock = 1700000000;

    protected function setUp(): void
    {
        ScriptRun::requireTools('bash', 'git', 'jq');
        $this->dir = sys_get_temp_dir() . '/langsys-laravel-version-' . getmypid() . '-' . mt_rand();
        mkdir($this->dir . '/home', 0777, true);
    }

    protected function tearDown(): void
    {
        ScriptRun::removeTree($this->dir);
    }

    /** A tag that starts with v and is no version is not one. */
    public function testNoMarkerAnywhereGivesAPatchOfTheHighestVersionTag(): void
    {
        $this->history(['Start', 'tag v4.1.0', 'tag v-last-svelte4-compat', 'tag v5-compat', 'Fix another']);

        $this->assertReleases('4.1.1');
    }

    /** The highest version tag is the last version, wherever it stands in the history. */
    public function testTheHighestTagIsTheLastVersionWhereverItStands(): void
    {
        $this->history(['Start', 'tag v4.1.0', 'Backport', 'tag v4.0.9', 'Fix']);

        $this->assertReleases('4.1.1');
    }

    /**
     * A run that waited behind a later merge's, or a re-run of an old
     * merge's run, finds the last version on a commit HEAD does not reach.
     * When that commit descends from HEAD, HEAD's changes went out in it.
     */
    public function testAMergeALaterReleaseAlreadyHoldsReleasesNothing(): void
    {
        $this->history(['Start', 'tag v1.0.0', 'Fix one', 'Fix two', 'tag v1.0.1', 'checkout HEAD~1']);
        $run = $this->versionOf();

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertSame(['version' => '', 'tag' => '', 'rerun' => 'false', 'notify' => 'false'], $run['outputs']);
        $this->assertStringContainsString('v1.0.1 already holds this commit\'s changes: nothing is released', $run['output']);
    }

    /** A last version on a commit that neither reaches HEAD nor descends from it fails the run. */
    public function testALastVersionOnAnotherLineFailsTheRun(): void
    {
        $this->history(['Start', 'tag v1.2.0', 'branch side', 'Side work', 'tag v9.0.0', 'switch main', 'Fix']);
        $run = $this->versionOf();

        $this->assertSame(1, $run['exit'], $run['output']);
        $this->assertStringContainsString('::error::v9.0.0, the last version, is on a commit this one does not reach', $run['output']);
        $this->assertSame([], $run['outputs']);
    }

    /** Versions compare as numbers, not text. */
    public function testTheHighestTagIsTheHighestVersion(): void
    {
        $this->history(['Start', 'tag v1.9.0', 'tag v1.10.0', 'Fix']);

        $this->assertReleases('1.10.1');
    }

    public function testAMarkerOnHeadsLastLineBumpsThatPart(): void
    {
        foreach (['[bump:minor]' => '1.3.0', '[bump:major]' => '2.0.0', '[bump:patch]' => '1.2.4', '  [bump:minor]  [skip changelog]' => '1.3.0', "[bump:minor]\r" => '1.3.0'] as $line => $version) {
            $this->history(['Start', 'tag v1.2.3', "Add a feature\n\nWhat it does.\n\n$line"]);

            $this->assertReleases($version, null, $line);
        }
    }

    /** A marker counts only on a line of nothing but markers: one named in a sentence is never read. */
    public function testAMarkerInASentenceIsNotRead(): void
    {
        $this->history(['Start', 'tag v1.2.3', "Explain the markers\n\nA merge says [bump:minor] when it adds a feature."]);

        $this->assertReleases('1.2.4');
    }

    /**
     * The control: a reader that takes a marker anywhere in a message, not
     * only on a directive line, reads the sentence's marker.
     */
    public function testAReaderOfMarkersAnywhereFailsTheSentenceCase(): void
    {
        $this->history(['Start', 'tag v1.2.3', "Explain the markers\n\nA merge says [bump:minor] when it adds a feature."]);
        $markers = file_get_contents(ScriptRun::root() . '/.github/scripts/release-markers.sh');
        $mutant = preg_replace("/directive_lines\(\) \{\n.*?\n\}/s", "directive_lines() {\n    tr -d '\\\\r'\n}", $markers, 1, $count);
        $this->assertSame(1, $count);
        mkdir($this->dir . '/mutant');
        file_put_contents($this->dir . '/mutant/release-markers.sh', $mutant);
        copy(ScriptRun::root() . '/.github/scripts/release-version.sh', $this->dir . '/mutant/release-version.sh');

        $run = $this->versionOf($this->dir . '/mutant/release-version.sh');
        $this->assertSame('1.3.0', $run['outputs']['version'] ?? null, $run['output']);
    }

    /** HEAD decides: a marker on HEAD outranks one on an earlier commit. */
    public function testHeadsMarkerOutranksAnEarlierCommits(): void
    {
        $this->history(['Start', 'tag v1.2.3', "Rework the API\n\n[bump:major]", "Merge the rework\n\n[bump:patch]"]);
        $this->assertReleases('1.2.4');

        $this->history(['Start', 'tag v1.2.3', "Rework the API\n\n[version:2.0.0]", "Merge the rework\n\n[bump:patch]"]);
        $this->assertReleases('1.2.4');
    }

    /** With no marker on HEAD, the commits since the last tag decide. */
    public function testWithoutOneOnHeadTheCommitsSinceTheLastTagDecide(): void
    {
        $this->history(['Start', "Old feature\n\n[bump:major]", 'tag v1.2.3', "Add a feature\n\n[bump:minor]", 'Merge it']);

        $this->assertReleases('1.3.0');
    }

    public function testBumpNoneOnHeadReleasesNothing(): void
    {
        $this->history(['Start', 'tag v1.2.3', "Hold this\n\n[bump:none] [deploy_summary]"]);
        $run = $this->versionOf();

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertSame(['version' => '', 'tag' => '', 'rerun' => 'false', 'notify' => 'false'], $run['outputs']);
        $this->assertStringContainsString('[bump:none] on HEAD: nothing is released', $run['output']);
        $this->assertSame('', $run['notes']);
    }

    /** Only HEAD withholds a release: [bump:none] on an earlier commit is taken out of the range's markers. */
    public function testBumpNoneOnAnEarlierCommitSaysNothingOfThisOne(): void
    {
        $this->history(['Start', 'tag v1.2.3', "Work in progress\n\n[bump:none]", "Add a feature\n\n[bump:minor]", 'Merge it']);
        $this->assertReleases('1.3.0');

        $this->history(['Start', 'tag v1.2.3', "Work in progress\n\n[bump:none]", 'Merge it']);
        $this->assertReleases('1.2.4');
    }

    public function testAnExplicitVersionOutranksABump(): void
    {
        $this->history(['Start', 'tag v1.4.2', "Release three\n\n[version:3.0.0] [bump:major]"]);

        $this->assertReleases('3.0.0');
    }

    /**
     * A [version:...] or [bump:...] that is no version marker fails the run
     * before anything is published, where the deploy would release a patch.
     */
    public function testAMarkerThatIsNoVersionMarkerFailsTheRun(): void
    {
        foreach (['[version:2.0.0-beta.1]', '[version:2.03.0]', '[version:02.0.0]', '[bump:minro]', '[bump:minor] [version:2.0]', '[Bump:Minor]', '[ bump:minor]', '[bump: minor]', '[VERSION:2.0.0]'] as $line) {
            $this->history(['Start', 'tag v1.2.3', "Merge it\n\n$line"]);
            $run = $this->versionOf();

            $this->assertSame(1, $run['exit'], "$line\n" . $run['output']);
            $this->assertMatchesRegularExpression('/^::error::\[[^]]*\] is no release marker/m', $run['output'], $line);
            $this->assertSame([], $run['outputs'], $line);
        }

        $this->history(['Start', 'tag v1.2.3', "Old work\n\n[bump:minro]", 'Merge it']);
        $this->assertSame(1, $this->versionOf()['exit'], 'An earlier commit\'s marker is read when HEAD holds none.');

        $this->history(['Start', 'tag v1.2.3', "Old work\n\n[bump:minro]", "Merge it\n\n[bump:minor]"]);
        $this->assertReleases('1.3.0', null, 'An earlier commit\'s markers are not read when HEAD holds one.');

        foreach (['10.0.0', '1.20.0', '1.2.30', '1.3.0'] as $version) {
            $this->history(['Start', 'tag v1.2.3', "Merge it\n\n[version:$version]"]);
            $this->assertReleases($version, null, 'A number with no leading zero is a version.');
        }
    }

    /**
     * Two different versions among the lines read fail the run, where the
     * deploy takes the first; a version on HEAD settles it, since HEAD's lines
     * are then the only ones read.
     */
    public function testTwoDifferentVersionsFailTheRun(): void
    {
        $histories = [
            'both on HEAD' => ['Start', 'tag v1.4.2', "Merge it\n\n[version:3.0.0]\n[version:2.5.0]"],
            'on two commits, none on HEAD' => ['Start', 'tag v1.4.2', "One\n\n[version:3.0.0]", "Two\n\n[version:2.5.0]", 'Merge it'],
        ];
        foreach ($histories as $case => $steps) {
            $this->history($steps);
            $run = $this->versionOf();

            $this->assertSame(1, $run['exit'], "$case\n" . $run['output']);
            $this->assertStringContainsString('::error::The markers name more than one version (2.5.0 3.0.0)', $run['output'], $case);
            $this->assertSame([], $run['outputs'], $case);
        }

        $this->history(['Start', 'tag v1.4.2', "One\n\n[version:3.0.0]", "Two\n\n[version:2.5.0]", "Merge it\n\n[version:3.0.0]"]);
        $this->assertReleases('3.0.0', null, 'A version on HEAD settles it.');

        $this->history(['Start', 'tag v1.4.2', "One\n\n[version:3.0.0]", "Two\n\n[version:3.0.0]", 'Merge it']);
        $this->assertReleases('3.0.0', null, 'One version named twice is one version.');
    }

    /** With no version tag, the first version is chosen, never computed. */
    public function testARepositoryWithNoVersionTagNamesItsFirstVersion(): void
    {
        $steps = ['Start'];
        for ($i = 1; $i <= 20; $i++) {
            $steps[] = "Change $i";
        }
        $this->history(array_merge($steps, ["First release\n\n[version:0.1.0]"]));
        $run = $this->versionOf();
        $this->assertSame(['version' => '0.1.0', 'tag' => 'v0.1.0', 'rerun' => 'false', 'notify' => 'true'], $run['outputs'], $run['output']);
        $this->assertSame('- First release', explode("\n", $run['notes'])[0]);
        $this->assertCount(15, explode("\n", $run['notes']));

        $this->history(['Start', "Hold\n\n[bump:none]"]);
        $this->assertSame('', $this->versionOf()['outputs']['version']);

        $histories = [
            'no marker' => ['Start', 'Fix'],
            'a bump' => ['Start', "Fix\n\n[bump:minor]"],
            'a version on an earlier commit only' => ['Start', "Ready\n\n[version:0.1.0]", 'Fix'],
        ];
        foreach ($histories as $case => $steps) {
            $this->history($steps);
            $run = $this->versionOf();
            $this->assertSame(1, $run['exit'], "$case\n" . $run['output']);
            $this->assertStringContainsString('::error::No version is tagged yet, so until the first release every push names its version', $run['output'], $case);
            $this->assertSame([], $run['outputs'], $case);
        }
    }

    /** A version not above the last, or tagged on another commit, fails the run before anything is published. */
    public function testAVersionThatCannotBeReleasedFailsTheRun(): void
    {
        $cases = [
            'the last version again' => [['Start', 'tag v1.2.3', "Again\n\n[version:1.2.3]"], 'v1.2.3 is not above v1.2.3, the last version'],
            'a lower one' => [['Start', 'tag v1.2.3', "Lower\n\n[version:1.0.0]"], 'v1.0.0 is not above v1.2.3, the last version'],
            'one lower than a version Packagist lists, whose tag is the version' => [['Start', 'tag v1.2.3', 'Backport', 'tag v1.1.0', "Release\n\n[version:1.2.0]"], 'v1.2.0 is not above v1.2.3, the last version'],
        ];

        foreach ($cases as $case => [$steps, $error]) {
            $this->history($steps);
            $run = $this->versionOf();

            $this->assertSame(1, $run['exit'], "$case\n" . $run['output']);
            $this->assertStringContainsString('::error::' . $error, $run['output'], $case);
            $this->assertSame([], $run['outputs'], $case);
        }
    }

    /**
     * A HEAD that already carries a version tag is released as that version
     * whatever its markers say, so its run can be re-run.
     */
    public function testAHeadThatCarriesItsTagIsThatVersion(): void
    {
        $this->history(['Start', 'tag v1.0.0', 'Fix one', "Merge it\n\n[bump:minor]", 'tag v1.0.1']);
        $run = $this->versionOf();

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertSame(['version' => '1.0.1', 'tag' => 'v1.0.1', 'rerun' => 'true', 'notify' => 'true'], $run['outputs']);
        $this->assertSame("- Merge it\n- Fix one", $run['notes'], 'The summary counts from the version before.');
    }

    /** [bump:none] on a HEAD that carries its tag still re-releases it. */
    public function testATaggedHeadIsReleasedWhateverItsMarkersSay(): void
    {
        $this->history(['Start', 'tag v1.0.0', "Hold\n\n[bump:none]", 'tag v1.0.1']);

        $this->assertReleases('1.0.1');
    }

    public function testDeploySummaryMakesTheDescriptionTheNotes(): void
    {
        $this->history(['Start', 'tag v1.2.3', 'Fix one', "Merge pull request #7 from langsys/x\n\nThe description.\n\n- One change\n- Another\n\n[bump:minor] [deploy_summary]"]);
        $run = $this->versionOf();

        $this->assertSame('1.3.0', $run['outputs']['version'], $run['output']);
        $this->assertSame("The description.\n\n- One change\n- Another", $run['notes']);
    }

    /** A description written in a browser ends its lines in CRLF: its directive lines are still found and removed. */
    public function testADescriptionWithCrlfLineEnds(): void
    {
        $this->history(['Start', 'tag v1.2.3', "Merge pull request #7 from langsys/x\n\nThe description.\r\n\r\n[bump:minor]\r\n[deploy_summary]\r\n"]);
        $run = $this->versionOf();

        $this->assertSame('1.3.0', $run['outputs']['version'], $run['output']);
        $this->assertSame('The description.', $run['notes']);
    }

    /** [deploy_summary] on a description holding nothing but markers falls back to the subjects. */
    public function testADescriptionOfOnlyMarkersFallsBackToTheSubjects(): void
    {
        $this->history(['Start', 'tag v1.2.3', 'Fix one', "Merge it\n\n[deploy_summary]\n\n[bump:patch]"]);

        $this->assertSame("- Merge it\n- Fix one", $this->versionOf()['notes']);
    }

    /** [deploy_summary] counts on HEAD only: an earlier commit's never makes its body the notes. */
    public function testDeploySummaryOnAnEarlierCommitIsNotRead(): void
    {
        $this->history(['Start', 'tag v1.2.3', "Old work\n\nIts body.\n\n[deploy_summary]", 'Merge it']);

        $this->assertSame("- Merge it\n- Old work", $this->versionOf()['notes']);
    }

    /**
     * Without [deploy_summary], the notes list the subjects since the last
     * version, newest first: merge commits, [skip changelog], release and
     * marker subjects left out, at most 15.
     */
    public function testTheSubjectListLeavesOutWhatTheDeployLeavesOut(): void
    {
        $steps = ['Start', 'tag v1.2.3', 'Fix one', "Tidy the tests\n\n[skip changelog]", 'Release v1.2.4', '[bump:minor]', '[version:1.3.0] note', 'branch topic', 'Topic work', 'switch main', 'merge topic'];
        for ($i = 1; $i <= 20; $i++) {
            $steps[] = "Change $i";
        }
        $this->history($steps);

        $notes = explode("\n", $this->versionOf()['notes']);

        $this->assertCount(15, $notes);
        $this->assertSame('- Change 20', $notes[0]);
        $this->assertSame('- Change 6', $notes[14]);
        $this->history(array_slice($steps, 0, 11));
        $this->assertSame("- Topic work\n- Fix one", $this->versionOf()['notes']);

        $this->history(['Start', 'tag v1.2.3', 'Explain [skip changelog] in the docs', "Merge it\r\n\r\n[skip changelog]\r\n"]);
        $this->assertSame('- Explain [skip changelog] in the docs', $this->versionOf()['notes'], 'A subject naming the marker in a sentence is listed; a CRLF marker line is read.');
    }

    public function testSkipNotificationOnHeadSilencesTheAnnouncement(): void
    {
        $cases = [
            '[skip notification]' => 'false',
            '[skip notification] [notify]' => 'true',
            "[skip notification]\n[notify]" => 'true',
            '' => 'true',
        ];
        foreach ($cases as $lines => $notify) {
            $this->history(['Start', 'tag v1.2.3', "Merge it\n\n$lines"]);
            $this->assertSame($notify, $this->versionOf()['outputs']['notify'], $lines);
        }

        $this->history(['Start', 'tag v1.2.3', "Old work\n\n[skip notification]", 'Merge it']);
        $this->assertSame('true', $this->versionOf()['outputs']['notify'], 'An earlier commit silenced the release.');
    }

    /**
     * Until the last version was released on a merge, every push names what it
     * releases on its HEAD: main may hold changes past the last tag, which a
     * computed version would hand to every app on the old major, and the push
     * that adds the workflow is not the only one that reaches them. The last
     * version's commit tells, by the script only release on merge has.
     */
    public function testUntilTheWorkflowsFirstReleaseEveryPushNamesItsVersion(): void
    {
        $held = [
            'the push that adds the workflow' => ['Start', 'tag v1.0.0', 'Breaking change', 'add-workflow Add release on merge'],
            'a direct push of several commits' => ['Start', 'tag v1.0.0', 'Breaking change', 'add-workflow Add release on merge', 'Fix the workflow'],
            'a bump after the adoption\'s own run failed' => ['Start', 'tag v1.0.0', 'Breaking change', "add-workflow Add release on merge\n\n[version:2.0.0]", "Next\n\n[bump:minor]"],
            'a merge after a held adoption' => ['Start', 'tag v1.0.0', 'Breaking change', "add-workflow Add release on merge\n\n[bump:none]", 'Next'],
            'a version on an earlier commit only' => ['Start', 'tag v1.0.0', 'Breaking change', "add-workflow Add release on merge\n\n[version:2.0.0]", 'Fix the workflow'],
            'a bump, which names no version' => ['Start', 'tag v1.0.0', 'Breaking change', "add-workflow Add release on merge\n\n[bump:major]"],
            'a release workflow of the same name at the last tag' => ['with .github/workflows/release.yml Start', 'tag v1.0.0', 'add-workflow Add release on merge'],
            'a publish workflow at the last tag' => ['with .github/workflows/publish.yml Start', 'tag v1.0.0', 'add-workflow Add release on merge'],
        ];
        foreach ($held as $case => $steps) {
            $this->history($steps);
            $run = $this->versionOf();
            $this->assertSame(1, $run['exit'], "$case\n" . $run['output']);
            $this->assertStringContainsString('::error::v1.0.0 was not released on a merge, so until this workflow\'s first release every push names its version', $run['output'], $case);
            $this->assertSame([], $run['outputs'], $case);
        }

        $named = [
            'the push that adds the workflow' => [['Start', 'tag v1.0.0', 'Breaking change', "add-workflow Add release on merge\n\n[version:2.0.0] [deploy_summary]"], '2.0.0'],
            'a direct push of several commits' => [['Start', 'tag v1.0.0', 'add-workflow Add release on merge', "Fix the workflow\n\n[version:2.0.0]"], '2.0.0'],
            'a merge after a held adoption' => [['Start', 'tag v1.0.0', "add-workflow Add release on merge\n\n[bump:none]", "Release 2.0\n\n[version:2.0.0]"], '2.0.0'],
            'the push after the first release on a merge' => [['Start', 'tag v1.0.0', "add-workflow Add release on merge\n\n[version:2.0.0]", 'tag v2.0.0', 'Fix'], '2.0.1'],
        ];
        foreach ($named as $case => [$steps, $version]) {
            $this->history($steps);
            $this->assertReleases($version, null, $case);
        }

        $this->history(['Start', 'tag v1.0.0', 'Breaking change', "add-workflow Add release on merge\n\n[bump:none]"]);
        $run = $this->versionOf();
        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertSame('', $run['outputs']['version'], 'A held push releases nothing.');
    }

    /**
     * On a pull request the merge is not made yet: HEAD is the merge GitHub
     * built for it, and the description, read from the event file, is read as
     * the merge's body.
     */
    public function testADryRunReadsThePullRequestsDescriptionAsTheMergesBody(): void
    {
        $this->history(['Start', 'tag v1.2.3', 'branch topic', 'Topic work', 'switch main', 'merge topic']);
        $description = "What this does.\r\n\r\n::error::not a command\r\n\r\n[bump:minor] [deploy_summary] [skip notification]";
        $run = $this->versionOf(null, ['pull_request' => ['body' => $description]]);

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertSame(['version' => '1.3.0', 'tag' => 'v1.3.0', 'rerun' => 'false', 'notify' => 'false'], $run['outputs']);
        $this->assertStringContainsString('Merging this pull request releases v1.3.0 (last version v1.2.3).', $run['output']);
        $this->assertSame("What this does.\n\n::error::not a command", ScriptRun::stopped($run['output']));
        $this->assertStringNotContainsString('::error::', strstr($run['output'], '::stop-commands::', true));

        $run = $this->versionOf(null, ['pull_request' => ['body' => null]]);
        $this->assertSame(['version' => '1.2.4', 'tag' => 'v1.2.4', 'rerun' => 'false', 'notify' => 'true'], $run['outputs'], 'An empty description is a patch.');
        $this->assertSame('- Topic work', $run['notes']);
    }

    /** The dry run of the pull request that adds the workflow asks for what it releases, as its merge will. */
    public function testADryRunOfThePullRequestThatAddsTheWorkflow(): void
    {
        $this->history(['Start', 'tag v1.0.0', 'branch topic', 'add-workflow Add release on merge', 'switch main', 'merge topic']);

        $run = $this->versionOf(null, ['pull_request' => ['body' => 'What this does.']]);
        $this->assertSame(1, $run['exit'], $run['output']);
        $this->assertStringContainsString('::error::v1.0.0 was not released on a merge', $run['output']);

        $run = ScriptRun::run('release-version.sh', $this->repo, ['PATH' => getenv('PATH'), 'HOME' => $this->dir . '/home', 'NOTES_FILE' => $this->dir . '/notes', 'DRY_RUN' => 'true']);
        $this->assertSame(1, $run['exit'], $run['output']);
        $this->assertStringContainsString('::error::GITHUB_EVENT_PATH is not set', $run['output'], 'A dry run without its event has no description to read.');

        $run = $this->versionOf(null, ['pull_request' => ['body' => "What this does.\n\n[version:2.0.0] [deploy_summary]"]]);
        $this->assertSame('2.0.0', $run['outputs']['version'], $run['output']);
        $this->assertSame('What this does.', $run['notes']);
    }

    // ------------------------------------------------------------------

    /**
     * Build a repository from steps: a commit's message, `tag <name>`,
     * `branch <name>` (made and checked out), `switch <name>`, `merge <name>`
     * (a merge commit), `checkout <commit>` (HEAD detached there, as a run of
     * an older merge checks it out), `with <path> <message>` (a commit adding
     * that file), or `add-workflow <message>` (a commit adding release on
     * merge). The first commit holds release on merge unless a later step
     * adds it.
     */
    private function history(array $steps): void
    {
        ScriptRun::removeTree($this->dir . '/repo');
        $this->repo = $this->dir . '/repo';
        mkdir($this->repo . '/.github/workflows', 0777, true);
        $this->git('init -q -b main');
        $adds = (bool) preg_grep('/^add-workflow /', $steps);
        $first = true;

        foreach ($steps as $step) {
            if (preg_match('/^(tag|branch|switch|merge|checkout) (\S+)$/', $step, $m)) {
                switch ($m[1]) {
                    case 'checkout':
                        $this->git('checkout -q --detach ' . escapeshellarg($m[2]));
                        break;
                    case 'tag':
                        $this->git('tag ' . escapeshellarg($m[2]));
                        break;
                    case 'branch':
                        $this->git('switch -q -c ' . escapeshellarg($m[2]));
                        break;
                    case 'switch':
                        $this->git('switch -q ' . escapeshellarg($m[2]));
                        break;
                    case 'merge':
                        $this->git('merge -q --no-ff -m ' . escapeshellarg("Merge branch '{$m[2]}'") . ' ' . escapeshellarg($m[2]));
                        break;
                }
                continue;
            }

            $message = $step;
            if (preg_match('/^with (\S+) (.*)$/s', $step, $m)) {
                $message = $m[2];
                $this->addFile($m[1]);
            }
            if (strpos($step, 'add-workflow ') === 0) {
                $message = substr($step, strlen('add-workflow '));
                $this->addFile(self::RELEASE_ON_MERGE);
            } elseif ($first && !$adds) {
                $this->addFile(self::RELEASE_ON_MERGE);
            }
            file_put_contents($this->dir . '/message', $message);
            $this->git('commit -q --allow-empty --cleanup=verbatim -F ' . escapeshellarg($this->dir . '/message'));
            $first = false;
        }
    }

    private function addFile(string $path): void
    {
        @mkdir(dirname($this->repo . '/' . $path), 0777, true);
        file_put_contents($this->repo . '/' . $path, "# $path\n");
        $this->git('add ' . escapeshellarg($path));
    }

    /**
     * Git with no configuration of the machine's, and each commit a minute
     * after the last, so git log lists them in the order they were made.
     */
    private function git(string $args): void
    {
        $this->clock += 60;
        $date = escapeshellarg('@' . $this->clock . ' +0000');
        exec(
            'HOME=' . escapeshellarg($this->dir . '/home') . ' GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null'
            . ' GIT_AUTHOR_NAME=Dev GIT_AUTHOR_EMAIL=dev@example.com GIT_COMMITTER_NAME=Dev GIT_COMMITTER_EMAIL=dev@example.com'
            . " GIT_AUTHOR_DATE=$date GIT_COMMITTER_DATE=$date"
            . ' git -C ' . escapeshellarg($this->repo) . ' ' . $args . ' 2>&1',
            $out,
            $status
        );
        $this->assertSame(0, $status, "git $args\n" . implode("\n", $out));
    }

    /**
     * Run the script in the repository, as the release job does, or as the
     * pull request's dry run does when given the event.
     *
     * @return array{exit: int, output: string, outputs: array<string, string>, notes: string}
     */
    private function versionOf(?string $script = null, ?array $event = null): array
    {
        @unlink($this->dir . '/outputs');
        @unlink($this->dir . '/notes');
        $env = [
            'PATH' => getenv('PATH'),
            'HOME' => $this->dir . '/home',
            'NOTES_FILE' => $this->dir . '/notes',
            'GITHUB_OUTPUT' => $this->dir . '/outputs',
        ];
        if ($event !== null) {
            file_put_contents($this->dir . '/event.json', json_encode($event));
            $env += ['DRY_RUN' => 'true', 'GITHUB_EVENT_PATH' => $this->dir . '/event.json'];
        }

        $run = ScriptRun::run($script ?? 'release-version.sh', $this->repo, $env);

        $outputs = [];
        if (is_file($this->dir . '/outputs')) {
            foreach (file($this->dir . '/outputs', FILE_IGNORE_NEW_LINES) as $line) {
                [$name, $value] = explode('=', $line, 2);
                $outputs[$name] = $value;
            }
        }
        $notes = is_file($this->dir . '/notes') ? rtrim(file_get_contents($this->dir . '/notes'), "\n") : '';

        return $run + ['outputs' => $outputs, 'notes' => $notes];
    }

    private function assertReleases(string $version, ?string $script = null, string $case = ''): void
    {
        $run = $this->versionOf($script);

        $this->assertSame(0, $run['exit'], "$case\n" . $run['output']);
        $this->assertSame('v' . $version, $run['outputs']['tag'] ?? null, "$case\n" . $run['output']);
        $this->assertSame($version, $run['outputs']['version'], $case);
    }
}
