<?php

namespace Tests\Feature;

use App\Models\Agente;
use App\Models\Device;
use App\Models\DeviceEmployee;
use App\Models\Oficina;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReceivedEmployeesTest extends TestCase
{
    use RefreshDatabase;

    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();
        $this->device = Device::create([
            'serial_number' => 'SN-1', 'idempresa' => 10, 'idoficina' => 20,
        ]);
        $this->device->forceFill(['name' => 'Front door'])->save();
    }

    private function upload(string $body): void
    {
        $this->call('POST', '/iclock/cdata?SN=SN-1&table=OPERLOG', [], [], [], [], $body)->assertOk();
    }

    private function agente(int $id, string $name): void
    {
        Agente::create([
            'idempresa' => 10, 'idoficina' => 20, 'idagente' => $id, 'shortname' => 'a', 'fullname' => $name,
        ]);
    }

    public function test_it_keeps_one_row_per_pin_and_updates_it(): void
    {
        $this->upload("USER PIN=0001\tName=Ana\tPri=0\tPasswd=9876\r\nUSER PIN=1\tName=Ana\tPri=14");
        $this->upload("USER PIN=1\tName=Ana Lopez\tPri=0");

        $this->assertSame(2, DeviceEmployee::count());
        $this->assertDatabaseHas('device_employees', ['sn' => 'SN-1', 'pin' => '1', 'name' => 'Ana Lopez', 'privilege' => 0]);
        $this->assertStringNotContainsString('9876', DeviceEmployee::all()->toJson());
    }

    public function test_a_name_with_broken_encoding_is_still_stored(): void
    {
        $this->upload("USER PIN=1\tName=Mu\xF1oz\tPri=0");

        $this->assertDatabaseHas('device_employees', ['pin' => '1']);
    }

    public function test_a_confirmed_delete_removes_only_that_pin(): void
    {
        $this->upload("USER PIN=0001\tName=Ana\tPri=0\r\nUSER PIN=1\tName=Ana\tPri=0");
        $this->device->commands()->create(['command' => 7, 'data' => 'C:7:DATA DELETE USERINFO PIN=0001', 'executed_at' => now()]);

        $this->call('POST', '/iclock/devicecmd?SN=SN-1', [], [], [], [], 'ID=7&Return=-1&CMD=DATA');
        $this->assertSame(2, DeviceEmployee::count());

        $this->call('POST', '/iclock/devicecmd?SN=SN-1', [], [], [], [], 'ID=7&Return=0&CMD=DATA');
        $this->assertSame(['1'], DeviceEmployee::pluck('pin')->all());
    }

    public function test_page_compares_received_employees_with_the_roster(): void
    {
        $this->agente(1, 'Ana Lopez');
        $this->agente(2, 'Beto Missing');
        $this->upload("USER PIN=0001\tName=Ana\tPri=0\r\nUSER PIN=1\tName=Ana\tPri=0\r\nUSER PIN=99\tName=Stranger\tPri=0");
        Oficina::create([
            'idempresa' => 10, 'idoficina' => 20, 'ubicacion' => 'Station 20',
            'public_url' => 'https://station.test', 'token' => 'token', 'iatacode' => 'CUN',
        ]);
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('devices.receivedEmployees'))
            ->assertOk()->assertSee('Front door')->assertSee('Station 20');

        $page = $this->actingAs($user)->get(route('devices.receivedEmployees', ['device_id' => $this->device->id]))
            ->assertOk()->assertSee('Beto Missing')->assertSee('Stranger');

        $this->assertSame(
            ['0001' => 'padded', 'n1' => 'ok', 'n99' => 'unknown'],
            $page->viewData('employees')->mapWithKeys(
                fn ($e) => [$e->pin[0] === '0' ? $e->pin : 'n' . $e->pin => $e->status]
            )->all()
        );
        $this->assertSame([2], $page->viewData('missing')->pluck('idagente')->all());
    }

    public function test_page_requires_login(): void
    {
        $this->get(route('devices.receivedEmployees'))->assertRedirect(route('login'));
    }
}
