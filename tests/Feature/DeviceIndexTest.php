<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\Oficina;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeviceIndexTest extends TestCase
{
    use RefreshDatabase;

    private function oficina(int $idempresa, string $ubicacion): Oficina
    {
        return Oficina::create([
            'idempresa' => $idempresa, 'idoficina' => 20, 'ubicacion' => $ubicacion,
            'public_url' => 'https://station.test', 'token' => 'token', 'iatacode' => 'CUN',
        ]);
    }

    private function device(string $name, ?int $idempresa): void
    {
        Device::create(['serial_number' => "SN-$name", 'idempresa' => $idempresa, 'idoficina' => $idempresa ? 20 : null])
            ->forceFill(['name' => $name, 'online' => now()->subHour()])->save();
    }

    public function test_devices_are_grouped_by_office_and_numbered_in_order(): void
    {
        // Same idoficina in two empresas: these are different offices.
        $zeta = $this->oficina(1, 'Zeta');
        $alfa = $this->oficina(2, 'Alfa');
        $this->device('Orphan', null);
        $this->device('Door 10', 1);
        $this->device('Door 2', 1);
        $this->device('Lobby', 2);

        $response = $this->actingAs(User::factory()->create())->get(route('devices.index'))->assertOk();

        $groups = $response->viewData('groups');
        $this->assertSame([$alfa->id, $zeta->id, 0], $groups->keys()->all());
        $this->assertSame(
            ['Lobby', 'Door 2', 'Door 10', 'Orphan'],
            $groups->flatten(1)->pluck('name')->all()
        );

        preg_match_all('/<td class="text-end text-muted">(\d+)<\/td>/', $response->getContent(), $numbers);
        $this->assertSame(['1', '2', '3', '4'], $numbers[1]);
    }

    public function test_page_loads_without_devices(): void
    {
        $this->actingAs(User::factory()->create())->get(route('devices.index'))->assertOk();
    }
}
