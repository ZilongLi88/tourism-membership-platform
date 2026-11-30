<?php

use Tests\Support\CustomerLoginFoundation;

require __DIR__.'/seed-a6-customer-browser.php';
if (getenv('A6_REVIEW_BROWSER_FIXTURE') !== '1') {
    throw new RuntimeException('Explicit review fixture flag required.');
}
CustomerLoginFoundation::account(['display_name' => 'Assisted Recovery Customer']);
$directory = sys_get_temp_dir().'/tourism-a6-review-browser';
if (! is_dir($directory)) {
    mkdir($directory, 0700, true);
}
foreach (glob($directory.'/*.capture') as $file) {
    unlink($file);
}
echo "Isolated A6 review fixtures ready.\n";
