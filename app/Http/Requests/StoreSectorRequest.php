<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSectorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120', Rule::unique('sectors', 'name')],
            'description' => ['nullable', 'string'],
            'location_description' => ['nullable', 'string', 'max:255'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Escribe el nombre del sector.',
            'name.unique' => 'Ya existe un sector con ese nombre.',
            'name.max' => 'El nombre debe tener como máximo 120 caracteres.',
            'status.required' => 'Selecciona el estado del sector.',
            'status.in' => 'El estado debe ser active o inactive.',
        ];
    }
}
