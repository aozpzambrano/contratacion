<?php

namespace App\Console\Commands;

use App\Models\Proceso;
use App\Models\TipoDocumento;
use App\Services\ServicioDistribucion;
use App\Services\ServicioDocumento;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Throwable;

/**
 * Carga distribuciones de prueba por los mismos servicios que la aplicacion (el Excel se valida igual que uno real).
 *  - Sin opciones: genera un Excel de distributivo para cada item sin distribucion de los procesos en Administracion de Contrato.
 *  - Con --proceso y --archivo: carga un Excel real del Distributivo en ese proceso (el CUM debe ser el de uno de sus items).
 */
class CargarDistribucionesPrueba extends Command
{
    protected $signature = 'prueba:distribuciones
        {--proceso= : id de un proceso concreto (cualquier estado)}
        {--archivo= : Excel .xlsx del Distributivo real a cargar en --proceso (ruta absoluta o desde la raiz del proyecto)}
        {--establecimientos=30 : cantidad de establecimientos de la distribucion generada}';

    protected $description = 'Carga distribuciones por establecimiento de prueba en procesos en Administracion de Contrato (o un Distributivo real con --archivo)';

    private const ENCABEZADO = ['CUM/CUDIM', 'DESCRIPCIÓN', 'MED/DM', 'UNICODIGO', 'ESTABLECIMIENTO', 'PROVINCIA', 'CANTON', 'PARROQUIA', 'NIVEL', 'TIPO_ENTIDAD', 'CANTIDAD REQUERIDA', 'PARCIAL 1', 'PARCIAL 2'];

    public function handle(ServicioDistribucion $servicio): int
    {
        if (app()->environment('production')) {
            $this->error('Este comando es solo para pruebas; no se ejecuta en produccion.');

            return self::FAILURE;
        }
        $tipo = TipoDocumento::where('codigo', 'DISTRIBUTIVO')->first();
        if (! $tipo) {
            $this->error('No existe el tipo de documento «Distributivo».');

            return self::FAILURE;
        }
        $archivo = $this->option('archivo');
        if ($archivo && ! $this->option('proceso')) {
            $this->error('Con --archivo indique tambien --proceso.');

            return self::FAILURE;
        }

        $procesos = $this->option('proceso')
            ? Proceso::whereKey((int) $this->option('proceso'))->get()
            : Proceso::whereHas('estadoProceso', fn ($q) => $q->where('codigo', 'ADMINISTRACION_CONTRATO'))->orderBy('id')->get();
        if ($procesos->isEmpty()) {
            $this->warn('No hay procesos para cargar.');

            return self::SUCCESS;
        }

        $creados = 0;
        foreach ($procesos as $proceso) {
            $usuario = $this->usuario($proceso);
            if (! $usuario) {
                $this->warn("Proceso {$proceso->id}: no hay un Analista de compras ni un Administrador de Contrato activo para registrar el distributivo.");

                continue;
            }
            $items = DB::table('proceso_items')->where('proceso_id', $proceso->id)->orderBy('numero_linea')->get();
            if ($archivo) {
                $creados += $this->cargarArchivo($servicio, $proceso, $items, $tipo, $usuario, (string) $archivo) ? 1 : 0;

                continue;
            }
            foreach ($items as $item) {
                if (DB::table('distribuciones')->where('proceso_item_id', $item->id)->exists()) {
                    $this->line("Proceso {$proceso->id}, {$item->cum}: ya tiene distribución (omitido).");

                    continue;
                }
                [$ruta, $nombre] = $this->generarExcel($proceso, $item, max(1, (int) $this->option('establecimientos')));
                $creados += $this->registrar($servicio, $proceso, $tipo, $usuario, $ruta, $nombre, $item->cum) ? 1 : 0;
            }
        }
        $this->info("Distribuciones creadas: {$creados}.");

        return self::SUCCESS;
    }

    private function cargarArchivo(ServicioDistribucion $servicio, Proceso $proceso, $items, TipoDocumento $tipo, $usuario, string $archivo): bool
    {
        $local = str_starts_with($archivo, '/') ? $archivo : base_path($archivo);
        if (! is_file($local)) {
            $this->error("No se encontró el archivo: {$local}");

            return false;
        }
        $ruta = 'temporal/'.Str::uuid().'.tmp';
        Storage::disk(ServicioDocumento::DISCO)->put($ruta, (string) file_get_contents($local));

        return $this->registrar($servicio, $proceso, $tipo, $usuario, $ruta, basename($local), null);
    }

    private function registrar(ServicioDistribucion $servicio, Proceso $proceso, TipoDocumento $tipo, $usuario, string $ruta, string $nombre, ?string $cum): bool
    {
        try {
            $analisis = $servicio->analizar($proceso, [[$ruta, $nombre]], $tipo)[0];
            DB::transaction(function () use ($servicio, $proceso, $tipo, $usuario, $ruta, $nombre, $analisis) {
                $doc = app(ServicioDocumento::class)->guardarInterno($proceso, $tipo, "Distributivo {$analisis['cum']} (prueba)", $ruta, $nombre, null, $usuario);
                DB::select('select aplicar_transicion_documento(?, ?, ?, ?)', [$doc->id, 'registrar_sin_revision', $usuario->id, null]);
                $servicio->registrar($proceso, $doc, $analisis, $usuario);
            });
        } catch (DomainException $e) {
            Storage::disk(ServicioDocumento::DISCO)->delete($ruta);
            $this->error("Proceso {$proceso->id}".($cum ? ", {$cum}" : '').': '.str_replace("\n", ' | ', $e->getMessage()));

            return false;
        } catch (Throwable $e) {
            Storage::disk(ServicioDocumento::DISCO)->delete($ruta);
            $this->error("Proceso {$proceso->id}: ".$e->getMessage());

            return false;
        }
        $this->info("Proceso {$proceso->id}, {$analisis['cum']}: {$analisis['numero_entregas']} entrega(s), ".count($analisis['lineas']).' establecimientos, '.number_format($analisis['total'], 0, ',', '.').' unidades.');

        return true;
    }

    /**
     * Usuario que registra el distributivo: el Analista de compras asignado al proceso (tiene "subir documentos" en todas las fases),
     * si no hay, cualquier Analista activo y, por ultimo, el Administrador de Contrato asignado.
     */
    private function usuario(Proceso $proceso): ?\App\Models\User
    {
        $asignado = fn (string $rol) => DB::table('users as u')->join('asignaciones_proceso as a', 'a.user_id', '=', 'u.id')->join('roles as r', 'r.id', '=', 'a.rol_id')
            ->where('a.proceso_id', $proceso->id)->where('a.activo', true)->where('r.codigo', $rol)->where('u.activo', true)->orderBy('u.id')->value('u.id');
        $id = $asignado('COMPRAS_ANALISTA')
            ?? DB::table('users as u')->join('usuario_rol as ur', 'ur.user_id', '=', 'u.id')->join('roles as r', 'r.id', '=', 'ur.rol_id')
                ->where('u.activo', true)->where('r.codigo', 'COMPRAS_ANALISTA')->orderBy('u.id')->value('u.id')
            ?? $asignado('ADMIN_CONTRATO');

        return $id ? \App\Models\User::find($id) : null;
    }

    /** Excel del Distributivo con establecimientos del catalogo (siempre los mismos para un proceso/item) y el item repartido en 2 parciales (40 % / 60 %). */
    private function generarExcel(Proceso $proceso, object $item, int $cantidadEstablecimientos): array
    {
        $cantidad = (int) $item->cantidad;
        $establecimientos = DB::table('establecimientos')->where('activo', true)
            ->orderByRaw('md5(codigo || ?)', ["{$proceso->id}-{$item->cum}"])->limit(min($cantidadEstablecimientos, $cantidad))->get();
        $n = max(1, $establecimientos->count());
        $base = intdiv($cantidad, $n);
        $resto = $cantidad - $base * $n;

        $local = tempnam(sys_get_temp_dir(), 'dist').'.xlsx';
        $escritor = new Writer;
        $escritor->openToFile($local);
        $escritor->addRow(Row::fromValues(self::ENCABEZADO));
        foreach ($establecimientos->values() as $i => $e) {
            $requerida = $base + ($i < $resto ? 1 : 0);
            $p1 = (int) round($requerida * 0.4);
            $escritor->addRow(Row::fromValues([
                $item->cum, $item->descripcion, 'MED', $e->codigo, $e->entidad, $e->provincia, $e->canton, $e->parroquia, (int) $e->nivel, $e->tipologia,
                $requerida, $p1, $requerida - $p1,
            ]));
        }
        $escritor->close();
        $ruta = 'temporal/'.Str::uuid().'.tmp';
        Storage::disk(ServicioDocumento::DISCO)->put($ruta, (string) file_get_contents($local));
        @unlink($local);

        return [$ruta, 'distributivo_prueba_'.preg_replace('/[^A-Za-z0-9]+/', '_', $item->cum).'.xlsx'];
    }
}
