<?php

use Symfony\Component\Process\Process;

it('refuses a second stateful browser owner and permits startup after release', function () {
    $lock = fopen(sys_get_temp_dir().'/tourism-stateful-browser.lock', 'c');
    if (! flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        throw new RuntimeException('Stop the browser fixture before running acceptance isolation tests.');
    }
    try {
        $process = new Process([PHP_BINARY, base_path('tests/Support/browser-suite-lock.php')]);
        $process->run();
        expect($process->isSuccessful())->toBeFalse()
            ->and($process->getErrorOutput())->toContain('Run dedicated suites serially');
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    $process = new Process([PHP_BINARY, base_path('tests/Support/browser-suite-lock.php')]);
    $process->mustRun();
    expect($process->getExitCode())->toBe(0);
});

it('keeps stateful A11 and A13 journeys out of the generic array-session runner', function () {
    $process = new Process(['node', base_path('node_modules/@playwright/test/cli.js'), 'test', '--list'], base_path());
    $process->setTimeout(30);
    $process->mustRun();
    expect($process->getOutput())->toContain('Total:');
    foreach (['a11-activities', 'a11-member-activities', 'a11-inbox', 'a13-business-journey'] as $suite) {
        expect($process->getOutput())->not->toContain($suite.'.spec.ts');
    }
});

it('refuses host evidence access without explicit fixture authority', function () {
    $process = new Process([PHP_BINARY, base_path('tests/Support/a13-evidence.php'), 'snapshot'], base_path(), ['A13_BROWSER_CAPTURE' => false]);
    $process->run();
    expect($process->isSuccessful())->toBeFalse()
        ->and($process->getErrorOutput())->toContain('Explicit host-only acceptance mode required');
});

it('refuses fixture setup before connecting outside explicit testing authority', function (string $environment, string $flag) {
    $process = new Process([PHP_BINARY, base_path('tests/Support/seed-a13-browser.php')], base_path(), [
        'APP_ENV' => $environment, 'A13_BROWSER_FIXTURE' => $flag,
        'DB_HOST' => '/a13-deliberately-unavailable',
    ]);
    $process->run();
    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toBe("A13 setup requires explicit testing fixture authority.\n");
})->with([['production', '1'], ['local', '1'], ['testing', '0']]);
