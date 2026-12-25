<?php

/*
 * R2-P3-C-DB-13-X (wave7 T2B): the node-agent installer coordinates —
 * repository, pinned commit and pinned SHA-256 — live in exactly one
 * place. Both install-command builders (MachineNodeProvisioner and
 * the admin MachineController) read from here, so the pending
 * repository-rename batch flips a single config value (and the two
 * test expectations that pin the literal name) instead of hunting
 * literals across the panel. Defaults are byte-identical to the
 * previous hard-coded pins; the repository has NOT been renamed yet.
 */
return [
    'repository' => env('MACHINE_INSTALLER_REPOSITORY', 'ziruiya/xboard-node'),
    'commit' => env('MACHINE_INSTALLER_COMMIT', '9499a9b4ac3ff37a99dd443babba7ce8baebd47a'),
    'sha256' => env('MACHINE_INSTALLER_SHA256', 'bba7ad372cd3a7955e7621ee1b1d49a8f5e29117641779762b832db342b29400'),

    'url' => 'https://raw.githubusercontent.com/' . env('MACHINE_INSTALLER_REPOSITORY', 'ziruiya/xboard-node')
        . '/' . env('MACHINE_INSTALLER_COMMIT', '9499a9b4ac3ff37a99dd443babba7ce8baebd47a') . '/install.sh',
];
