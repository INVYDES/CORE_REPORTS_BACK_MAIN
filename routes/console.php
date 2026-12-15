<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::job(new \App\Jobs\MarcarServiciosVencidos)->dailyAt('00:30');
Schedule::job(new \App\Jobs\EnviarRecordatoriosLicencia)->dailyAt('00:45');
Schedule::job(new \App\Jobs\CheckLicenciasVencidas)->dailyAt('01:00');
Schedule::job(new \App\Jobs\EnviarNotificacionesPendientes)->everyFiveMinutes()->withoutOverlapping();

Schedule::call(function (): void {
    $file = base_path('ia_module/procesar_cola.php');
    if (! is_file($file)) {
        return;
    }
    require_once $file;
    if (function_exists('ia_procesar_lote')) {
        $pdo = \Illuminate\Support\Facades\DB::connection()->getPdo();
        for ($i = 0; $i < 10; $i++) {
            $res = ia_procesar_lote($pdo, 25);
            if (($res['procesados'] ?? 0) === 0 && ($res['omitidos'] ?? 0) === 0) {
                break;
            }
        }
    }
})->name('ia-procesar-cola-diaria')
    ->timezone('America/Mexico_City')
    ->dailyAt('23:59')
    ->withoutOverlapping();
