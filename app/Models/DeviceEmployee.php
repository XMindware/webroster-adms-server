<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One employee as held by one terminal, from the USER records it uploads.
 *
 * @author XMindware
 */
class DeviceEmployee extends Model
{
    protected $table = 'device_employees';

    protected $fillable = ['sn', 'pin', 'name', 'privilege', 'last_received_at'];

    protected $casts = [
        'privilege' => 'integer',
        'last_received_at' => 'datetime',
    ];

    /** The employee id this PIN stands for: "0001" and "1" are both 1. */
    public function plainPin(): string
    {
        return ltrim($this->pin, '0');
    }

    /** A zero-padded PIN, left over from the duplicate-user bug. */
    public function isPadded(): bool
    {
        return preg_match('/^0+[1-9]\d*$/', $this->pin) === 1;
    }
}
