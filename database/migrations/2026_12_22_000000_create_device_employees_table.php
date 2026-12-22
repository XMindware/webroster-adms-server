<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The employees each terminal says it holds, taken from the USER records it
 * uploads. Separate from `agentes`, which is the roster WebRoster sends us:
 * comparing the two shows what is missing, duplicated or unknown on a device.
 *
 * @author XMindware
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_employees', function (Blueprint $table) {
            $table->id();
            $table->string('sn');
            // Exactly as sent: "0001" and "1" are two users on the terminal.
            $table->string('pin');
            $table->string('name')->nullable();
            $table->unsignedSmallInteger('privilege')->nullable();
            $table->timestamp('last_received_at')->nullable();
            $table->timestamps();

            $table->unique(['sn', 'pin'], 'device_employees_sn_pin_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_employees');
    }
};
