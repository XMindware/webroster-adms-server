<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Services\DedupePaddedPinsService;
use Illuminate\Console\Command;

/**
 * Remove zero-padded duplicate users ("0001") from terminals, keeping "1".
 *
 *   php artisan employees:dedupe-pins --device=4            # report only
 *   php artisan employees:dedupe-pins --device=4 --apply    # do the next step
 *
 * Run with --apply again once the terminal has polled: the first run sends what
 * the plain user is missing, a later one deletes the padded user.
 *
 * @author XMindware
 */
class DedupePaddedPins extends Command
{
    protected $signature = 'employees:dedupe-pins
        {--device= : Device id or serial number}
        {--all : Every device}
        {--pins= : Comma-separated employee ids to limit the run to, e.g. 1,5}
        {--apply : Queue the commands; without it nothing is changed}
        {--drop-faces : Also delete users whose face exists only under the padded PIN (they must enrol again)}
        {--include-unknown : Also delete users for whom the server has no enrolment on record}';

    protected $description = 'Remove zero-padded duplicate users (0001) from terminals, keeping the plain one (1).';

    public function handle(DedupePaddedPinsService $service): int
    {
        $device = $this->option('device');

        if (!$device && !$this->option('all')) {
            $this->error('Pass --device or --all.');

            return self::FAILURE;
        }

        $devices = $this->option('all')
            ? Device::all()
            : Device::where('serial_number', $device)->get();

        if ($devices->isEmpty() && ctype_digit((string) $device)) {
            $devices = Device::whereKey($device)->get();
        }

        if ($devices->isEmpty()) {
            $this->error('No devices matched.');

            return self::FAILURE;
        }

        $only = $this->option('pins')
            ? array_map(fn ($p) => ltrim(trim($p), '0'), explode(',', (string) $this->option('pins')))
            : null;

        $apply = (bool) $this->option('apply');
        $rows = [];

        foreach ($devices as $device) {
            $results = $service->forDevice(
                $device,
                $apply,
                $only,
                (bool) $this->option('drop-faces'),
                (bool) $this->option('include-unknown')
            );

            foreach ($results as $r) {
                $rows[] = [$device->serial_number, $r['pin'], $r['keep'], $r['action'], $r['detail']];
            }
        }

        if ($rows === []) {
            $this->info('No zero-padded users found.');

            return self::SUCCESS;
        }

        $this->table(['Terminal', 'Duplicate', 'Keep', 'Action', 'Detail'], $rows);

        if (!$apply) {
            $this->warn('Report only, nothing was changed. Add --apply to queue these steps.');
        } elseif (array_intersect(array_column($rows, 3), ['prepare', 'waiting', 'delete'])) {
            $this->info('Run this again after the terminals have polled, until every row says done or held.');
        }

        return self::SUCCESS;
    }
}
