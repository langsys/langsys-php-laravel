<?php

namespace Langsys\Laravel\Tests\Release;

use PHPUnit\Framework\TestCase;

/**
 * .github/scripts/release-version.sh works out what a push to main releases
 * (spec rule REL-2): the version, the summary that becomes the GitHub
 * release's notes and the announcement's, and whether Langsys Logs is told.
 * Each case builds a git history and reads what the script makes of it, which
 * is what the Langsys API's deploy-server.sh makes of the same messages
 * (Steps 2 and 19), against a stand-in gh that answers which pull request
 * merged the commits a case names, lists none for any other commit, and
 * refuses every other request.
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
        foreach (['home', 'bin', 'pulls', 'releases'] as $folder) {
            mkdir($this->dir . '/' . $folder, 0777, true);
        }

        // gh: a commit's pull requests from pulls/<sha>.json, an error for
        // pulls/<sha>.error, and none for any other commit; a tag's release
        // from releases/<tag>.json, else a 404. Every request is logged.
        file_put_contents($this->dir . '/bin/gh', implode("\n", [
            '#!/bin/bash',
            'dir=' . escapeshellarg($this->dir),
            'repo=repos/langsys/langsys-php-laravel',
            'echo "$*" >> "$dir/gh.log"',
            'case "$*" in',
            '    "api --paginate $repo/commits/"*/pulls)',
            '        sha=${3#"$repo/commits/"}; sha=${sha%/pulls}',
            '        [ -f "$dir/pulls/$sha.error" ] && { echo "gh: Server Error (HTTP 502)" >&2; exit 1; }',
            '        [ -f "$dir/pulls/$sha.json" ] && exec cat "$dir/pulls/$sha.json"',
            '        echo "[]" ;;',
            '    "api $repo/releases/tags/"*)',
            '        tag=${2#"$repo/releases/tags/"}',
            '        [ -f "$dir/releases/$tag.json" ] && exec cat "$dir/releases/$tag.json"',
            '        echo \'{"message": "Not Found"}\'; echo "gh: Not Found (HTTP 404)" >&2; exit 1 ;;',
            '    *) echo "The stand-in refuses: $*" >&2; exit 1 ;;',
            'esac',
            '',
        ]));
        chmod($this->dir . '/bin/gh', 0755);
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

    /**
     * Such a run releases nothing whatever HEAD says: a marker that is no
     * version marker, or a pull request GitHub cannot be asked about, never
     * turns it red.
     */
    public function testAMergeALaterReleaseHoldsIsNotReadAtAll(): void
    {
        $this->history(['Start', 'tag v1.0.0', "Fix one\n\n[bump:minro]", 'Fix two', 'tag v1.0.1', 'checkout HEAD~1']);
        $this->pulls($this->rev('HEAD'), 'error');
        $run = $this->versionOf();

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertSame(['version' => '', 'tag' => '', 'rerun' => 'false', 'notify' => 'false'], $run['outputs']);
        $this->assertSame([], $run['gh']);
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

    /**
     * A re-run of a released merge, such as one that resends a failed post,
     * is that version whatever its description says now: one edited after the
     * merge is read as the merge commit's text, as an earlier merge's is.
     */
    public function testARerunOfAMergeWhoseDescriptionWasEditedSinceReleasesItAgain(): void
    {
        $this->history(['Start', 'tag v1.2.3', 'branch topic', 'Add a feature', 'switch main', ['pull' => 'topic', 'description' => "Adds a feature.\n\n[bump:minor] [skip notification]", 'listed' => "Adds a big feature.\n\n[bump:minor]"], 'tag v1.3.0']);
        $run = $this->versionOf();

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertSame(['version' => '1.3.0', 'tag' => 'v1.3.0', 'rerun' => 'true', 'notify' => 'false'], $run['outputs']);
    }

    /** [bump:none] on a HEAD that carries its tag still re-releases it. */
    public function testATaggedHeadIsReleasedWhateverItsMarkersSay(): void
    {
        $this->history(['Start', 'tag v1.0.0', "Hold\n\n[bump:none]", 'tag v1.0.1']);

        $this->assertReleases('1.0.1');
    }

    /**
     * On Packagist the tags are the versions, so a tag below the highest was
     * pushed by hand. Its re-run makes no GitHub release, which GitHub would
     * mark the latest, and fails; one that has its release is re-announced.
     */
    public function testARerunOfATagBelowTheHighestMakesNoRelease(): void
    {
        $this->history(['Start', 'tag v1.0.0', 'Fix one', 'tag v1.0.1', 'Add a feature', 'tag v1.1.0', 'checkout v1.0.1']);
        $run = $this->versionOf();

        $this->assertSame(1, $run['exit'], $run['output']);
        $this->assertStringContainsString('::error::v1.0.1 is below v1.1.0, the highest version, and has no GitHub release', $run['output']);
        $this->assertSame([], $run['outputs']);
        $this->assertSame(['api repos/langsys/langsys-php-laravel/releases/tags/v1.0.1'], $run['gh']);

        file_put_contents($this->dir . '/releases/v1.0.1.json', json_encode(['tag_name' => 'v1.0.1']));
        $run = $this->versionOf();
        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertSame(['version' => '1.0.1', 'tag' => 'v1.0.1', 'rerun' => 'true', 'notify' => 'true'], $run['outputs']);

        $this->history(['Start', 'tag v1.0.0', 'Fix one', 'tag v1.0.1']);
        $run = $this->versionOf();
        $this->assertSame('1.0.1', $run['outputs']['version'] ?? null, $run['output']);
        $this->assertSame([], $run['gh'], 'The highest tag\'s re-run asks nothing.');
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

        $run = ScriptRun::run('release-version.sh', $this->repo, ['PATH' => getenv('PATH'), 'HOME' => $this->dir . '/home', 'NOTES_FILE' => $this->dir . '/notes', 'GITHUB_REPOSITORY' => 'langsys/langsys-php-laravel', 'DRY_RUN' => 'true']);
        $this->assertSame(1, $run['exit'], $run['output']);
        $this->assertStringContainsString('::error::GITHUB_EVENT_PATH is not set', $run['output'], 'A dry run without its event has no description to read.');

        $run = $this->versionOf(null, ['pull_request' => ['body' => "What this does.\n\n[version:2.0.0] [deploy_summary]"]]);
        $this->assertSame('2.0.0', $run['outputs']['version'], $run['output']);
        $this->assertSame('What this does.', $run['notes']);
    }

    /** The wrap the stand-in merges write is GitHub's: it turns a real description into its real merge commit. */
    public function testGitHubsWrapIsTheWrapOfARealMerge(): void
    {
        [$description, $message] = $this->realMerge();

        $this->assertSame(
            rtrim(substr($message, strpos($message, "\n\n") + 2)),
            rtrim(self::wrapped($description))
        );
    }

    /**
     * A merge is read through its pull request: GitHub wrapped the merge
     * commit's copy of the description, nested bullets and all, and the
     * release's notes are the description as it was written.
     */
    public function testAMergeIsReadFromItsPullRequestsDescription(): void
    {
        [$description, $message] = $this->realMerge();
        $this->history(['Start', 'tag v0.3.0', 'branch docs', 'Write the migration guide', 'switch main', ['pull' => 'docs', 'number' => 4, 'description' => $description, 'message' => $message]]);
        $notes = rtrim(substr(rtrim($description), 0, strrpos(rtrim($description), "\n")));

        $run = $this->versionOf();
        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertSame('0.3.1', $run['outputs']['version'], $run['output']);
        $this->assertSame($notes, $run['notes']);
        $this->assertStringContainsString("HEAD's markers and notes are pull request #4's description", $run['output']);
        $this->assertSame(['api --paginate repos/langsys/langsys-php-laravel/commits/' . $this->rev('HEAD') . '/pulls'], $run['gh']);

        // The control: a reader of the merge commit's body as it is gives
        // the wrapped notes.
        $mutant = $this->mutant("    [ -n \"\$(printf '%s\\n' \"\$commit_body\" | directive_lines)\" ] || return 0\n", "    return 0\n");
        $run = $this->versionOf($mutant);
        $this->assertSame('0.3.1', $run['outputs']['version'], $run['output']);
        $this->assertNotSame($notes, $run['notes']);
    }

    /**
     * A description with a line of 200 columns, a nested bullet longer than
     * 72 and a sentence that ends naming [bump:none]: GitHub's wrap leaves
     * the marker alone on a line of the merge commit, where it never counts.
     * The merge releases a patch with the description as written, as its dry
     * run said.
     */
    public function testAMarkerTheWrapLeavesAloneOnALineIsNotRead(): void
    {
        $sentence = 'To merge without releasing, a pull request ends its description with [bump:none]';
        $notes = "Notes on this release.\n\n"
            . substr(str_repeat('A long line of notes that GitHub breaks at its spaces. ', 4), 0, 200) . "\n\n"
            . "- A change:\n  - a nested bullet whose text runs on past the seventy-two columns GitHub wraps at\n\n"
            . $sentence;
        $description = "$notes\n\n[deploy_summary]";
        $this->assertContains('[bump:none]', explode("\n", self::wrapped($description)), 'The wrap leaves the marker alone on a line.');

        $this->history(['Start', 'tag v1.2.3', 'branch topic', 'Add a feature', 'switch main', 'merge topic']);
        $run = $this->versionOf(null, ['pull_request' => ['body' => $description]]);
        $this->assertSame('1.2.4', $run['outputs']['version'] ?? null, $run['output']);
        $this->assertSame($notes, $run['notes']);

        $this->history(['Start', 'tag v1.2.3', 'branch topic', 'Add a feature', 'switch main', ['pull' => 'topic', 'description' => $description]]);
        $run = $this->versionOf();
        $this->assertSame('1.2.4', $run['outputs']['version'] ?? null, $run['output']);
        $this->assertSame($notes, $run['notes']);

        // The control: a reader of the merge commit's body as it is reads
        // the marker and releases nothing.
        $run = $this->versionOf($this->mutant("    [ -n \"\$(printf '%s\\n' \"\$commit_body\" | directive_lines)\" ] || return 0\n", "    return 0\n"));
        $this->assertSame('', $run['outputs']['version'] ?? null, $run['output']);
    }

    /** An earlier merge is read through its pull request too, when HEAD names no version. */
    public function testAnEarlierMergesWrappedMarkerIsNotRead(): void
    {
        $description = 'To break the API, a pull request ends its description with the marker [bump:major]';
        $this->assertContains('[bump:major]', explode("\n", self::wrapped($description)));
        $this->history(['Start', 'tag v1.2.3', 'branch topic', 'Add a feature', 'switch main', ['pull' => 'topic', 'description' => $description], 'Fix']);

        $this->assertReleases('1.2.4');
        $run = $this->versionOf($this->mutant("    [ -n \"\$(printf '%s\\n' \"\$commit_body\" | directive_lines)\" ] || return 0\n", "    return 0\n"));
        $this->assertSame('2.0.0', $run['outputs']['version'] ?? null, 'The control read the wrapped marker.');
    }

    /**
     * A description edited after the merge is not the text that was merged,
     * and the merge commit holds that text wrapped. On HEAD, which states the
     * release's intent, the run fails before anything is published; an
     * earlier merge, whose markers only suggest a bump, is read from its
     * merge commit.
     */
    public function testADescriptionEditedAfterTheMerge(): void
    {
        $merged = "Adds a feature.\n\n[bump:minor]";
        $this->history(['Start', 'tag v1.2.3', 'branch topic', 'Add a feature', 'switch main', ['pull' => 'topic', 'description' => $merged, 'listed' => "Adds a big feature.\n\n[bump:minor]"]]);
        $run = $this->versionOf();
        $this->assertSame(1, $run['exit'], $run['output']);
        $this->assertStringContainsString("::error::HEAD's text is pull request #7's description, edited after the merge, and the merge commit holds it wrapped", $run['output']);
        $this->assertSame([], $run['outputs']);

        // The control: a reader that takes the description without comparing
        // it with the merge commit releases.
        $run = $this->versionOf($this->mutant(
            "if [ \"\$(printf '%s' \"\$description\" | tr -d ' \\t\\r\\n')\" = \"\$(printf '%s' \"\$commit_body\" | tr -d ' \\t\\r\\n')\" ]; then",
            'if true; then'
        ));
        $this->assertSame(0, $run['exit'], $run['output']);

        $this->history(['Start', 'tag v1.2.3', 'branch topic', 'Add a feature', 'switch main', ['pull' => 'topic', 'description' => $merged, 'listed' => "Adds a feature.\n\n[bump:major]"], 'Fix']);
        $run = $this->versionOf();
        $this->assertSame('1.3.0', $run['outputs']['version'] ?? null, $run['output']);
        $this->assertStringContainsString("The markers of {$this->rev('HEAD~1')} are its message, since pull request #7's description, edited after the merge", $run['output']);
    }

    /**
     * A description whose whitespace was edited after the merge still equals
     * the merge commit, and is read: a marker of a sentence that now stands
     * on a line of its own is a line the merge commit lacks, so it does not
     * count, and the notes are the description.
     */
    public function testADescriptionEditedInWhitespaceMakesNoMarker(): void
    {
        $listed = "A breaking change says\n[bump:major]\nin its description.\n\n[deploy_summary]";
        $this->history(['Start', 'tag v1.2.3', 'branch topic', 'Add a feature', 'switch main', ['pull' => 'topic', 'description' => "A breaking change says [bump:major] in its description.\n\n[deploy_summary]", 'listed' => $listed]]);
        $run = $this->versionOf();

        $this->assertSame('1.2.4', $run['outputs']['version'] ?? null, $run['output']);
        $this->assertSame("A breaking change says\n[bump:major]\nin its description.", $run['notes']);
    }

    /**
     * A commit no pull request merged, a direct push among them, and a
     * commit on a pull request's branch, which GitHub lists with a pull
     * request whose merge commit is another, are read as their messages.
     */
    public function testACommitNoPullRequestMergedIsReadAsItsMessage(): void
    {
        $this->history(['Start', 'tag v1.2.3', "Add a feature\n\n[bump:minor]"]);
        $run = $this->versionOf();
        $this->assertSame('1.3.0', $run['outputs']['version'] ?? null, $run['output']);
        $this->assertSame(['api --paginate repos/langsys/langsys-php-laravel/commits/' . $this->rev('HEAD') . '/pulls'], $run['gh']);

        // Its pull request's description equals the branch commit's body,
        // without the line of markers: read as the commit's, it would make
        // the marker a sentence's.
        $this->history(['Start', 'tag v1.2.3', 'branch topic', "Rework the API\n\nBreaks the API\n[bump:major]", 'switch main', ['pull' => 'topic', 'description' => 'Breaks the API [bump:major]']]);
        $this->pulls($this->rev('topic'), [['number' => 7, 'merge_commit_sha' => $this->rev('HEAD'), 'merged_at' => '2026-12-11T12:00:00Z', 'body' => 'Breaks the API [bump:major]']]);
        $run = $this->versionOf();
        $this->assertSame('2.0.0', $run['outputs']['version'] ?? null, $run['output']);
        $this->assertSame(['api --paginate repos/langsys/langsys-php-laravel/commits/' . $this->rev('topic') . '/pulls'], $run['gh']);
    }

    /**
     * Only a merged pull request's merge commit is read through it: GitHub
     * gives an open or closed one a merge_commit_sha too. The lookup's pages
     * come as gh --paginate writes them, one array after another.
     */
    public function testOnlyAMergedPullRequestIsReadOnWhicheverPageItIs(): void
    {
        $this->history(['Start', 'tag v1.2.3', "Add a feature\n\n[bump:minor]"]);
        $sha = $this->rev('HEAD');
        $this->pulls($sha, [['number' => 9, 'merge_commit_sha' => $sha, 'merged_at' => null, 'body' => "Add a feature\n\n[bump:major]"]]);
        $this->assertReleases('1.3.0');

        $notes = "The description.\n\n- One change, described at more length than the 72 columns GitHub wraps at";
        $this->history(['Start', 'tag v1.2.3', 'branch topic', 'Add a feature', 'switch main', ['pull' => 'topic', 'description' => "$notes\n\n[bump:minor] [deploy_summary]"]]);
        $sha = $this->rev('HEAD');
        $listed = json_decode(file_get_contents($this->dir . "/pulls/$sha.json"), true);
        $other = ['number' => 3, 'merge_commit_sha' => str_repeat('0', 40), 'merged_at' => '2026-12-01T12:00:00Z', 'body' => 'Another.'];
        file_put_contents($this->dir . "/pulls/$sha.json", json_encode(array_fill(0, 30, $other)) . "\n" . json_encode($listed));
        $run = $this->versionOf();
        $this->assertSame('1.3.0', $run['outputs']['version'] ?? null, $run['output']);
        $this->assertSame($notes, $run['notes'], 'The pull request on the second page was not read.');
    }

    /** A lookup GitHub answers with an error, not with no pull request, fails the run before anything is published. */
    public function testALookupThatFailsFailsTheRun(): void
    {
        $this->history(['Start', 'tag v1.2.3', "Add a feature\n\n[bump:minor]"]);
        $this->pulls($this->rev('HEAD'), 'error');
        $run = $this->versionOf();
        $this->assertSame(1, $run['exit'], $run['output']);
        $this->assertStringContainsString('::error::GitHub could not be asked which pull request merged HEAD', $run['output']);
        $this->assertSame([], $run['outputs']);

        $this->history(['Start', 'tag v1.2.3', "Add a feature\n\n[bump:minor]", 'Fix']);
        $this->pulls($this->rev('HEAD~1'), 'error');
        $run = $this->versionOf();
        $this->assertSame(1, $run['exit'], $run['output']);
        $this->assertStringContainsString('::error::GitHub could not be asked which pull request merged ' . $this->rev('HEAD~1'), $run['output']);
        $this->assertSame([], $run['outputs']);
    }

    /**
     * Only a commit whose body holds a directive line is looked up. A
     * subject is read as it is, since GitHub never wraps it: a direct push of
     * `git commit -m "[bump:minor]"` bumps the minor version, and one of
     * `[bump:none]` releases nothing.
     */
    public function testACommitWithoutADirectiveLineInItsBodyIsNeverLookedUp(): void
    {
        $this->history(['Start', 'tag v1.2.3', 'Fix one', '[bump:minor]', "Fix two\n\nWhat it fixes."]);
        $run = $this->versionOf();
        $this->assertSame('1.3.0', $run['outputs']['version'] ?? null, $run['output']);
        $this->assertSame([], $run['gh']);

        $this->history(['Start', 'tag v1.2.3', '[bump:none]']);
        $run = $this->versionOf();
        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertSame('', $run['outputs']['version'], $run['output']);
        $this->assertSame([], $run['gh']);
    }

    /**
     * A line of markers longer than 72 characters would reach the merge
     * commit broken in two, and the release would never read it, so the dry
     * run fails. GitHub drops a wrapped line's indentation, so only the
     * markers count.
     */
    public function testALineOfMarkersGitHubsWrapWouldBreakFailsTheDryRun(): void
    {
        $this->history(['Start', 'tag v1.2.3', 'branch topic', 'Add a feature', 'switch main', 'merge topic']);
        $long = '[version:2.0.0]   [deploy_summary] [skip notification] [notify] [skip changelog]';
        $this->assertSame(80, strlen($long));

        $run = $this->versionOf(null, ['pull_request' => ['body' => "Notes.\n\n$long"]]);
        $this->assertSame(1, $run['exit'], $run['output']);
        $this->assertStringContainsString("::error::The line of markers \"$long\" is longer than 72 characters", $run['output']);

        $fits = '[version:2.0.0] [deploy_summary] [skip notification] [skip changelog]';
        foreach ([$fits, "     $fits  "] as $line) {
            $run = $this->versionOf(null, ['pull_request' => ['body' => "Notes.\n\n$line"]]);
            $this->assertSame('2.0.0', $run['outputs']['version'] ?? null, $run['output']);
        }
    }

    /** Every directive line counts, one inside a fenced code block too, as the deploy script reads it. */
    public function testAMarkerInAFencedCodeBlockCounts(): void
    {
        $this->history(['Start', 'tag v1.2.3', "Show the markers\n\n```\n[bump:minor]\n```"]);

        $this->assertReleases('1.3.0');
    }

    /** A description written in a browser ends its lines in CRLF, which its merge commit does not hold. */
    public function testAPullRequestsDescriptionWithCrlfLineEnds(): void
    {
        $this->history(['Start', 'tag v1.2.3', 'branch topic', 'Add a feature', 'switch main', ['pull' => 'topic', 'description' => "The description.\r\n\r\n- One change\r\n\r\n[bump:minor] [deploy_summary]\r\n"]]);
        $run = $this->versionOf();

        $this->assertSame('1.3.0', $run['outputs']['version'] ?? null, $run['output']);
        $this->assertSame("The description.\n\n- One change", $run['notes']);
        $this->assertStringContainsString("pull request #7's description", $run['output']);
    }

    // ------------------------------------------------------------------

    /**
     * Build a repository from steps: a commit's message, `tag <name>`,
     * `branch <name>` (made and checked out), `switch <name>`, `merge <name>`
     * (a merge commit), `checkout <commit>` (HEAD detached there, as a run of
     * an older merge checks it out), `with <path> <message>` (a commit adding
     * that file), `add-workflow <message>` (a commit adding release on
     * merge), or a pull request's merge, given as an array (pullRequest()).
     * The first commit holds release on merge unless a later step adds it.
     */
    private function history(array $steps): void
    {
        ScriptRun::removeTree($this->dir . '/repo');
        $this->repo = $this->dir . '/repo';
        mkdir($this->repo . '/.github/workflows', 0777, true);
        foreach (glob($this->dir . '/{pulls,releases}/*', GLOB_BRACE) as $file) {
            unlink($file);
        }
        $this->git('init -q -b main');
        $adds = (bool) preg_grep('/^add-workflow /', array_filter($steps, 'is_string'));
        $first = true;

        foreach ($steps as $step) {
            if (is_array($step)) {
                $this->pullRequest($step);
                continue;
            }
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

    /**
     * Merge a branch as GitHub merges a pull request with PR_TITLE and
     * PR_BODY: the title and (#N) as the subject, and the description
     * wrapped at 72 columns as the body, unless a `message` is given. GitHub
     * then lists the pull request as merged by that commit, with its
     * description as it stands: `listed`, when it was edited after the merge.
     *
     * @param array{pull: string, description: string, number?: int, listed?: string, message?: string} $step
     */
    private function pullRequest(array $step): void
    {
        $number = $step['number'] ?? 7;
        file_put_contents($this->dir . '/message', $step['message'] ?? "Add a feature (#$number)\n\n" . self::wrapped($step['description']));
        $this->git('merge -q --no-ff --cleanup=verbatim -F ' . escapeshellarg($this->dir . '/message') . ' ' . escapeshellarg($step['pull']));
        $sha = $this->rev('HEAD');
        $this->pulls($sha, [[
            'number' => $number,
            'merge_commit_sha' => $sha,
            'merged_at' => '2026-12-11T12:00:00Z',
            'body' => $step['listed'] ?? $step['description'],
        ]]);
    }

    /**
     * A pull request's description as GitHub writes it into the merge commit:
     * every line longer than 72 columns loses its indentation and breaks at
     * its spaces. testGitHubsWrapIsTheWrapOfARealMerge holds it to a real one.
     */
    private static function wrapped(string $description): string
    {
        return implode("\n", array_map(function (string $line) {
            return mb_strlen($line) > 72 ? wordwrap(ltrim($line), 72, "\n", false) : $line;
        }, explode("\n", str_replace("\r", '', $description))));
    }

    /** What GitHub lists as a commit's pull requests: an array of them, or 'error' for a lookup that fails. */
    private function pulls(string $sha, $listed): void
    {
        if ($listed === 'error') {
            touch($this->dir . "/pulls/$sha.error");
        } else {
            file_put_contents($this->dir . "/pulls/$sha.json", json_encode($listed));
        }
    }

    private function rev(string $rev): string
    {
        exec('git -C ' . escapeshellarg($this->repo) . ' rev-parse ' . escapeshellarg($rev) . ' 2>&1', $out, $status);
        $this->assertSame(0, $status, implode("\n", $out));

        return $out[0];
    }

    /**
     * langsys-js-vue's pull request #4, merged on GitHub: its description, and
     * the merge commit GitHub wrote from it.
     *
     * @return array{0: string, 1: string}
     */
    private function realMerge(): array
    {
        $dir = dirname(__DIR__) . '/Fixtures/github-merge/';

        return [file_get_contents($dir . 'langsys-js-vue-4-description.md'), file_get_contents($dir . 'langsys-js-vue-4-merge-message.txt')];
    }

    /** The scripts with one change to release-markers.sh, for a control. */
    private function mutant(string $find, string $replace): string
    {
        $markers = file_get_contents(ScriptRun::root() . '/.github/scripts/release-markers.sh');
        $this->assertSame(1, substr_count($markers, $find), $find);
        @mkdir($this->dir . '/mutant');
        file_put_contents($this->dir . '/mutant/release-markers.sh', str_replace($find, $replace, $markers));
        copy(ScriptRun::root() . '/.github/scripts/release-version.sh', $this->dir . '/mutant/release-version.sh');

        return $this->dir . '/mutant/release-version.sh';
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
     * @return array{exit: int, output: string, outputs: array<string, string>, notes: string, gh: string[]}
     */
    private function versionOf(?string $script = null, ?array $event = null): array
    {
        @unlink($this->dir . '/outputs');
        @unlink($this->dir . '/notes');
        @unlink($this->dir . '/gh.log');
        $env = [
            'PATH' => $this->dir . '/bin:' . getenv('PATH'),
            'HOME' => $this->dir . '/home',
            'NOTES_FILE' => $this->dir . '/notes',
            'GITHUB_OUTPUT' => $this->dir . '/outputs',
            'GITHUB_REPOSITORY' => 'langsys/langsys-php-laravel',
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
        $gh = is_file($this->dir . '/gh.log') ? file($this->dir . '/gh.log', FILE_IGNORE_NEW_LINES) : [];

        return $run + ['outputs' => $outputs, 'notes' => $notes, 'gh' => $gh];
    }

    private function assertReleases(string $version, ?string $script = null, string $case = ''): void
    {
        $run = $this->versionOf($script);

        $this->assertSame(0, $run['exit'], "$case\n" . $run['output']);
        $this->assertSame('v' . $version, $run['outputs']['tag'] ?? null, "$case\n" . $run['output']);
        $this->assertSame($version, $run['outputs']['version'], $case);
    }
}
