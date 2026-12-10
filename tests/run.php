<?php

declare(strict_types=1);

require dirname(__DIR__) . '/app/Core/Autoload.php';

$files = glob(__DIR__ . '/Unit/*Test.php') ?: [];
$passed = 0;
$failed = 0;

foreach ($files as $file) {
    $tests = require $file;
    foreach ($tests as $name => $test) {
        try {
            $test();
            ++$passed;
            fwrite(STDOUT, "PASS {$name}\n");
        } catch (Throwable $exception) {
            ++$failed;
            fwrite(STDERR, "FAIL {$name}: {$exception->getMessage()}\n");
        }
    }
}

fwrite(STDOUT, sprintf("\n%d passed, %d failed\n", $passed, $failed));
exit($failed === 0 ? 0 : 1);
