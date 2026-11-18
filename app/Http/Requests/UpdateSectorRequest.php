<?php

namespace App\Http\Requests;

use App\Models\Sector;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use LogicException;

class UpdateSectorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $sector = $this->route('sector');
        if (! $sector instanceof Sector) {
            throw new LogicException('La ruta debe resolver un modelo Sector.');
        }

        return [
            'name' => ['sometimes', 'required', 'string', 'max:120', Rule::unique('sectors', 'name')->ignore($sector->id)],
            'description' => ['sometimes', 'nullable', 'string'],
            'location_description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'required', Rule::in(['active', 'inactive'])],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'El nombre no puede quedar vacío.',
            'name.unique' => 'Ya existe un sector con ese nombre.',
            'name.max' => 'El nombre debe tener como máximo 120 caracteres.',
            'status.required' => 'El estado no puede quedar vacío.',
            'status.in' => 'El estado debe ser active o inactive.',
        ];
    }
}
