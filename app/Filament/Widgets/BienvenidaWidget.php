<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\CambiarClave;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;
use Illuminate\Contracts\View\View;

/** Primer bloque del Escritorio para todo usuario autenticado: una tarjeta con el nombre, actualizar contraseña y salir. */
class BienvenidaWidget extends Widget
{
    protected static ?int $sort = -20;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    public function render(): View
    {
        return view('filament.widgets.bienvenida', [
            'nombre' => auth()->user()?->name,
            'urlClave' => CambiarClave::getUrl(),
        ]);
    }

    public function salir(): void
    {
        Filament::auth()->logout();
        session()->invalidate();
        session()->regenerateToken();

        $this->redirect(Filament::getLoginUrl());
    }
}
