<?php

namespace App\Providers;

use App\Models\Documento;
use App\Models\DocumentoFijo;
use App\Models\Permiso;
use App\Models\Proceso;
use App\Models\Establecimiento;
use App\Models\Proveedor;
use App\Models\RequisitoTransicion;
use App\Models\Ronda;
use App\Models\Rol;
use App\Models\TipoDocumento;
use App\Models\User;
use App\Policies\DocumentoFijoPolicy;
use App\Policies\DocumentoPolicy;
use App\Policies\PermisoPolicy;
use App\Policies\ProcesoPolicy;
use App\Policies\RequisitoTransicionPolicy;
use App\Policies\RolPolicy;
use App\Policies\RondaPolicy;
use App\Policies\EstablecimientoPolicy;
use App\Policies\ProveedorPolicy;
use App\Policies\TipoDocumentoPolicy;
use App\Policies\UserPolicy;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Todas las tablas con paginacion completa: «Se muestran X de N», selector «por página» y numeros de pagina.
        Table::configureUsing(fn (Table $table) => $table->paginationMode(PaginationMode::Default)->paginated([10, 25, 50, 100]));

        // La BD guarda en UTC (timestamptz); el panel muestra la hora de Ecuador.
        FilamentTimezone::set(config('app.zona_usuario'));

        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(Rol::class, RolPolicy::class);
        Gate::policy(Permiso::class, PermisoPolicy::class);
        Gate::policy(Proceso::class, ProcesoPolicy::class);
        Gate::policy(Documento::class, DocumentoPolicy::class);
        Gate::policy(TipoDocumento::class, TipoDocumentoPolicy::class);
        Gate::policy(Proveedor::class, ProveedorPolicy::class);
        Gate::policy(Establecimiento::class, EstablecimientoPolicy::class);
        Gate::policy(Ronda::class, RondaPolicy::class);
        Gate::policy(DocumentoFijo::class, DocumentoFijoPolicy::class);
        Gate::policy(RequisitoTransicion::class, RequisitoTransicionPolicy::class);

        // Habilidades con formato "modulo.accion" (p. ej. documentos.revisar) se resuelven
        // contra los permisos del usuario: @can('documentos.revisar'), $user->can(...), middleware can:...
        Gate::before(function ($user, string $habilidad) {
            if ($user instanceof User && preg_match('/^[a-z_]+\.[a-z_]+$/', $habilidad)) {
                return $user->tienePermiso($habilidad);
            }

            return null;
        });
    }
}
