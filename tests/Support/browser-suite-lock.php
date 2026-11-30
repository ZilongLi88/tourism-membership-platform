<?php

// Keep this resource alive in the launcher until its HTTP child exits.
// Shared-database stateful suites must never seed over another running suite.
$browserSuiteLock = fopen(sys_get_temp_dir().'/tourism-stateful-browser.lock', 'c');
if ($browserSuiteLock === false || ! flock($browserSuiteLock, LOCK_EX | LOCK_NB)) {
    throw new RuntimeException('Another stateful browser suite owns the test database. Run dedicated suites serially.');
}
