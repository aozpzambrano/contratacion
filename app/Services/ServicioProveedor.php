<?php

namespace App\Services;

use App\Models\Proveedor;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Proveedores: busqueda (por RUC/cedula o razon social), alta y correccion por el Jefe de Compras / Administrador,
 * y fusion de duplicados (se conserva un registro, las ofertas pasan a el y el otro queda inactivo).
 */
class ServicioProveedor
{
    public function puedeGestionar(User $usuario): bool
    {
        return $usuario->activo && $usuario->tienePermiso('proveedores.editar');
    }

    /** El RUC (13) o la cedula (10) solo tiene digitos. */
    public static function identificacionValida(?string $valor): bool
    {
        return (bool) preg_match('/^[0-9]{10}([0-9]{3})?$/', (string) $valor);
    }

    public function porRuc(?string $ruc): ?Proveedor
    {
        $ruc = trim((string) $ruc);

        return self::identificacionValida($ruc) ? Proveedor::where('ruc', $ruc)->where('activo', true)->first() : null;
    }

    /**
     * Busca proveedores activos por RUC/cedula o razon social.
     *
     * @return array<int, string> id => "Razon social — RUC"
     */
    public function buscar(string $texto, int $limite = 20): array
    {
        $texto = trim($texto);
        if ($texto === '') {
            return [];
        }
        $patron = '%'.str_replace(['%', '_'], ['\%', '\_'], mb_strtolower($texto)).'%';

        return Proveedor::where('activo', true)
            ->where(fn ($q) => $q->whereRaw('lower(razon_social) like ?', [$patron])->orWhere('ruc', 'like', $patron))
            ->orderBy('razon_social')->limit($limite)->get()
            ->mapWithKeys(fn (Proveedor $p) => [$p->id => $this->etiqueta($p)])->all();
    }

    public function etiqueta(Proveedor $p): string
    {
        return $p->razon_social.' — '.($p->ruc ?? 'sin RUC');
    }

    /** @return array{ruc: string, razon_social: string} */
    private function validar(array $datos): array
    {
        $ruc = trim((string) ($datos['ruc'] ?? ''));
        $razon = trim((string) ($datos['razon_social'] ?? ''));
        if (! self::identificacionValida($ruc)) {
            throw new DomainException('El RUC debe tener 13 dígitos o la cédula 10 dígitos (solo números).');
        }
        if ($razon === '' || mb_strlen($razon) > 250) {
            throw new DomainException('Ingrese la razón social (máximo 250 caracteres).');
        }

        return ['ruc' => $ruc, 'razon_social' => $razon];
    }

    private function duplicado(string $ruc, ?int $excluirId): ?Proveedor
    {
        return Proveedor::withTrashed()->where('ruc', $ruc)->when($excluirId, fn ($q) => $q->where('id', '!=', $excluirId))->first();
    }

    private function mensajeDuplicado(Proveedor $otro, string $ruc): string
    {
        $ofertas = DB::table('ofertas')->where('proveedor_id', $otro->id)->count();

        return "El RUC/cédula {$ruc} ya pertenece a «{$otro->razon_social}» ({$ofertas} oferta(s)). Si es el mismo proveedor, use «Fusionar proveedor»: "
            .'se conserva el registro más antiguo, sus ofertas pasan a él y el otro registro queda inactivo.';
    }

    public function crear(array $datos, User $usuario): Proveedor
    {
        abort_unless($usuario->activo && $usuario->tienePermiso('proveedores.crear'), 403);
        ['ruc' => $ruc, 'razon_social' => $razon] = $this->validar($datos);
        if ($otro = $this->duplicado($ruc, null)) {
            throw new DomainException($this->mensajeDuplicado($otro, $ruc));
        }

        return DB::transaction(function () use ($ruc, $razon, $datos, $usuario) {
            $p = Proveedor::create(['ruc' => $ruc, 'razon_social' => $razon, 'activo' => (bool) ($datos['activo'] ?? true)]);
            $this->auditar($usuario, 'proveedor.creado', $p->id, null, ['ruc' => $ruc, 'razon_social' => $razon]);

            return $p;
        });
    }

    /** Corrige el RUC/cedula, la razon social o el estado. Si el RUC nuevo ya existe se avisa para fusionar. */
    public function actualizar(Proveedor $proveedor, array $datos, User $usuario): Proveedor
    {
        abort_unless($this->puedeGestionar($usuario), 403);
        ['ruc' => $ruc, 'razon_social' => $razon] = $this->validar($datos);
        if ($otro = $this->duplicado($ruc, $proveedor->id)) {
            throw new DomainException($this->mensajeDuplicado($otro, $ruc));
        }
        $activo = (bool) ($datos['activo'] ?? $proveedor->activo);

        return DB::transaction(function () use ($proveedor, $ruc, $razon, $activo, $usuario) {
            $antes = ['ruc' => $proveedor->ruc, 'razon_social' => $proveedor->razon_social, 'activo' => $proveedor->activo];
            $despues = ['ruc' => $ruc, 'razon_social' => $razon, 'activo' => $activo];
            if ($antes === $despues) {
                return $proveedor;
            }
            if ($antes['razon_social'] !== $razon) {
                // el nombre anterior queda como alias para seguir encontrando al proveedor
                DB::table('proveedor_alias')->insertOrIgnore(['proveedor_id' => $proveedor->id, 'alias' => $antes['razon_social']]);
            }
            $proveedor->update($despues);
            $this->auditar($usuario, 'proveedor.actualizado', $proveedor->id, $antes, $despues);

            return $proveedor;
        });
    }

    /**
     * Vista previa de la fusion: se conserva el registro mas antiguo; las ofertas del otro pasan a el.
     *
     * @return array{conserva: Proveedor, descarta: Proveedor, ofertas: int, conflictos: array<int, string>}
     */
    public function resumenFusion(Proveedor $a, Proveedor $b): array
    {
        [$conserva, $descarta] = ($a->created_at < $b->created_at || ($a->created_at == $b->created_at && $a->id < $b->id)) ? [$a, $b] : [$b, $a];

        $conflictos = [];
        $mismaPublicacion = DB::table('ofertas as x')->join('ofertas as y', 'y.publicacion_id', '=', 'x.publicacion_id')
            ->join('publicaciones as pu', 'pu.id', '=', 'x.publicacion_id')
            ->where('x.proveedor_id', $conserva->id)->where('y.proveedor_id', $descarta->id)
            ->get(['pu.proceso_id', 'pu.secuencia']);
        foreach ($mismaPublicacion as $c) {
            $conflictos[] = "Ambos tienen oferta en la publicación {$c->secuencia} del proceso {$c->proceso_id}.";
        }
        $mismaOrden = DB::table('ordenes_compra as x')->join('ordenes_compra as y', 'y.proceso_id', '=', 'x.proceso_id')
            ->where('x.proveedor_id', $conserva->id)->where('y.proveedor_id', $descarta->id)->pluck('x.proceso_id');
        foreach ($mismaOrden as $proceso) {
            $conflictos[] = "Ambos tienen orden de compra en el proceso {$proceso}.";
        }

        return [
            'conserva' => $conserva,
            'descarta' => $descarta,
            'ofertas' => DB::table('ofertas')->where('proveedor_id', $descarta->id)->count(),
            'conflictos' => $conflictos,
        ];
    }

    /** Texto del aviso que se muestra antes de confirmar la fusion. */
    public function textoFusion(Proveedor $a, Proveedor $b): string
    {
        $r = $this->resumenFusion($a, $b);
        $texto = "Se conservará «{$r['conserva']->razon_social}» ({$r['conserva']->ruc}), el registro más antiguo. "
            ."Las {$r['ofertas']} oferta(s) de «{$r['descarta']->razon_social}» ({$r['descarta']->ruc}) pasarán a ese registro y este quedará inactivo. "
            .'Elija abajo el RUC/cédula y la razón social definitivos.';
        if ($r['conflictos'] !== []) {
            $texto .= ' NO SE PUEDE FUSIONAR: '.implode(' ', $r['conflictos']);
        }

        return $texto;
    }

    /**
     * Fusiona dos proveedores. $ruc y $razonSocial deben ser los de alguno de los dos registros (datos definitivos).
     */
    public function fusionar(Proveedor $a, Proveedor $b, string $ruc, string $razonSocial, User $usuario): Proveedor
    {
        abort_unless($this->puedeGestionar($usuario), 403);
        if ($a->id === $b->id) {
            throw new DomainException('Seleccione otro proveedor para fusionar.');
        }
        if (! in_array($ruc, array_filter([$a->ruc, $b->ruc]), true)) {
            throw new DomainException('Elija el RUC/cédula de alguno de los dos proveedores.');
        }
        $razonSocial = trim($razonSocial);
        if (! in_array($razonSocial, [$a->razon_social, $b->razon_social], true)) {
            throw new DomainException('Elija la razón social de alguno de los dos proveedores.');
        }

        return DB::transaction(function () use ($a, $b, $ruc, $razonSocial, $usuario) {
            $r = $this->resumenFusion($a, $b);
            if ($r['conflictos'] !== []) {
                throw new DomainException('No se pueden fusionar: '.implode(' ', $r['conflictos']));
            }
            /** @var Proveedor $conserva */
            $conserva = $r['conserva'];
            /** @var Proveedor $descarta */
            $descarta = $r['descarta'];
            $antes = [
                'conserva' => ['id' => $conserva->id, 'ruc' => $conserva->ruc, 'razon_social' => $conserva->razon_social],
                'descarta' => ['id' => $descarta->id, 'ruc' => $descarta->ruc, 'razon_social' => $descarta->razon_social],
            ];

            foreach (['ofertas', 'ordenes_compra', 'precios_referenciales', 'proveedor_alias'] as $tabla) {
                DB::table($tabla)->where('proveedor_id', $descarta->id)->update(['proveedor_id' => $conserva->id]);
            }
            foreach ([$conserva->razon_social, $descarta->razon_social] as $nombre) {
                if ($nombre !== $razonSocial) {
                    DB::table('proveedor_alias')->insertOrIgnore(['proveedor_id' => $conserva->id, 'alias' => $nombre]);
                }
            }

            // el RUC del registro descartado se libera (es unico) y el conservado queda con los datos definitivos
            $descarta->ruc = null;
            $descarta->activo = false;
            $descarta->save();
            $descarta->delete();
            $conserva->update(['ruc' => $ruc, 'razon_social' => $razonSocial, 'activo' => true]);

            $this->auditar($usuario, 'proveedor.fusionado', $conserva->id, $antes, [
                'ruc' => $ruc, 'razon_social' => $razonSocial, 'ofertas_movidas' => $r['ofertas'],
            ]);

            return $conserva->fresh();
        });
    }

    private function auditar(User $usuario, string $evento, int $id, ?array $antes, array $despues): void
    {
        DB::table('auditoria')->insert([
            'user_id' => $usuario->id,
            'evento' => $evento,
            'entidad' => 'proveedores',
            'entidad_id' => $id,
            'valores_anteriores' => $antes === null ? null : json_encode($antes),
            'valores_nuevos' => json_encode($despues),
            'ip' => request()->ip(),
        ]);
    }
}
