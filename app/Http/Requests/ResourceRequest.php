<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

abstract class ResourceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    protected function resourceRules(bool $updating): array
    {
        $required = $updating ? ['sometimes', 'required'] : ['required'];
        $optional = $updating ? ['sometimes', 'nullable'] : ['nullable'];

        return [
            'name' => [...$required, 'string', 'max:120'],
            'resource_type' => [...$required, 'string', 'max:80'],
            'description' => [...$optional, 'string'],
            'capacity' => [...$optional, 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'capacity_unit' => [...$optional, 'string', 'max:30'],
            'status' => [...$required, Rule::in(['available', 'maintenance', 'inactive'])],
            'location_description' => [...$optional, 'string', 'max:255'],
            'sector_ids' => ['sometimes', 'array', 'list'],
            'sector_ids.*' => ['bail', 'required', 'integer', 'distinct', Rule::exists('sectors', 'id')],
        ];
    }

    /** @return list<int>|null */
    public function sectorIds(): ?array
    {
        $ids = $this->validated('sector_ids');
        if (! is_array($ids)) {
            return null;
        }

        return array_values(array_map(static fn (mixed $id): int => (int) $id, $ids));
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Escribe el nombre del recurso.',
            'name.max' => 'El nombre debe tener como máximo 120 caracteres.',
            'resource_type.required' => 'Escribe el tipo de recurso.',
            'resource_type.max' => 'El tipo debe tener como máximo 80 caracteres.',
            'status.required' => 'Selecciona el estado del recurso.',
            'status.in' => 'El estado debe ser available, maintenance o inactive.',
            'capacity.numeric' => 'La capacidad debe ser un número.',
            'capacity.decimal' => 'La capacidad admite hasta dos decimales.',
            'capacity.min' => 'La capacidad no puede ser negativa.',
            'capacity.max' => 'La capacidad no puede superar 9999999999.99.',
            'sector_ids.array' => 'Envía los sectores como una lista de identificadores.',
            'sector_ids.list' => 'Los sectores deben ser una lista.',
            'sector_ids.*.integer' => 'Cada sector debe tener un identificador entero.',
            'sector_ids.*.distinct' => 'No repitas un sector en la asignación.',
            'sector_ids.*.exists' => 'Uno de los sectores seleccionados no existe.',
        ];
    }
}
