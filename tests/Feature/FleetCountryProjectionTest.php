<?php

namespace Tests\Feature;

use App\Filament\Resources\DrGatewayResource;
use App\Http\Controllers\FleetSbcController;
use App\Models\Dispatcher;
use App\Models\Domain;
use App\Models\DrGateway;
use App\Services\OpenSIPSMIService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FleetCountryProjectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        \Illuminate\Support\Facades\DB::purge('sqlite');
        Schema::dropIfExists('domain');
        Schema::dropIfExists('dispatcher');
        Schema::create('domain', function (Blueprint $table) {
            $table->increments('id');
            $table->string('domain')->unique();
            $table->integer('setid')->default(0);
            $table->string('attrs', 255)->nullable();
            $table->integer('accept_subdomain')->default(0);
        });
        Schema::create('dispatcher', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('setid');
            $table->string('destination');
            $table->string('attrs')->nullable();
        });
        Dispatcher::query()->create(['setid' => 1, 'destination' => 'sip:192.0.2.1:5060']);
        Dispatcher::query()->create(['setid' => 2, 'destination' => 'sip:192.0.2.2:5060']);
    }

    private function mi(): OpenSIPSMIService
    {
        $mi = $this->createMock(OpenSIPSMIService::class);
        $mi->method('domainReload')->willReturn(true);

        return $mi;
    }

    public function test_country_is_projected_and_preserved_by_moves(): void
    {
        $c = new FleetSbcController;
        $r = $c->registerDomain(new Request([
            'domain' => 'france01.example.com', 'setid' => 1,
            'tenant_shortuid' => 'france01', 'label' => 'France Office', 'serving_country' => 'FR',
        ]), $this->mi());
        $this->assertSame(200, $r->getStatusCode());
        $this->assertSame('FR', $r->getData(true)['serving_country']);

        $r = $c->repoint(new Request([
            'tenant_domain' => 'france01.example.com', 'dest_dispatcher_setid' => 2,
        ]), $this->mi());
        $this->assertSame(200, $r->getStatusCode());
        $this->assertSame('FR', $r->getData(true)['serving_country']);

        $c->rollbackRepoint(new Request([
            'tenant_domain' => 'france01.example.com', 'previous_setid' => 1,
        ]), $this->mi());
        $c->registerDomain(new Request([
            'domain' => 'france01.example.com', 'setid' => 1, 'label' => 'Renamed',
        ]), $this->mi());

        $row = $c->listDomains()->getData(true)['domains'][0];
        $this->assertSame('FR', $row['serving_country']);
        $this->assertSame('france01', $row['tenant_shortuid']);
        $this->assertSame('Renamed', $row['label']);

        $r = $c->repoint(new Request([
            'tenant_domain' => 'france01.example.com', 'dest_dispatcher_setid' => 2, 'serving_country' => 'DE',
        ]), $this->mi());
        $this->assertSame('DE', $r->getData(true)['serving_country']);
    }

    public function test_invalid_or_oversized_country_projection_does_not_change_domain(): void
    {
        $c = new FleetSbcController;
        Domain::query()->create([
            'domain' => 'legacy.example.com', 'setid' => 1, 'attrs' => 'fleet=domain;tenant=legacy01',
        ]);
        $before = Domain::query()->where('domain', 'legacy.example.com')->value('attrs');

        foreach (['fr;tenant=other', 'XX', ['FR']] as $bad) {
            $r = $c->registerDomain(new Request([
                'domain' => 'legacy.example.com', 'setid' => 2, 'serving_country' => $bad,
            ]), $this->mi());
            $this->assertSame(422, $r->getStatusCode());
        }
        $r = $c->registerDomain(new Request([
            'domain' => 'legacy.example.com', 'setid' => 2,
            'label' => str_repeat('a', 250), 'serving_country' => 'FR',
        ]), $this->mi());
        $this->assertSame(422, $r->getStatusCode());
        $this->assertSame($before, Domain::query()->where('domain', 'legacy.example.com')->value('attrs'));
        $this->assertSame(1, (int) Domain::query()->where('domain', 'legacy.example.com')->value('setid'));

        $r = $c->registerDomain(new Request(['domain' => 'legacy.example.com', 'setid' => 1]), $this->mi());
        $this->assertNull($r->getData(true)['serving_country']);
    }

    public function test_move_preflight_checks_country_carriers(): void
    {
        Schema::create('dr_gateways', function (Blueprint $table) {
            $table->increments('id');
            $table->string('gwid');
            $table->integer('state')->default(0);
            $table->string('attrs')->nullable();
        });
        Schema::create('dr_rules', function (Blueprint $table) {
            $table->increments('ruleid');
            $table->integer('groupid');
            $table->string('prefix')->nullable();
            $table->string('gwlist');
        });
        Domain::query()->create(['domain' => 'france01.example.com', 'setid' => 1]);
        DrGateway::query()->create(['gwid' => '1', 'state' => 0, 'attrs' => 'role=outbound;country=FR']);
        DrGateway::query()->create(['gwid' => '2', 'state' => 1, 'attrs' => 'role=outbound;country=DE']);
        \App\Models\DrRule::query()->create(['groupid' => 0, 'prefix' => '33', 'gwlist' => '1']);
        \App\Models\DrRule::query()->create(['groupid' => 0, 'prefix' => '49', 'gwlist' => '2']);

        $c = new FleetSbcController;
        $check = fn (array $extra) => $c->preflight(new Request(array_merge([
            'tenant_domain' => 'france01.example.com', 'dest_dispatcher_setid' => 2,
        ], $extra)))->getData(true);

        $this->assertTrue($check([])['ok']);
        $fr = $check(['serving_country' => 'FR', 'dial_code' => '33']);
        $this->assertTrue($fr['ok']);
        $this->assertSame('FR', $fr['serving_country']);
        $de = $check(['serving_country' => 'DE', 'dial_code' => '49']);
        $this->assertFalse($de['ok']);
        $this->assertSame(
            ['country_emergency_carrier', 'country_outbound_carrier'],
            array_column(array_filter($de['checks'], fn ($c) => ! $c['ok']), 'name')
        );
    }

    public function test_carrier_form_stores_country_and_emergency_priority(): void
    {
        $data = DrGatewayResource::applyCarrierFieldsToData([
            'peer_role' => 'outbound', 'carrier_label' => 'Simulated', 'number_dialect' => 'none',
            'attrs' => 'custom=keep', 'short_call_country' => 'FR', 'short_call_emergency' => 'yes',
        ]);
        $attrs = DrGateway::parseAttrs($data['attrs']);
        $this->assertSame('FR', $attrs['country']);
        $this->assertSame('yes', $attrs['emergency']);
        $this->assertSame('keep', $attrs['custom']);

        $preserved = DrGatewayResource::applyCarrierFieldsToData([
            'peer_role' => 'outbound', 'carrier_label' => 'Simulated', 'attrs' => $data['attrs'],
        ]);
        $this->assertSame('FR', DrGateway::parseAttrs($preserved['attrs'])['country']);

        $cleared = DrGatewayResource::applyCarrierFieldsToData([
            'peer_role' => 'outbound', 'carrier_label' => 'Simulated', 'attrs' => $data['attrs'],
            'short_call_country' => null, 'short_call_emergency' => 'default',
        ]);
        $attrs = DrGateway::parseAttrs($cleared['attrs']);
        $this->assertArrayNotHasKey('country', $attrs);
        $this->assertArrayNotHasKey('emergency', $attrs);
    }
}
