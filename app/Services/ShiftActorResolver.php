<?php

namespace App\Services;

use App\Models\Person;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

class ShiftActorResolver
{
    public function resolve(Authenticatable $user): Person
    {
        // Vinculación explícita del servidor, a integrar por Emanuel.
        // No se infiere por email (people.email no es único) ni por IDs del cliente.
        $person = $user instanceof Model ? $user->getRelationValue('person') : null;
        if (! $person instanceof Person) {
            throw new AuthorizationException('El usuario autenticado no tiene una persona vinculada.');
        }
        $active = Person::query()->whereKey($person->id)->where('status', 'active')->first();
        if (! $active) {
            throw new AuthorizationException('La persona vinculada al usuario no está activa.');
        }

        return $active;
    }
}
