<?php

declare(strict_types=1);

$composerAutoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($composerAutoload)) {
    require_once $composerAutoload;
}
require dirname(__DIR__) . '/app/Core/Autoload.php';

$files = array_merge(
    glob(__DIR__ . '/Unit/*Test.php') ?: [],
    glob(__DIR__ . '/Integration/*Test.php') ?: []
);
sort($files, SORT_STRING);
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
