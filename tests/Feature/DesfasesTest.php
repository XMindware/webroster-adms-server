<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Device;
use App\Models\Oficina;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DesfasesTest extends TestCase
{
    use RefreshDatabase;

    private function device(string $timezone): Device
    {
        Oficina::create([
            'idempresa' => 10, 'idoficina' => 1, 'ubicacion' => 'Office', 'public_url' => 'https://x.test',
            'token' => 't', 'iatacode' => 'AAA', 'timezone' => $timezone,
        ]);

        return Device::create(['serial_number' => 'SN-1', 'idempresa' => 10, 'idoficina' => 1, 'idreloj' => '1']);
    }

    /** A check-in received now, with the terminal clock $minutesOff from the office time. */
    private function checkIn(string $timezone, int $minutesOff = 0): void
    {
        $wallClock = now($timezone)->addMinutes($minutesOff)->format('Y-m-d H:i:s');
        $this->call('POST', '/iclock/cdata?SN=SN-1&table=ATTLOG', [], [], [], [], "7\t$wallClock\t0\t1")->assertOk();
        $this->assertSame(1, Attendance::count());
    }

    public static function timezones(): array
    {
        // Production stores plain offsets; names work too.
        return [['-5'], ['-6'], ['-7'], ['America/Mexico_City'], ['America/Cancun'], ['America/Mazatlan']];
    }

    #[DataProvider('timezones')]
    public function test_a_correct_clock_has_no_desfase(string $timezone): void
    {
        $this->travelTo(Carbon::parse('2026-12-30 12:00', 'America/Mexico_City'));
        $device = $this->device($timezone);
        $this->checkIn($timezone);

        $this->assertFalse($device->hayDesfasesHoy());
        $this->artisan('monitor:desfases')->expectsOutputToContain('No se encontraron desfases');

        $user = User::factory()->create();
        $rows = fn (array $query) => $this->actingAs($user)
            ->get(route('devices.attendance', $query))->assertOk()->viewData('attendances')->total();
        $this->assertSame(0, $rows(['desfasados' => 'on']));
        $this->assertSame(1, $rows(['oficina_id' => Oficina::first()->id, 'selectedDate' => '2026-12-30']));

        $monitor = $this->get(route('devices.monitor'))->assertOk()->viewData('devices')->first();
        $this->assertSame(now($timezone)->format('H:i'), $monitor->last_attendance_human);
    }

    #[DataProvider('timezones')]
    public function test_a_clock_one_hour_off_is_a_desfase(string $timezone): void
    {
        $this->travelTo(Carbon::parse('2026-12-30 12:00', 'America/Mexico_City'));
        $device = $this->device($timezone);
        $this->checkIn($timezone, 60);

        $this->assertTrue($device->hayDesfasesHoy());
        $this->artisan('monitor:desfases')->expectsOutputToContain('Se encontraron 1');
    }

    public function test_early_morning_check_ins_count_as_today(): void
    {
        $this->travelTo(Carbon::parse('2026-12-30 03:00', 'America/Cancun'));
        $device = $this->device('America/Cancun');
        $this->checkIn('America/Cancun', 60);

        $this->assertTrue($device->hayDesfasesHoy());
    }
}
