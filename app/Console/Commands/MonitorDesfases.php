<?php

namespace App\Console\Commands;

use App\Models\Attendance;
use App\Models\Device;
use Illuminate\Console\Command;
use Carbon\Carbon;

class MonitorDesfases extends Command
{
    protected $signature = 'monitor:desfases {--threshold=5 : Threshold in minutes for detecting desfases}';
    protected $description = 'Monitor attendance records for time desfases between timestamp and created_at';

    public function handle()
    {
        $threshold = (int) $this->option('threshold');
        $this->info("Iniciando monitoreo de desfases con umbral de {$threshold} minutos...");

        $desfasesEncontrados = $this->detectarDesfases($threshold);
        
        if ($desfasesEncontrados->count() > 0) {
            $this->warn("Se encontraron {$desfasesEncontrados->count()} checadas con desfase:");
            
            foreach ($desfasesEncontrados as $attendance) {
                $diffMinutes = $attendance->desfaseMinutes();
                $device = $attendance->device;
                $oficina = $device ? $device->oficina : null;
                
                $this->line("ID: {$attendance->id} | Empleado: {$attendance->employee_id} | Dispositivo: {$attendance->sn}");
                $this->line("Timestamp: {$attendance->timestamp} | Created: {$attendance->created_at}");
                $this->line("Diferencia: {$diffMinutes} minutos | Oficina: " . ($oficina ? $oficina->ubicacion : 'N/A'));
                $this->line("---");
                
                // Información del desfase encontrado (sin logging para evitar problemas de permisos)
                $this->warn("DESFASE DETECTADO:");
                $this->warn("  - ID Checada: {$attendance->id}");
                $this->warn("  - Empleado: {$attendance->employee_id}");
                $this->warn("  - Dispositivo: {$attendance->sn}");
                $this->warn("  - Oficina: " . ($oficina ? $oficina->ubicacion : 'N/A'));
                $this->warn("  - Diferencia: {$diffMinutes} minutos");
            }
            
            $this->error("Se detectaron desfases en las checadas. Revisar la salida anterior para más detalles.");
        } else {
            $this->info("No se encontraron desfases en las checadas recientes.");
        }
        
        return Command::SUCCESS;
    }

    protected function detectarDesfases($threshold)
    {
        // Buscar checadas de las últimas 24 horas para detectar desfases
        $fechaInicio = Carbon::now()->subDay();
        
        // Not device.oficina: Device::oficina() comes back empty when eager loaded.
        return Attendance::with('device')
            ->where('created_at', '>=', $fechaInicio)
            ->get()
            ->filter(fn (Attendance $a) => $a->desfaseMinutes() > $threshold);
    }
}
