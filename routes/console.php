<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Entrega automatica: cada dia a las 12:00 (hora de Ecuador) las entregas «En transito» cuya fecha de entrega llego pasan a «Entregado».
Schedule::command('entregas:actualizar-entregadas')->dailyAt('12:00')->timezone('America/Guayaquil')->withoutOverlapping();
