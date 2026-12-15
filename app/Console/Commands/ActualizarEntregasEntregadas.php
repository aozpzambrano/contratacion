<?php

namespace App\Console\Commands;

use App\Services\ServicioEstadosEntrega;
use Illuminate\Console\Command;

class ActualizarEntregasEntregadas extends Command
{
    protected $signature = 'entregas:actualizar-entregadas';

    protected $description = 'Pasa a «Entregado» las entregas «En tránsito» cuya fecha de entrega ya llegó (desde las 12:00 del día de la entrega)';

    public function handle(ServicioEstadosEntrega $estados): int
    {
        $n = $estados->entregarVencidas();
        $this->info("Entregas actualizadas a «Entregado»: {$n}");

        return self::SUCCESS;
    }
}
