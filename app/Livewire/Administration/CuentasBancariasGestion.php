<?php

namespace App\Livewire\Administration;

use App\Models\CuentaBancaria;
use App\Traits\WithAuthorization;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Configuración → Cuentas bancarias: donde transfieren o depositan los estudiantes. Pueden ser
 * varias; solo se muestran las marcadas "Mostrar a los estudiantes", en el orden elegido, arriba
 * del formulario de pago (portal web y app). Cada cambio queda en la auditoría.
 */
class CuentasBancariasGestion extends Component
{
    use WithAuthorization;

    public const PERMISO = 'gestionar_configuracion';

    public bool $mostrarFormulario = false;
    public ?int $editandoId = null;
    public string $banco = '';
    public string $tipo_cuenta = 'Ahorros';
    public string $numero = '';
    public string $titular = '';
    public string $identificacion = '';
    public string $nota = '';
    public bool $visible = true;

    public function mount(): void
    {
        $this->requierePermiso(self::PERMISO);
    }

    #[Computed]
    public function cuentas()
    {
        return CuentaBancaria::orderBy('orden')->orderBy('id')->get();
    }

    public function nueva(): void
    {
        if ($this->sinPermiso(self::PERMISO)) return;
        $this->limpiar();
        $this->mostrarFormulario = true;
    }

    public function editar(int $id): void
    {
        if ($this->sinPermiso(self::PERMISO)) return;
        $c = CuentaBancaria::find($id);
        if (! $c) return;

        $this->limpiar();
        $this->editandoId     = $c->id;
        $this->banco          = $c->banco;
        $this->tipo_cuenta    = $c->tipo_cuenta;
        $this->numero         = $c->numero;
        $this->titular        = $c->titular;
        $this->identificacion = (string) $c->identificacion;
        $this->nota           = (string) $c->nota;
        $this->visible        = $c->visible;
        $this->mostrarFormulario = true;
    }

    public function guardar(): void
    {
        if ($this->sinPermiso(self::PERMISO)) return;

        $datos = $this->validate([
            'banco'          => 'required|string|min:2|max:100',
            'tipo_cuenta'    => 'required|in:' . implode(',', CuentaBancaria::TIPOS),
            'numero'         => ['required', 'string', 'max:40', 'regex:/^[0-9\- ]{4,40}$/'],
            'titular'        => 'required|string|min:3|max:150',
            'identificacion' => ['nullable', 'string', 'max:20', 'regex:/^[0-9]{10,13}$/'],
            'nota'           => 'nullable|string|max:200',
            'visible'        => 'boolean',
        ], [
            'numero.regex'         => 'El número de cuenta solo lleva dígitos (y guiones o espacios).',
            'identificacion.regex' => 'La cédula o RUC lleva de 10 a 13 dígitos.',
        ]);
        $datos['numero']         = trim(preg_replace('/\s+/', ' ', $datos['numero']));
        $datos['identificacion'] = $datos['identificacion'] ?: null;
        $datos['nota']           = $datos['nota'] ? trim(strip_tags($datos['nota'])) : null;

        if ($this->editandoId) {
            CuentaBancaria::findOrFail($this->editandoId)->update($datos);
            $mensaje = 'Cuenta actualizada.';
        } else {
            CuentaBancaria::create($datos + ['orden' => (int) CuentaBancaria::max('orden') + 1]);
            $mensaje = 'Cuenta agregada.';
        }

        $this->limpiar();
        unset($this->cuentas);
        $this->dispatch('swal', ['toast' => true, 'icon' => 'success', 'title' => $mensaje]);
    }

    public function alternarVisible(int $id): void
    {
        if ($this->sinPermiso(self::PERMISO)) return;
        $c = CuentaBancaria::find($id);
        if (! $c) return;

        $c->update(['visible' => ! $c->visible]);
        unset($this->cuentas);
        $this->dispatch('swal', ['toast' => true, 'icon' => 'success',
            'title' => $c->visible ? 'Ahora la ven los estudiantes.' : 'Ya no la ven los estudiantes.']);
    }

    /** Sube o baja una cuenta en el orden en que la ven los estudiantes. */
    public function mover(int $id, int $direccion): void
    {
        if ($this->sinPermiso(self::PERMISO)) return;

        $lista = CuentaBancaria::orderBy('orden')->orderBy('id')->get()->values();
        $i = $lista->search(fn($c) => $c->id === $id);
        $j = $i === false ? false : $i + ($direccion < 0 ? -1 : 1);
        if ($i === false || $j < 0 || $j >= $lista->count()) return;

        $orden = $lista->pluck('id')->all();
        [$orden[$i], $orden[$j]] = [$orden[$j], $orden[$i]];
        foreach ($orden as $pos => $cuentaId) {
            CuentaBancaria::whereKey($cuentaId)->update(['orden' => $pos + 1]);
        }
        unset($this->cuentas);
    }

    public function eliminar(int $id): void
    {
        if ($this->sinPermiso(self::PERMISO)) return;
        CuentaBancaria::find($id)?->delete();
        if ($this->editandoId === $id) $this->limpiar();
        unset($this->cuentas);
        $this->dispatch('swal', ['toast' => true, 'icon' => 'success', 'title' => 'Cuenta eliminada.']);
    }

    public function cancelar(): void
    {
        $this->limpiar();
    }

    private function limpiar(): void
    {
        $this->reset(['editandoId', 'banco', 'numero', 'titular', 'identificacion', 'nota', 'mostrarFormulario']);
        $this->tipo_cuenta = 'Ahorros';
        $this->visible = true;
        $this->resetValidation();
    }

    public function render()
    {
        return view('livewire.administration.cuentas-bancarias-gestion');
    }
}
