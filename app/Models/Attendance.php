<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use App\Models\Device;
use App\Models\Oficina;
use App\Models\Agente;

class Attendance extends Model
{
    use HasFactory;

    protected $table = 'attendances';

    protected $fillable = [
        'employee_id',
        'timestamp',
        'sn',
        'idempresa',
        'idreloj',
        'idoficina',
        'status1',
        'status2',
        'status3',
        'status4',
        'status5',
        'response_uniqueid',
    ];

    protected $casts = [
        'timestamp' => 'datetime',
        'status1' => 'boolean',
        'status2' => 'boolean',
        'status3' => 'boolean',
        'status4' => 'boolean',
        'status5' => 'boolean',
    ];

    // relation between attendance and device by the sn
    public function device()
    {
        return $this->belongsTo(Device::class, 'sn', 'serial_number');
    }

    public function office()
    {
        return $this->belongsTo(Oficina::class, 'idoficina', 'idoficina');
    }  

    /**
     * The moment of the check-in. `timestamp` holds the terminal's wall clock
     * with no timezone, and the datetime cast labels it with the app timezone,
     * so the office's own timezone has to be put back, not converted to.
     */
    public function checkedAt(?string $timezone = null): ?Carbon
    {
        $timezone = $timezone ?: ($this->device?->oficina?->timezone ?: config('app.timezone'));

        return $this->timestamp?->copy()->shiftTimezone($timezone);
    }

    /**
     * Minutes between the check-in and the given moment (by default, when this
     * server received it).
     */
    public function desfaseMinutes(?string $timezone = null, ?Carbon $receivedAt = null): int
    {
        $checkedAt = $this->checkedAt($timezone);
        $receivedAt ??= $this->created_at;

        return $checkedAt && $receivedAt ? (int) abs($receivedAt->diffInMinutes($checkedAt)) : 0;
    }

    public function getEmployee()
    {
        return Agente::where('idagente', $this->employee_id)->first();
    }
}