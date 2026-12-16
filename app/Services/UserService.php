<?php

namespace App\Services;

use App\Models\User;
use App\DTOs\UserData;
use App\Models\Purchase;
use App\Models\ProductImportBatch;
use App\Models\FinanceTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class UserService
{
    public function createUser(UserData $data): User
    {
        return DB::transaction(function () use ($data) {
            $user = User::create([
                'name' => $data->name,
                'username' => $data->username,
                'email' => $data->email,
                'password' => Hash::make($data->password),
            ]);

            // Asigna rol vía spatie. Sin esto el usuario queda sin permisos
            // (no hereda nada del enum legacy que ya no existe).
            if ($data->role) {
                $user->assignRole($data->role);
            }

            Cache::forget('users_list_all');

            return $user;
        });
    }

    public function updateUser(User $user, UserData $data): User
    {
        return DB::transaction(function () use ($user, $data) {
            $updateData = [
                'name' => $data->name,
                'username' => $data->username,
                'email' => $data->email,
            ];

            if ($data->password) {
                $updateData['password'] = Hash::make($data->password);
            }

            $user->update($updateData);

            // syncRoles reemplaza todas las asignaciones — apropiado para el
            // form de admin que muestra UN rol primario. Si en el futuro se
            // soportan múltiples roles por usuario, este punto debe cambiar.
            if ($data->role !== null) {
                $user->syncRoles([$data->role]);
            }

            Cache::forget('users_list_all');

            return $user->fresh();
        });
    }

    public function deleteUser(User $user): void
    {
        if ($user->id === Auth::id()) {
            throw ValidationException::withMessages(['user' => 'You cannot delete your own account.']);
        }

        if ($user->sales()->exists()) {
            throw ValidationException::withMessages(['user' => 'Cannot delete user who has recorded sales.']);
        }

        if (Purchase::where('created_by', $user->id)->exists()) {
            throw ValidationException::withMessages(['user' => 'Cannot delete user who has recorded purchases.']);
        }

        if (FinanceTransaction::where('created_by', $user->id)->exists()) {
            throw ValidationException::withMessages(['user' => 'Cannot delete user who has recorded finance transactions.']);
        }

        if (ProductImportBatch::where('user_id', $user->id)->exists()) {
            throw ValidationException::withMessages(['user' => 'No se puede eliminar: este usuario importó productos y queda como autor en el historial.']);
        }

        $user->delete();

        Cache::forget('users_list_all');
    }
}
