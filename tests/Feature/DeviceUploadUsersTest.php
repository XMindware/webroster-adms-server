<?php

namespace Tests\Feature;

use App\Models\Agente;
use App\Models\Device;
use App\Models\FingerprintTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeviceUploadUsersTest extends TestCase
{
    use RefreshDatabase;

    private function agente(int $id, bool $admin = false): Agente
    {
        $agente = Agente::create([
            'idempresa' => 10, 'idoficina' => 1, 'idagente' => $id,
            'shortname' => "A$id", 'fullname' => "Agent $id",
        ]);
        $agente->forceFill(['is_device_admin' => $admin])->save();

        return $agente;
    }

    private function device(string $sn): Device
    {
        return Device::create(['serial_number' => $sn, 'idempresa' => 10, 'idoficina' => 1]);
    }

    private function template(string $sn, string $pin): void
    {
        FingerprintTemplate::create([
            'sn' => $sn, 'pin' => $pin, 'fid' => 0, 'size' => 12, 'valid' => 1,
            'template' => "TMP$pin", 'template_hash' => sha1("TMP$pin"),
            'idempresa' => '10', 'idoficina' => '1', 'source' => 'push', 'captured_at' => now(),
        ]);
    }

    private function upload(Device $device)
    {
        return $this->actingAs(User::factory()->create())
            ->get(route('devices.populate', ['id' => $device->id]))
            ->assertRedirect(route('devices.index'));
    }

    public function test_upload_sends_users_admins_and_then_fingerprints(): void
    {
        $this->agente(1, true);
        $this->agente(2);
        $this->template('SN-OTHER', '1');
        $this->template('SN-OTHER', '2');
        $device = $this->device('SN-A');

        $this->upload($device)->assertSessionHas('success');

        $data = $device->pendingCommands()->pluck('data');
        $this->assertCount(4, $data);
        $this->assertMatchesRegularExpression("/USERINFO PIN=1\t.*\tPri=14\t/", $data[0]);
        $this->assertMatchesRegularExpression("/USERINFO PIN=2\t.*\tPri=0\t/", $data[1]);
        // Both fingerprints follow the users; their own order does not matter.
        $prints = $data->slice(2)->implode("\n");
        $this->assertStringContainsString("FINGERTMP PIN=1\t", $prints);
        $this->assertStringContainsString("FINGERTMP PIN=2\t", $prints);
    }

    public function test_upload_resends_fingerprints_recorded_on_the_device(): void
    {
        $this->agente(1);
        $device = $this->device('SN-A');
        $this->template('SN-A', '1');

        $this->assertSame(['users' => 1, 'admins' => 0, 'fingerprints' => 1], $device->uploadUsers());
    }

    public function test_upload_leaves_out_fingerprints_of_removed_employees(): void
    {
        $this->agente(1);
        $this->agente(2)->delete();
        $this->template('SN-OTHER', '2');

        $this->assertSame(['users' => 1, 'admins' => 0, 'fingerprints' => 0], $this->device('SN-A')->uploadUsers());
    }

    public function test_upload_reports_an_office_without_employees(): void
    {
        $device = $this->device('SN-A');

        $this->upload($device)->assertSessionHas('error');
        $this->assertSame(0, $device->commands()->count());
    }
}
