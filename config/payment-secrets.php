<?php

// Registered reference => JSON file relative to storage/secrets/.
// M14 (user-authorized 2026-12-17): cilipay pid 1002 merchant key lives in
// storage/secrets/cilipay/pid1002.json on the panel host only; the file is
// created by the deployment batch, never committed, never backed up in clear.
return [
    'cilipay_pid1002' => 'cilipay/pid1002.json',
];
