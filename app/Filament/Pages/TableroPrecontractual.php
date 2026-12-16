<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\UsaTableroFase;
use App\Services\ServicioTableroFase;
use Filament\Pages\Page;

/** Tablero Precontractual (solo lectura): procesos con orden de compra vistos desde esta fase, con filtros y detalle por proceso. */
class TableroPrecontractual extends Page
{
    use UsaTableroFase;

    public const FASE = ServicioTableroFase::PRECONTRACTUAL;

    protected static ?string $slug = 'tablero-precontractual';

    protected static ?string $title = 'Tablero Precontractual';

    protected static ?string $navigationLabel = 'Tablero Precontractual';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected string $view = 'filament.pages.tablero-fase';
}
