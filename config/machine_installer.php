<?php

/*
 * R2-P3-C-DB-13-X (wave7 T2B): the node-agent installer coordinates —
 * repository, pinned commit and pinned SHA-256 — live in exactly one
 * place. Both install-command builders (MachineNodeProvisioner and
 * the admin MachineController) read from here, so the repository-
 * rename batch flipped a single config value (and the two test
 * expectations that pin the literal name) instead of hunting literals
 * across the panel. The repository took its current name in the
 * 2026-12-28 DB-13-X rename batch (the prior name is deliberately
 * not spelled out anywhere in the tree). The same
 * batch bumps the pin to the F-P-24-11 installer target: commit
 * 8de543c3 (XBOARD_NODE_TOKEN env channel, real-machine accepted in
 * fp24-acceptance-log.md) with install.sh SHA-256 b84a89f7..., read
 * back byte-identical from the renamed repository.
 */
return [
    'repository' => env('MACHINE_INSTALLER_REPOSITORY', 'ziruiya/snode'),
    'commit' => env('MACHINE_INSTALLER_COMMIT', '8de543c3a8c6cfa99306f832f28725bdaaea6498'),
    'sha256' => env('MACHINE_INSTALLER_SHA256', 'b84a89f703d17d76cd7a8d0c397af77ad82f2a1acabf3b90fd10695e2da63a82'),

    'url' => 'https://raw.githubusercontent.com/' . env('MACHINE_INSTALLER_REPOSITORY', 'ziruiya/snode')
        . '/' . env('MACHINE_INSTALLER_COMMIT', '8de543c3a8c6cfa99306f832f28725bdaaea6498') . '/install.sh',
];
