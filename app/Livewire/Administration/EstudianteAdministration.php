<?php

namespace App\Livewire\Administration;

use App\Models\User;
use App\Support\PerfilUsuario;
use App\Traits\WithAuthorization;
use Livewire\Component;
use Livewire\WithPagination;

/** Sección Estudiantes: listado de estudiantes (sin Administrador ni Super Admin). */
class EstudianteAdministration extends Component
{
    use WithPagination, WithAuthorization;

    public $search;

    public function mount(): void
    {
        $this->requierePermiso('gestionar_estudiantes');
    }

    public function render()
    {
        $users = PerfilUsuario::estudiantes()
            ->when($this->search, fn($q) => $q->where(fn($sub) =>
                $sub->where('name', 'LIKE', '%' . $this->search . '%')
                    ->orWhere('cedula', 'LIKE', '%' . $this->search . '%')
                    ->orWhere('email', 'LIKE', '%' . $this->search . '%')
            ))
            ->with('roles')
            ->paginate(10);

        $totalActivos   = PerfilUsuario::estudiantes()->where('is_active', true)->count();
        $totalInactivos = PerfilUsuario::estudiantes()->where('is_active', false)->count();

        return view('livewire.administration.estudiante-administration', compact(
            'users', 'totalActivos', 'totalInactivos'
        ));
    }

    public function updatingSearch()
    {
        $this->resetPage();
    }

    /** Cambia en cada clic del interruptor de estado: así se vuelve a dibujar con el estado real
     *  aunque el cambio se rechace (sin permiso, cuenta protegida). */
    public int $versionEstado = 0;

    public function toggleStatus(int $userId)
    {
        $this->versionEstado++;

        if ($this->sinPermiso('gestionar_estudiantes')) return;

        $user = PerfilUsuario::estudiantes()->findOrFail($userId);
        // Un Administrador matriculado también está aquí: misma regla que en Usuarios
        if ($motivo = PerfilUsuario::motivoNoPuedeCambiarEstado($user)) {
            $this->dispatch('alert', ['message' => $motivo, 'type' => 'error', 'title' => 'No permitido']);
            return;
        }

        try {
            $user->is_active = ! $user->is_active;
            $user->save();

            $this->dispatch('alert', [
                'message' => $user->is_active ? 'Estudiante habilitado con éxito.' : 'Estudiante inhabilitado con éxito.',
                'type' => 'success',
                'title' => 'Actualización exitosa'
            ]);
        } catch (\Exception $e) {
            $this->dispatch('alert', [
                'message' => 'Error al actualizar el estado del Estudiante' . $e->getMessage(),
                'type' => 'error',
                'title' => 'Error'
            ]);
        }
    }
}
