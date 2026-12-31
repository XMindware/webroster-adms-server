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

    public function test_monitor_shows_status_counts_and_the_same_numbers(): void
    {
        $this->oficina(1, 'Zeta');
        foreach (['A' => 1, 'B' => 10, 'C' => 60] as $name => $minutes) {
            $this->device($name, 1);
            Device::where('name', $name)->update(['online' => now()->subMinutes($minutes)]);
        }
        $this->device('Never', null);
        Device::where('name', 'Never')->update(['online' => null]);

        $response = $this->actingAs(User::factory()->create())->get(route('devices.monitor'))->assertOk();

        $this->assertEquals(
            ['online' => 1, 'warning' => 1, 'offline' => 1, 'unknown' => 1],
            $response->viewData('statuses')->all()
        );
        preg_match_all('/monitor-number">(\d+)</', $response->getContent(), $numbers);
        $this->assertSame(['1', '2', '3', '4'], $numbers[1]);
    }
}
