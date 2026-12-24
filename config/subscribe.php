<?php

return [
    // F-P-05-10: epoch of the subscribe-address changeover. Accounts
    // created before this instant that never rotated their token are
    // prompted to migrate; accounts created at/after it received the
    // new address from day one. Kept as deployment configuration so
    // the value can move without a controller change.
    'migration_changeover_epoch' => 1793938597,
];
