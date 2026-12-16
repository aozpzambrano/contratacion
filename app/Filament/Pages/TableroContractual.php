<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\UsaTableroFase;
use App\Services\ServicioTableroFase;
use Filament\Pages\Page;

/** Tablero Contractual (solo lectura): procesos con orden de compra vistos desde esta fase, con filtros y detalle por proceso. */
class TableroContractual extends Page
{
    use UsaTableroFase;

    public const FASE = ServicioTableroFase::CONTRACTUAL;

    protected static ?string $slug = 'tablero-contractual';

    protected static ?string $title = 'Tablero Contractual';

    protected static ?string $navigationLabel = 'Tablero Contractual';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-truck';

    protected string $view = 'filament.pages.tablero-fase';
}
