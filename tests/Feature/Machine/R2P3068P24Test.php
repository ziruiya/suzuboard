<?php

namespace Tests\Feature\Machine;

use App\Http\Controllers\V2\Admin\Server\MachineController;
use App\Models\ServerMachine;
use App\Services\Machine\MachineNodeProvisioner;
use Illuminate\Http\Request;

/**
 * R2-P3-068 (P-24 singles) — F-P-24-11 subset, landed by the
 * fp24-env-closeout batch on top of the DB-13-X rename branch.
 *
 * Only the two F-P-24-11 token-channel tests are carried over from
 * the candidate file (977aeef + 702aa85): the remaining P-24 tests
 * depend on production changes that have not landed on main
 * (F-P-24-10/12/13/15/16/17/18 surfaces) and must not be ported
 * piecemeal.
 */
class R2P3068P24Test extends MachineTestCase
{
    // ---------- F-P-24-11: token via environment, not argv ----------
    public function test_install_command_passes_token_via_environment_not_argv(): void
    {
        $machine = new ServerMachine();
        $machine->id = 7;
        $machine->token = 'machine-token-xyz';
        $command = MachineNodeProvisioner::installCommand($machine, 'https://panel.example.com');
        $this->assertStringContainsString('XBOARD_NODE_TOKEN=\'machine-token-xyz\'', $command);
        $this->assertStringNotContainsString('--token', $command);
        $this->assertStringContainsString(MachineNodeProvisioner::INSTALLER_SHA256, $command);
        $this->assertStringContainsString('sha256sum --check', $command);
    }

    // ---------- F-P-24-11 (wave7 follow-up): Controller duplicate builder uses the env channel ----------
    public function test_controller_install_command_passes_token_via_environment_not_argv(): void
    {
        $machine = new ServerMachine();
        $machine->id = 9;
        $machine->token = 'machine-token-ctrl';
        $controller = new MachineController();
        $method = new \ReflectionMethod($controller, 'buildInstallCommand');
        $method->setAccessible(true);
        $command = $method->invoke($controller, Request::create('https://panel.example.com'), $machine);
        $this->assertStringStartsWith('sudo env XBOARD_NODE_TOKEN=\'machine-token-ctrl\'', $command);
        $this->assertStringNotContainsString('--token', $command);
        $this->assertStringContainsString('sha256sum --check', $command);
    }
}
