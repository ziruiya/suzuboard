<?php

namespace Tests\Feature\Audit;

use App\Http\Requests\Admin\ServerSave;
use App\Http\Requests\Admin\UserGenerate;
use App\Http\Requests\Staff\UserUpdate as StaffUserUpdate;
use App\Models\LogEntry;
use App\Support\AdminSecurePath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class R2P2050P11FixTest extends TestCase
{
    use RefreshDatabase;

    private string $counterPath;

    protected function tearDown(): void
    {
        if (isset($this->counterPath)) {
            File::deleteDirectory($this->counterPath);
        }
        parent::tearDown();
    }

    private function validateWith(object $request, array $data): \Illuminate\Validation\Validator
    {
        $request->merge($data);
        return Validator::make($data, $request->rules());
    }

    public function test_server_save_port_and_host_rules(): void
    {
        $base = [
            'type' => 'shadowsocks', 'name' => 'n1', 'host' => 'node.example.test',
            'port' => 443, 'server_port' => 8443, 'rate' => 1,
            'protocol_settings' => ['cipher' => 'aes-128-gcm', 'obfs' => null, 'obfs_settings' => null],
        ];
        $v = $this->validateWith(new ServerSave(), $base);
        $this->assertFalse($v->errors()->has('host'), json_encode($v->errors()->toArray()));
        $this->assertFalse($v->errors()->has('port'));
        $this->assertFalse($v->errors()->has('server_port'));

        foreach (['not-a-port', 0, 65536, -1, 1.5] as $bad) {
            $v = $this->validateWith(new ServerSave(), [...$base, 'port' => $bad]);
            $this->assertTrue($v->errors()->has('port'), "port={$bad} must be rejected");
            $v = $this->validateWith(new ServerSave(), [...$base, 'server_port' => $bad]);
            $this->assertTrue($v->errors()->has('server_port'), "server_port={$bad} must be rejected");
        }
        $v = $this->validateWith(new ServerSave(), [...$base, 'host' => ['array-host']]);
        $this->assertTrue($v->errors()->has('host'), 'array host must be rejected');
        // Numeric-string ports from form posts remain acceptable (integer rule).
        $v = $this->validateWith(new ServerSave(), [...$base, 'port' => '443']);
        $this->assertFalse($v->errors()->has('port'));
    }

    public function test_user_generate_password_min_8(): void
    {
        $base = ['email_suffix' => 'example.test'];
        $v = $this->validateWith(new UserGenerate(), [...$base, 'password' => '1234567']);
        $this->assertTrue($v->errors()->has('password'));
        $v = $this->validateWith(new UserGenerate(), [...$base, 'password' => '12345678']);
        $this->assertFalse($v->errors()->has('password'));
        $v = $this->validateWith(new UserGenerate(), [...$base, 'password' => null]);
        $this->assertFalse($v->errors()->has('password'));
        $v = $this->validateWith(new UserGenerate(), [...$base, 'password' => 12345678]);
        $this->assertTrue($v->errors()->has('password'), 'non-string password must be rejected');
    }

    public function test_staff_user_update_password_min_8(): void
    {
        $base = ['email' => 'a@example.test', 'banned' => 0];
        $v = $this->validateWith(new StaffUserUpdate(), [...$base, 'password' => 'short']);
        $this->assertTrue($v->errors()->has('password'));
        $v = $this->validateWith(new StaffUserUpdate(), [...$base, 'password' => 'long-enough']);
        $this->assertFalse($v->errors()->has('password'));
        $v = $this->validateWith(new StaffUserUpdate(), [...$base, 'password' => null]);
        $this->assertFalse($v->errors()->has('password'));
    }

    public function test_admin_fallback_is_128_bit_hmac_not_crc32b(): void
    {
        $fallback = AdminSecurePath::fallback();
        $this->assertSame(32, strlen($fallback));
        $this->assertNotSame(hash('crc32b', config('app.key')), $fallback);
        $this->assertSame($fallback, AdminSecurePath::fallback(), 'fallback must be deterministic');
        // The admin API group is really registered under the new fallback:
        // unauthenticated requests reach the admin middleware (not 404),
        // while the old crc32b prefix no longer resolves.
        $this->getJson('/api/v2/' . $fallback . '/config/fetch')->assertStatus(403);
        $this->getJson('/api/v2/' . hash('crc32b', config('app.key')) . '/config/fetch')->assertNotFound();
    }

    public function test_log0_ingest_route_declares_probe_auth_and_still_works(): void
    {
        $route = collect(Route::getRoutes()->getRoutes())->first(
            fn ($r) => $r->uri() === 'api/v2/diagnostics/log0/ingest'
        );
        $this->assertNotNull($route);
        $this->assertContains('log0.probe', $route->gatherMiddleware());

        LogEntry::query()->create(['provider' => 'fixture', 'entry_key' => 'fixture-entry', 'kind' => 'direct']);
        $this->counterPath = sys_get_temp_dir() . '/log0-r2p2050-' . bin2hex(random_bytes(8));
        config(['log0.probe_keys.cn-shanghai' => 'log0-fixture-secret', 'log0.counter_path' => $this->counterPath]);

        $url = '/api/v2/diagnostics/log0/ingest';
        $this->postJson($url, ['dropped_total' => 0])->assertUnauthorized();
        $this->postJson($url, ['dropped_total' => 0], [
            'Authorization' => 'Bearer wrong-key', 'X-Log0-Probe' => 'cn-shanghai',
        ])->assertUnauthorized();
        $this->postJson($url, ['dropped_total' => 0], [
            'Authorization' => 'Bearer log0-fixture-secret', 'X-Log0-Probe' => 'unknown-point',
        ])->assertUnauthorized();
        $this->postJson($url, ['dropped_total' => 0], [
            'Authorization' => 'Bearer log0-fixture-secret', 'X-Log0-Probe' => 'cn-shanghai',
        ])->assertOk()->assertExactJson(['ack' => true]);
    }
}
