<?php

namespace Tests\Feature;

use App\Models\Agente;
use App\Models\Command;
use App\Models\Device;
use App\Models\DeviceEmployee;
use App\Models\FaceTemplate;
use App\Models\FingerprintTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DedupePaddedPinsTest extends TestCase
{
    use RefreshDatabase;

    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();
        $this->device = Device::create(['serial_number' => 'SN-1', 'idempresa' => 10, 'idoficina' => 20]);
    }

    private function agente(int $id = 1): Agente
    {
        return Agente::create([
            'idempresa' => 10, 'idoficina' => 20, 'idagente' => $id,
            'shortname' => 'a', 'fullname' => 'Agent',
        ]);
    }

    private function sent(string $pin, array $extra = ['executed_at' => '2026-12-01', 'completed_at' => '2026-12-01']): void
    {
        $id = Command::count() + 1;
        $this->device->commands()->create([
            'command' => $id, 'data' => "C:$id:DATA UPDATE USERINFO PIN=$pin\tName=Agent",
        ] + $extra);
    }

    private function finger(string $pin, int $fid = 0): void
    {
        FingerprintTemplate::create([
            'sn' => 'SN-1', 'pin' => $pin, 'fid' => $fid, 'size' => 4, 'valid' => 1,
            'template' => "T$fid==", 'template_hash' => sha1("$fid"),
            'idempresa' => 10, 'idoficina' => 20, 'captured_at' => '2026-12-01',
        ]);
    }

    private function face(string $pin): void
    {
        FaceTemplate::create([
            'sn' => 'SN-1', 'pin' => $pin, 'fid' => 0, 'valid' => 1,
            'template' => 'QQ==', 'template_hash' => sha1('f'), 'captured_at' => '2026-12-01',
        ]);
    }

    private function dedupe(string $options = '--apply'): void
    {
        $this->artisan("employees:dedupe-pins --device=SN-1 $options")->assertExitCode(0);
    }

    /** @return array<int, string> commands not yet sent, without the C:id: prefix */
    private function pending(): array
    {
        return $this->device->commands()->pending()->orderBy('id')->pluck('data')
            ->map(fn ($d) => preg_replace('/^C:\d+:/', '', $d))->all();
    }

    /** Terminal polls, then answers every command it was given. */
    private function terminalRuns(int $return = 0): void
    {
        $ids = $this->device->commands()->pending()->pluck('command');
        $this->device->commands()->pending()->update(['executed_at' => now()]);
        $body = $ids->map(fn ($id) => "ID=$id&Return=$return&CMD=DATA")->implode("\n");
        $this->call('POST', '/iclock/devicecmd?SN=SN-1', [], [], [], [], $body)->assertOk();
    }

    public function test_it_changes_nothing_without_apply(): void
    {
        $this->agente();
        $this->sent('0001');
        $this->sent('1');
        $this->finger('1');

        $this->dedupe('');

        $this->assertSame([], $this->pending());
    }

    public function test_it_deletes_only_the_padded_user_once_the_plain_one_is_confirmed(): void
    {
        $this->agente();
        $this->sent('0001');
        $this->sent('1');
        $this->finger('1');

        $this->dedupe();
        $this->assertSame(['DATA DELETE USERINFO PIN=0001'], $this->pending());

        $this->dedupe();
        $this->assertCount(1, $this->pending(), 'a queued delete is not queued twice');

        $this->terminalRuns();
        $this->dedupe();
        $this->assertSame([], $this->pending());
    }

    public function test_it_copies_padded_only_fingers_before_deleting(): void
    {
        $this->agente();
        $this->sent('0001');
        $this->finger('0001', 3);

        $this->dedupe();
        $pending = $this->pending();
        $this->assertCount(2, $pending);
        $this->assertStringStartsWith("DATA UPDATE USERINFO PIN=1\t", $pending[0]);
        $this->assertSame("DATA UPDATE FINGERTMP PIN=1\tFID=3\tSize=4\tValid=1\tTMP=T3==", $pending[1]);

        // Unconfirmed: must not delete.
        $this->dedupe();
        $this->assertCount(2, $this->pending());

        $this->terminalRuns();
        $this->dedupe();
        $this->assertSame(['DATA DELETE USERINFO PIN=0001'], $this->pending());

        $this->terminalRuns();
        $this->dedupe();
        $this->assertSame([], $this->pending());
        $this->assertSame(['1'], FingerprintTemplate::pluck('pin')->map(fn ($p) => (string) $p)->all());
    }

    private function received(string $pin): void
    {
        DeviceEmployee::create(['sn' => 'SN-1', 'pin' => $pin, 'last_received_at' => '2026-12-20']);
    }

    public function test_it_resends_the_plain_user_when_the_terminal_lists_only_the_padded_one(): void
    {
        $this->agente();
        $this->sent('1'); // confirmed, but before the terminal listed its users
        $this->finger('1');
        $this->finger('0001');
        $this->received('0001');

        $this->dedupe();
        $pending = $this->pending();
        $this->assertCount(2, $pending);
        $this->assertStringStartsWith("DATA UPDATE USERINFO PIN=1\t", $pending[0]);
        $this->assertStringStartsWith("DATA UPDATE FINGERTMP PIN=1\t", $pending[1]);

        $this->terminalRuns();
        $this->dedupe();
        $this->assertSame(['DATA DELETE USERINFO PIN=0001'], $this->pending());

        $this->terminalRuns();
        $this->assertDatabaseMissing('device_employees', ['pin' => '0001']);
        $this->dedupe();
        $this->assertSame([], $this->pending());
    }

    public function test_received_users_without_enrolment_are_held_unless_included(): void
    {
        $this->agente();
        $this->received('0001');

        $this->dedupe();
        $this->assertSame([], $this->pending());

        $this->dedupe('--apply --include-unknown');
        $this->assertCount(1, $this->pending());
        $this->assertStringStartsWith("DATA UPDATE USERINFO PIN=1\t", $this->pending()[0]);

        $this->terminalRuns();
        $this->dedupe('--apply --include-unknown');
        $this->assertSame(['DATA DELETE USERINFO PIN=0001'], $this->pending());
    }

    public function test_it_never_deletes_when_the_terminal_refuses_the_copy(): void
    {
        $this->agente();
        $this->sent('0001');
        $this->sent('1');
        $this->finger('0001');

        $this->dedupe();
        $this->terminalRuns(-1);
        $this->dedupe();

        $this->assertStringNotContainsString('DELETE', implode("\n", $this->pending()));
    }

    public function test_it_holds_padded_only_faces_unless_told_to_drop_them(): void
    {
        $this->agente();
        $this->sent('0001');
        $this->sent('1');
        $this->face('0001');

        $this->dedupe();
        $this->assertSame([], $this->pending());

        $this->dedupe('--apply --drop-faces');
        $this->assertSame(['DATA DELETE USERINFO PIN=0001'], $this->pending());
    }

    public function test_it_holds_users_without_any_known_enrolment_or_employee(): void
    {
        $this->agente();
        $this->sent('0001');
        $this->sent('1');
        $this->finger('0077'); // nobody in agentes

        $this->dedupe();
        $this->assertSame([], $this->pending());

        $this->dedupe('--apply --include-unknown');
        $this->assertSame(['DATA DELETE USERINFO PIN=0001'], $this->pending());
    }

    public function test_it_deletes_padded_users_of_removed_employees(): void
    {
        $this->agente()->delete();
        $this->sent('0001');
        $this->finger('0001');

        $this->dedupe();
        $this->assertSame(['DATA DELETE USERINFO PIN=0001'], $this->pending());
    }

    public function test_it_cancels_unsent_padded_uploads(): void
    {
        $this->agente();
        $this->sent('1');
        $this->finger('1');
        $this->sent('0001', []);

        $this->dedupe();

        $this->assertSame(['DATA DELETE USERINFO PIN=0001'], $this->pending());
    }

    public function test_pins_option_limits_the_run(): void
    {
        foreach ([1, 5] as $id) {
            $this->agente($id);
            $this->sent("000$id");
            $this->sent("$id");
            $this->finger("$id");
        }

        $this->dedupe('--apply --pins=5');

        $this->assertSame(['DATA DELETE USERINFO PIN=0005'], $this->pending());
    }

    public function test_fingerprint_push_skips_padded_pins(): void
    {
        $this->finger('0001');

        $this->assertSame(0, $this->device->pushFingerprints()['commands']);
    }
}
