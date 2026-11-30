<?php

use Tests\Support\CommunityFoundation;
use Tests\Support\MemberPortalFoundation;

// Reject unauthorized setup before bootstrapping or connecting. The reused
// fixture additionally checks the actual database identity before any reset.
if (getenv('APP_ENV') !== 'testing' || getenv('A13_NEGATIVE_FIXTURE') !== '1') {
    fwrite(STDERR, "A13 negative setup requires explicit testing fixture authority.\n");
    exit(1);
}
require __DIR__.'/seed-a11-member-activity-browser.php';
// Reuse approved historical fixtures; no acceptance business outcome is seeded.
$foreign = $members['History']->customer_id;
$booking = MemberPortalFoundation::booking($foreign);
MemberPortalFoundation::payment($booking, $foreign);
CommunityFoundation::notice($foreign);
echo "A132_FIXTURE_COMPLETE\n";
