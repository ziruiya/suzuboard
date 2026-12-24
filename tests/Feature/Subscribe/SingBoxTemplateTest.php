<?php

namespace Tests\Feature\Subscribe;

use App\Models\Server;
use App\Models\SubscribeTemplate;
use App\Protocols\SingBox;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Relay\RelayTestCase;

class SingBoxTemplateTest extends RelayTestCase
{
    private string $url;
    private string $key = 'subscribe_template_singbox';
    private string $custom = '{"outbounds":[{"type":"selector","tag":"Choice","outbounds":["direct"]},{"type":"direct","tag":"direct"}],"route":{"rules":[]}}';

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        Sanctum::actingAs($this->makeUser(['is_admin' => 1]));
        $this->url = dirname(route('suzu.enterprise.purposes', absolute: false), 3) . '/config/save';
    }

    public function test_admin_can_save_custom_template(): void
    {
        $this->postJson($this->url, [$this->key => $this->custom])->assertOk();
        $this->assertSame($this->custom, SubscribeTemplate::getContent('singbox'));
        $this->assertSame($this->custom, $this->generate());
    }

    public function test_admin_rejects_invalid_templates_and_keeps_stored_one(): void
    {
        $this->postJson($this->url, [$this->key => $this->custom])->assertOk();

        foreach (['{', '[]', '{"outbounds":{}}', '{"outbounds":[],"route":[]}', '{"outbounds":[],"route":{"rules":{}}}',
            '{"outbounds":[{"type":"selector","outbounds":"direct"}]}'] as $invalid) {
            $this->postJson($this->url, [$this->key => $invalid])->assertUnprocessable()->assertJsonValidationErrors($this->key);
            $this->assertSame($this->custom, SubscribeTemplate::getContent('singbox'));
        }
    }

    public function test_clearing_template_restores_default_generation(): void
    {
        $this->postJson($this->url, [$this->key => $this->custom])->assertOk();
        $this->postJson($this->url, [$this->key => null])->assertOk();
        $this->assertNull(SubscribeTemplate::getContent('singbox'));
        $default = $this->generate();
        $generated = json_decode($default, true);
        $template = json_decode(file_get_contents(resource_path('rules/default.sing-box.json')), true);
        // DB-06: the one transformation generation applies (strip the
        // local DNS server's detour, sing-box >= 1.12) is asserted with
        // literal expected entries, not by re-applying the same rule to
        // the template in the test. All other sections must pass through
        // from the template file verbatim (data passthrough).
        $this->assertSame([
            ['type' => 'https', 'server' => '1.1.1.1', 'detour' => '节点选择', 'tag' => 'remote'],
            ['type' => 'https', 'server' => '223.5.5.5', 'tag' => 'local'],
        ], $generated['dns']['servers']);
        $this->assertSame($template['dns']['rules'], $generated['dns']['rules']);
        $this->assertSame($template['dns']['strategy'], $generated['dns']['strategy']);
        foreach (['experimental', 'inbounds', 'outbounds', 'route'] as $section) {
            $this->assertSame($template[$section], $generated[$section], "section {$section} passthrough");
        }
    }

    public function test_invalid_stored_template_falls_back_to_default_with_warning(): void
    {
        $default = $this->generate();

        Log::spy();
        SubscribeTemplate::setContent('singbox', '{"outbounds":{}}');
        $this->assertSame($default, $this->generate());
        Log::shouldHaveReceived('warning')->with('Invalid subscription template; using built-in default', [
            'template' => 'singbox', 'reason' => 'outbounds must be an array',
        ]);
    }

    public function test_urltest_template_generates_node_outbounds(): void
    {
        $this->postJson($this->url, [$this->key => '{"outbounds":[{"type":"urltest","tag":"Auto"}]}'])->assertOk();
        $generated = json_decode($this->generate([[
            'name' => 'Node',
            'type' => Server::TYPE_TROJAN,
            'host' => 'node.example.test',
            'port' => 443,
            'protocol_settings' => [],
        ]]), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['Node'], $generated['outbounds'][0]['outbounds']);
    }

    private function generate(array $servers = []): string
    {
        $user = ['uuid' => 'test-uuid', 'u' => 0, 'd' => 0, 'transfer_enable' => 0, 'expired_at' => null];

        return (new SingBox($user, $servers))->handle()->getContent();
    }
}
