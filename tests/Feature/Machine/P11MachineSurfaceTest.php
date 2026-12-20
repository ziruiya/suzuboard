<?php

namespace Tests\Feature\Machine;

use App\Models\ServerMachine;
use App\Services\Machine\MachineNodeProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * FIX-P11 (F-P-24-6): the provisioner install command pins an
 * immutable installer commit and verifies its SHA-256 before running
 * it, instead of piping a mutable release tag into bash.
 */
class P11MachineSurfaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_install_command_is_pinned_and_checksum_verified(): void
    {
        $machine = new ServerMachine();
        $machine->id = 7;
        $machine->token = 'machine-token-xyz';

        $command = MachineNodeProvisioner::installCommand($machine, 'https://panel.example.com');

        $this->assertStringContainsString('ziruiya/xboard-node/' . MachineNodeProvisioner::INSTALLER_COMMIT . '/install.sh', $command);
        $this->assertStringContainsString(MachineNodeProvisioner::INSTALLER_SHA256, $command);
        $this->assertStringContainsString('sha256sum --check', $command);
        $this->assertStringNotContainsString('v1.13/install.sh', $command);
        $this->assertStringNotContainsString('| sudo bash', $command);
    }

    public function test_get_token_endpoint_is_audited(): void
    {
        // FIX-P11 (F-P-07-7): token retrieval writes an audit log line.
        $source = file_get_contents(app_path('Http/Controllers/V2/Admin/Server/MachineController.php'));
        $this->assertStringContainsString("Log::info('machine.token.retrieved'", $source);
        $this->assertStringNotContainsString('仅展示一次', $source);
    }
}
