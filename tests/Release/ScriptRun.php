<?php

namespace Langsys\Laravel\Tests\Release;

use PHPUnit\Framework\Assert;

/**
 * Runs one of the release scripts in .github/scripts as a workflow step runs
 * it: bash, a working directory, an environment of its own, and a time limit,
 * so a script that hangs fails its test rather than holding CI for hours.
 */
final class ScriptRun
{
    public static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * The tools both scripts and their stand-ins use. CI runs every one of
     * these tests (--fail-on-skipped), so a missing tool fails them.
     */
    public static function requireTools(string ...$tools): void
    {
        Assert::assertSame('/', DIRECTORY_SEPARATOR, 'The release scripts run on a Unix system.');
        foreach ($tools as $tool) {
            exec('command -v ' . escapeshellarg($tool) . ' 2>/dev/null', $out, $status);
            Assert::assertSame(0, $status, "The release scripts' tests need $tool.");
        }
    }

    /**
     * @param string $script a script in .github/scripts, or a path of its own
     * @param array<string, string|null> $env a variable given as null is not set
     * @return array{exit: int, output: string}
     */
    public static function run(string $script, string $cwd, array $env, int $limit = 60): array
    {
        $env = array_filter($env, function ($value) {
            return $value !== null;
        });

        $process = proc_open(
            ['bash', $script[0] === '/' ? $script : self::root() . '/.github/scripts/' . $script],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $cwd,
            $env
        );

        stream_set_blocking($pipes[1], false);
        $output = '';
        $deadline = microtime(true) + $limit;
        while (!feof($pipes[1])) {
            if (microtime(true) > $deadline) {
                proc_terminate($process, 9);
                fclose($pipes[1]);
                proc_close($process);
                Assert::fail("$script was still running after $limit seconds:\n" . $output);
            }
            $read = [$pipes[1]];
            $write = $except = null;
            if (stream_select($read, $write, $except, 1) > 0) {
                $output .= (string) fread($pipes[1], 65536);
            }
        }
        fclose($pipes[1]);

        return ['exit' => proc_close($process), 'output' => $output];
    }

    /** What a script printed between ::stop-commands::<token> and ::<token>::. */
    public static function stopped(string $output): ?string
    {
        if (!preg_match('/^::stop-commands::([0-9a-f]{32})\n(.*?)\n?::\1::$/ms', $output, $m)) {
            return null;
        }

        return $m[2];
    }

    public static function removeTree(string $dir): void
    {
        if ($dir !== '' && is_dir($dir)) {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }
}
