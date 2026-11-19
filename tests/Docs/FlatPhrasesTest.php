<?php

namespace Langsys\Laravel\Tests\Docs;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * ICU-7: every surface that shows a developer how to use this package writes a phrase flat, as
 * the sentence reads, each value a placeholder: `You have :count new messages`. None writes a
 * `plural`, `select` or `selectordinal` into a phrase, because Langsys makes each language's
 * forms, the base language's included.
 *
 * ICU appears in the documentation in three roles only, each a passage named in EXEMPT with its
 * role:
 * - `catalog`: what the catalog returns, for code that renders a catalog string itself or for a
 *   reader wondering what a translation holds;
 * - `mig-4`: what the conversion turns a Laravel plural already in the app's lang files into,
 *   which the package registers, not the developer;
 * - `counter-example`: ICU marked wrong, beside the flat phrase that replaces it.
 * A new ICU example fails here until someone decides it belongs in one of them and names it, and
 * a named passage that is reworded, repeated or loses its marking fails too, so it is decided
 * again.
 *
 * The surfaces are every Markdown document outside tests/ and vendor/ (the README, the upgrade
 * guide, docs/) and every file in examples/, of the files git tracks or would track: one it
 * ignores is in no download and on no page. CHANGELOG.md records what earlier releases did and
 * is outside the rule; CONFORMANCE.md grades this package against the spec, quotes the spec's
 * rules about ICU, and is not in the Composer download.
 *
 * The shape is langsys-php's own check (`tests/Docs/FlatPhrasesTest.php`), so the two packages
 * decide a passage the same way. _scan() reads a file's text as data, so each check is proven by
 * planting the defect it exists to catch.
 */
class FlatPhrasesTest extends TestCase
{
    /**
     * An ICU argument that selects a branch: `{count, plural, …}`, `{name_gender, select, …}`,
     * `{0, plural, …}`. ICU names an argument with any run of characters but space and syntax, or
     * with a number.
     */
    private const ICU_CONSTRUCT = '/\{\s*[^\s{},]+\s*,\s*(?:plural|select|selectordinal)\b/';

    private const ROLES = ['catalog', 'mig-4', 'counter-example'];

    /** Documents outside the rule, each with its reason. Any other document is scanned. */
    private const OUTSIDE = [
        'CHANGELOG.md'   => 'a changelog records what earlier releases did',
        'CONFORMANCE.md' => 'grades this package against the spec for its maintainers, and is not in the Composer download',
    ];

    /**
     * The passages where ICU is allowed. `text` occurs exactly once in `file` and holds every
     * construct it exempts. `mark` is what shows the passage for what it is, on its own line or in
     * the three lines before it, where the sentence introducing a code block sits. A
     * counter-example's `flat` is its flat replacement, on its own line or the line on either side.
     */
    private const EXEMPT = [
        [
            'file' => 'docs/server-messages.md',
            'role' => 'mig-4',
            'text' => '`{count, plural, one {# apple} other {# apples}}`',
            'mark' => 'with `:count apple|:count apples` becomes',
        ],
        [
            // Why a call cannot supply every argument a translation holds.
            'file' => 'ROADMAP.md',
            'role' => 'catalog',
            'text' => '`{name_gender, select, …}`',
            'mark' => 'A catalog value can carry',
        ],
    ];

    public function testItScansTheReadmeTheUpgradeGuideAndTheDocs(): void
    {
        $surfaces = self::_surfaces();

        foreach (['README.md', 'UPGRADING.md', 'ROADMAP.md', 'docs/server-messages.md', 'docs/local-testing.md'] as $expected) {
            $this->assertContains($expected, $surfaces);
        }

        foreach (array_keys(self::OUTSIDE) as $outside) {
            $this->assertNotContains($outside, $surfaces);
        }

        foreach ($surfaces as $surface) {
            $this->assertDoesNotMatchRegularExpression('#^(tests|vendor)/#', $surface);
        }
    }

    public function testNoSurfaceWritesIcuIntoAPhraseOutsideTheNamedPassages(): void
    {
        $findings = [];

        foreach (self::_surfaces() as $surface) {
            array_push($findings, ...self::_scan($surface, (string) file_get_contents(self::_root() . '/' . $surface), self::EXEMPT));
        }

        $this->assertSame([], $findings);
    }

    public function testEveryNamedPassageHasARoleAndIsInAScannedSurface(): void
    {
        $surfaces = self::_surfaces();

        foreach (self::EXEMPT as $passage) {
            $this->assertContains($passage['role'], self::ROLES);
            $this->assertContains($passage['file'], $surfaces);
            $this->assertSame(1, preg_match(self::ICU_CONSTRUCT, $passage['text']), $passage['text']);

            if ($passage['role'] === 'counter-example') {
                $this->assertSame(0, preg_match(self::ICU_CONSTRUCT, $passage['flat']), $passage['flat']);
            }
        }
    }

    public function testTheChangelogIsOutsideTheRule(): void
    {
        $this->assertArrayHasKey('CHANGELOG.md', self::OUTSIDE);
        $this->assertNotContains('CHANGELOG.md', self::_surfaces());
    }

    public function testFlatPhrasesPass(): void
    {
        $flat = implode("\n", [
            "__('You have :count new messages', ['count' => \$count]);",
            '`You have {count} new messages`',
            "\$count === 0 ? __('Your inbox is empty.') : __('You have :count new messages', ['count' => \$count]);",
            "@lang('Based on :n <strong>reviews</strong>', ['n' => \$n])",
        ]);

        $this->assertSame([], self::_scan('x.md', $flat, []));
    }

    /** Each way ICU is written into a phrase, planted in a scanned surface, fails it on its own. */
    public function testItFailsOnIcuWrittenIntoAPhrase(): void
    {
        foreach ([
            'a translate call'           => "__('{count, plural, one {# item} other {# items}}', ['count' => \$n]);",
            'no spaces'                  => "__('{n,plural,one{# item}other{# items}}', ['n' => \$n]);",
            'a double-quoted string'     => "__(\"{count, plural, one {# item} other {# items}}\");",
            'a Blade directive'          => "@lang('{count, plural, one {# review} other {# reviews}}', ['count' => \$count])",
            'a lang file line'           => "'items' => '{count, plural, one {# item} other {# items}}',",
            'a select'                   => "__('{who_gender, select, male {He} other {They}} left');",
            'a selectordinal in prose'   => 'Write `{place, selectordinal, one {#st} two {#nd} other {#th}}` and it works.',
            'an =0 branch in an example' => "echo __('{count, plural, =0 {None} other {# left}}', ['count' => \$count]);",
            'a numbered argument'        => "__('{0, plural, one {# item} other {# items}}');",
            'an argument named in another language' => "__('{número, plural, one {# artículo} other {# artículos}}');",
        ] as $what => $text) {
            $findings = self::_scan('README.md', $text, []);

            $this->assertCount(1, $findings, $what);
            $this->assertStringContainsString('ICU construct in a phrase', $findings[0], $what);
        }
    }

    public function testTheWordsPluralAndSelectWithNoArgumentPass(): void
    {
        $text = '`<select>` picks a locale; a `|` plural over `:count` is converted; a {select} placeholder; {n, number}';

        $this->assertSame([], self::_scan('x.md', $text, []));
    }

    public function testACatalogPassageIsAllowedWhereItsMarkingIs(): void
    {
        $text = "The catalog returns it for Spanish as\n\n```\n{count, plural, one {# mensaje} other {# mensajes}}\n```";

        $this->assertSame([], self::_scan('x.md', $text, [self::_catalogPassage()]));
    }

    public function testACatalogPassageFailsWhenItsMarkingIsMoreThanThreeLinesAbove(): void
    {
        $text = "The catalog returns it for Spanish as\n\n\n\n{count, plural, one {# mensaje} other {# mensajes}}";

        $this->assertStringContainsString('lost its marking', implode("\n", self::_scan('x.md', $text, [self::_catalogPassage()])));
    }

    public function testACounterExampleMarkedWrongBesideItsFlatPhrasePasses(): void
    {
        $this->assertSame([], self::_scan('x.md', self::_markedCounterExample(), [self::_counterExample()]));
    }

    public function testACounterExampleFailsWhenItLosesItsMarking(): void
    {
        $findings = self::_scan('x.md', str_replace('❌', '', self::_markedCounterExample()), [self::_counterExample()]);

        $this->assertCount(1, $findings);
        $this->assertStringContainsString('lost its marking', $findings[0]);
    }

    public function testACounterExampleFailsWhenItsFlatReplacementIsGone(): void
    {
        $findings = self::_scan('x.md', explode("\n", self::_markedCounterExample())[1], [self::_counterExample()]);

        $this->assertCount(1, $findings);
        $this->assertStringContainsString('no flat replacement', $findings[0]);
    }

    public function testASecondCopyOfANamedPassageFailsAndSoDoesAConstructOutsideIt(): void
    {
        $wrong = explode("\n", self::_markedCounterExample())[1];

        $twice = self::_scan('x.md', self::_markedCounterExample() . "\n" . $wrong, [self::_counterExample()]);
        $this->assertCount(2, $twice);
        $this->assertStringContainsString('more than once', $twice[0]);
        $this->assertStringContainsString('ICU construct in a phrase', $twice[1]);

        $other = self::_scan('x.md', self::_markedCounterExample() . "\n" . "__('{n, plural, one {#} other {#}}');", [self::_counterExample()]);
        $this->assertCount(1, $other);
        $this->assertStringContainsString('ICU construct in a phrase', $other[0]);
    }

    public function testANamedPassageThatNoLongerExistsFails(): void
    {
        $findings = self::_scan('x.md', 'You have {count} new messages', [self::_counterExample()]);

        $this->assertCount(1, $findings);
        $this->assertStringContainsString('not found', $findings[0]);
    }

    public function testAPassageNamedForAnotherFileExemptsNothingHere(): void
    {
        $findings = self::_scan('y.md', self::_markedCounterExample(), [self::_counterExample()]);

        $this->assertCount(1, $findings);
        $this->assertStringContainsString('ICU construct in a phrase', $findings[0]);
    }

    /**
     * What is wrong in one surface: an ICU construct no named passage holds, or a named passage
     * that is missing, repeated, unmarked, or a counter-example with no flat phrase beside it.
     * Each finding is `file:line problem`.
     *
     * @return list<string>
     */
    private static function _scan(string $file, string $text, array $exempt): array
    {
        $findings = [];
        $lines = explode("\n", $text);
        $spans = [];

        foreach ($exempt as $passage) {
            if ($passage['file'] !== $file) {
                continue;
            }

            $role = $passage['role'];
            $first = strpos($text, $passage['text']);

            if ($first === false) {
                $findings[] = "$file:0 named passage ($role) not found: " . $passage['text'];

                continue;
            }

            $line = self::_lineOf($text, $first);

            if (strpos($text, $passage['text'], $first + 1) !== false) {
                $findings[] = "$file:$line named passage ($role) appears more than once: " . $passage['text'];
            }

            $spans[] = [$first, $first + strlen($passage['text'])];
            $from = max(0, $line - 4);

            if (!str_contains(implode("\n", array_slice($lines, $from, $line - $from)), $passage['mark'])) {
                $findings[] = "$file:$line named passage ($role) lost its marking: " . $passage['mark'];
            }

            if ($role === 'counter-example') {
                $from = max(0, $line - 2);

                if (!str_contains(implode("\n", array_slice($lines, $from, $line + 1 - $from)), $passage['flat'])) {
                    $findings[] = "$file:$line counter-example has no flat replacement beside it: " . $passage['flat'];
                }
            }
        }

        preg_match_all(self::ICU_CONSTRUCT, $text, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[0] as [, $at]) {
            foreach ($spans as [$start, $end]) {
                if ($at >= $start && $at < $end) {
                    continue 2;
                }
            }

            $line = self::_lineOf($text, $at);
            $findings[] = "$file:$line ICU construct in a phrase, not a named passage: " . trim($lines[$line - 1]);
        }

        return $findings;
    }

    /** A file git ignores, such as a developer's own notes, is in no download and on no page. */
    public function testAFileGitIgnoresIsNoSurface(): void
    {
        $root = sys_get_temp_dir() . '/flat-phrases-' . bin2hex(random_bytes(6));
        mkdir($root . '/examples', 0700, true);

        try {
            exec('git -C ' . escapeshellarg($root) . ' init -q 2>&1', $output, $status);
            $this->assertSame(0, $status, 'git init: ' . implode(' ', $output));
            file_put_contents($root . '/.gitignore', "NOTES.md\n");
            file_put_contents($root . '/README.md', 'You have {count} new messages');
            file_put_contents($root . '/NOTES.md', '{count, plural, one {# item} other {# items}}');
            file_put_contents($root . '/examples/demo.php', '<?php');

            $this->assertSame(['README.md', 'examples/demo.php'], self::_surfaces($root));
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    /** @return list<string>  Paths from the repository root, forward slashes, sorted. */
    private static function _surfaces(?string $root = null): array
    {
        $root ??= self::_root();
        $listed = self::_gitFiles($root);
        $surfaces = [];
        $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            fn (SplFileInfo $file) => !in_array(substr($file->getPathname(), strlen($root) + 1), ['.git', 'vendor', 'tests', 'node_modules'], true)
        ));

        foreach ($files as $file) {
            $path = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));

            $isSurface = (str_ends_with($path, '.md') && !array_key_exists($path, self::OUTSIDE)) || str_starts_with($path, 'examples/');

            if ($isSurface && ($listed === null || isset($listed[$path]))) {
                $surfaces[] = $path;
            }
        }

        sort($surfaces);

        return $surfaces;
    }

    /**
     * The files under $root that git tracks or would track, as keys, or null where git cannot say,
     * when every file is a surface.
     *
     * @return array<string, true>|null
     */
    private static function _gitFiles(string $root): ?array
    {
        $listing = shell_exec('git -C ' . escapeshellarg($root) . ' ls-files --cached --others --exclude-standard -z 2>/dev/null');

        if (!is_string($listing) || $listing === '') {
            return null;
        }

        return array_fill_keys(array_filter(explode("\0", $listing), 'strlen'), true);
    }

    private static function _root(): string
    {
        return dirname(__DIR__, 2);
    }

    private static function _lineOf(string $text, int $offset): int
    {
        return substr_count($text, "\n", 0, $offset) + 1;
    }

    private static function _catalogPassage(): array
    {
        return [
            'file' => 'x.md',
            'role' => 'catalog',
            'text' => '{count, plural, one {# mensaje} other {# mensajes}}',
            'mark' => 'The catalog returns it',
        ];
    }

    private static function _counterExample(): array
    {
        return [
            'file' => 'x.md',
            'role' => 'counter-example',
            'text' => "__('{count, plural, one {#} other {#}}');",
            'mark' => '❌',
            'flat' => "__('You have :count new messages');   // ✅",
        ];
    }

    private static function _markedCounterExample(): string
    {
        return "__('You have :count new messages');   // ✅\n"
            . "__('{count, plural, one {#} other {#}}');   // ❌ ICU written by hand";
    }
}
