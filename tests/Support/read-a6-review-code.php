<?php

// Test host-only capture decoder. Output is consumed in memory by Playwright, never logged.
use Illuminate\Encryption\Encrypter;

require __DIR__.'/../../vendor/autoload.php';
if (getenv('A6_REVIEW_BROWSER_CAPTURE') !== '1' || count($argv) !== 2) {
    exit(1);
}
$encrypted = file_get_contents(sys_get_temp_dir().'/tourism-a6-review-browser/'.hash('sha256', $argv[1]).'.capture');
echo (new Encrypter(str_repeat("\0", 32), 'AES-256-CBC'))->decryptString($encrypted);
