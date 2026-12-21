<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Entrega automatica: cada dia a las 23:59 (hora de Ecuador) las entregas «En transito» cuya fecha de entrega llego pasan a «Entregado».
Schedule::command('entregas:actualizar-entregadas')->dailyAt('23:59')->timezone('America/Guayaquil')->withoutOverlapping();
