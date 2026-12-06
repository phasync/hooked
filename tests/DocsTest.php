<?php

/*
 * The README's programs run as written.
 *
 * A ```php block that starts with `<?php` is a complete program: it runs with the autoloader
 * prepended, for 10 seconds at most, and must exit with status 0. Other php blocks are fragments
 * and are not run; `<!-- not run: the reason -->` on the line just above a program skips it too.
 * A fenced block just below an `<!-- output -->` comment, after a program, is what the program
 * prints (compared without trailing whitespace).
 */

/** @return array<string, array{string, ?string, ?string}> program, why it is not run, its output */
function docPrograms(string $file): array
{
    $programs = [];
    $lines    = file($file, FILE_IGNORE_NEW_LINES);
    $last     = null;
    for ($i = 0; $i < count($lines); ++$i) {
        if (!preg_match('/^```(\w*)/', $lines[$i], $fence)) {
            continue;
        }
        $start = $i;
        $body  = [];
        while (++$i < count($lines) && '```' !== $lines[$i]) {
            $body[] = $lines[$i];
        }
        $before = $start > 0 ? trim($lines[$start - 1]) : '';
        if ('<!-- output -->' === $before && null !== $last) {
            $programs[$last][2] = implode("\n", $body);
        } elseif ('php' === $fence[1] && '<?php' === ($body[0] ?? '')) {
            $last            = basename($file) . ':' . ($start + 1);
            $programs[$last] = [implode("\n", $body) . "\n", preg_match('/^<!-- not run: (.+) -->$/', $before, $m) ? $m[1] : null, null];
        } elseif ('php' === $fence[1]) {
            $last = null;
        }
    }

    return $programs;
}

it('runs the program in the README', function (string $code, ?string $notRun, ?string $output) {
    null === $notRun || $this->markTestSkipped($notRun);
    $root = dirname(__DIR__);
    $dir  = sys_get_temp_dir() . '/hooked-doc-' . bin2hex(random_bytes(4));
    mkdir($dir);
    symlink("$root/vendor", "$dir/vendor");
    file_put_contents("$dir/program.php", $code);
    try {
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', "auto_prepend_file=$root/vendor/autoload.php", 'program.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$dir/out", 'w'], 2 => ['file', "$dir/err", 'w']],
            $pipes,
            $dir,
        );
        for ($t = microtime(true); proc_get_status($process)['running'] && microtime(true) - $t < 10;) {
            usleep(10000);
        }
        $late = proc_get_status($process)['running'];
        $late && proc_terminate($process, SIGKILL);
        $status = proc_close($process);
        [$out, $err] = [file_get_contents("$dir/out"), file_get_contents("$dir/err")];
        expect($late)->toBeFalse("still running after 10 s\n$out\n$err")
            ->and($status)->toBe(0, "exit status $status\n$out\n$err");
        null === $output || expect(rtrim($out))->toBe(rtrim($output));
    } finally {
        array_map('unlink', glob("$dir/*")); // the vendor link too
        rmdir($dir);
    }
})->with(docPrograms(dirname(__DIR__) . '/README.md'));
