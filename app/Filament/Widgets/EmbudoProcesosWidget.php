<?php

namespace App\Filament\Widgets;

use App\Services\ServicioEscritorio;
use Filament\Widgets\Widget;

/** Embudo: procesos por tipo de proceso y etapa (barras horizontales). */
class EmbudoProcesosWidget extends Widget
{
    protected static ?int $sort = 10;

    protected static bool $isLazy = false;

    protected string $view = 'filament.widgets.embudo-procesos';

    protected int|string|array $columnSpan = 'full';

    /** Tipo de proceso seleccionado (id); null = el primero. */
    public ?string $tipo = null;

    public static function canView(): bool
    {
        return app(ServicioEscritorio::class)->veeEmbudo(auth()->user());
    }

    public function seleccionar(string $tipo): void
    {
        $this->tipo = $tipo;
    }

    protected function getViewData(): array
    {
        $embudo = app(ServicioEscritorio::class)->embudo(auth()->user());
        $actual = ($this->tipo !== null && isset($embudo[$this->tipo])) ? $this->tipo : (string) array_key_first($embudo);

        return [
            'embudo' => $embudo,
            'actual' => $actual,
            'maximo' => $actual !== '' ? max(1, ...array_values($embudo[$actual]['etapas'])) : 1,
        ];
    }
}
