<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

abstract class ShiftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    protected function shiftRules(bool $updating): array
    {
        $required = $updating ? ['sometimes', 'required'] : ['required'];
        $optional = $updating ? ['sometimes', 'nullable'] : ['nullable'];
        // Precisión de segundos, compatible con DATETIME del esquema original.
        $iso = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.0{1,6})?(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d)$/';

        return [
            'sector_id' => [...$required, 'integer', Rule::exists('sectors', 'id')],
            'responsible_id' => [...$required, 'integer', Rule::exists('people', 'id')],
            'resource_ids' => [...$required, 'array', 'list', 'min:1'],
            'resource_ids.*' => ['bail', 'required', 'integer', 'distinct', Rule::exists('resources', 'id')],
            'starts_at' => [...$required, 'string', 'date', 'regex:'.$iso],
            'ends_at' => [...$required, 'string', 'date', 'regex:'.$iso],
            'status' => ['sometimes', 'required', Rule::in(['planned', 'in_progress', 'completed', 'cancelled'])],
            'title' => [...$optional, 'string', 'max:150'],
            'notes' => [...$optional, 'string'],
            'created_by' => ['prohibited'],
        ];
    }

    /** @return array<string, mixed> */
    public function shiftData(): array
    {
        $data = $this->safe()->except(['resource_ids', 'created_by']);
        foreach (['starts_at', 'ends_at'] as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = CarbonImmutable::parse($data[$field])->utc()->toDateTimeString();
            }
        }

        return $data;
    }

    /** @return list<int>|null */
    public function resourceIds(): ?array
    {
        $ids = $this->validated('resource_ids');
        if (! is_array($ids)) {
            return null;
        }

        return array_values(array_map(static fn (mixed $id): int => (int) $id, $ids));
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'starts_at.regex' => 'Envía inicio ISO 8601 con zona horaria y precisión de segundos.',
            'ends_at.regex' => 'Envía fin ISO 8601 con zona horaria y precisión de segundos.',
            'resource_ids.min' => 'Selecciona al menos un recurso.',
            'resource_ids.*.distinct' => 'No repitas un recurso.',
            'created_by.prohibited' => 'El creador se obtiene del usuario autenticado.',
            'status.in' => 'El estado debe ser planned, in_progress, completed o cancelled.',
        ];
    }
}
