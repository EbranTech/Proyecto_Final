<?php

namespace App\Http\Requests;

use App\Models\Person;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use LogicException;

abstract class ResponsibleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    protected function responsibleRules(bool $updating): array
    {
        $required = $updating ? ['sometimes', 'required'] : ['required'];
        $optional = $updating ? ['sometimes', 'nullable'] : ['nullable'];
        $document = Rule::unique('people', 'document_number');
        if ($updating) {
            $person = $this->route('responsible');
            if (! $person instanceof Person) {
                throw new LogicException('La ruta debe resolver la persona responsable.');
            }
            $document->ignore($person->id);
        }

        return [
            'first_name' => [...$required, 'string', 'max:100'],
            'last_name' => [...$required, 'string', 'max:100'],
            'document_number' => [...$required, 'string', 'max:40', $document],
            'phone' => [...$optional, 'string', 'max:30'],
            'email' => [...$optional, 'string', 'email', 'max:150'],
            'status' => [...$required, Rule::in(['active', 'inactive'])],
            'assignments' => [...$required, 'array', 'list', 'min:1'],
            'assignments.*' => ['required', 'array:sector_id,responsibility,starts_on,ends_on,is_primary'],
            'assignments.*.sector_id' => ['bail', 'required', 'integer', Rule::exists('sectors', 'id')],
            'assignments.*.responsibility' => ['nullable', 'string', 'max:120'],
            'assignments.*.starts_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
            'assignments.*.ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:assignments.*.starts_on'],
            'assignments.*.is_primary' => ['sometimes', 'boolean'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $assignments = $this->input('assignments');
            if (! is_array($assignments)) {
                return;
            }
            $seen = [];
            foreach ($assignments as $index => $assignment) {
                if (! is_array($assignment)) {
                    continue;
                }
                $sector = $assignment['sector_id'] ?? null;
                $starts = $assignment['starts_on'] ?? null;
                if ((! is_int($sector) && ! is_string($sector)) || ! is_string($starts)) {
                    continue;
                }
                $key = (int) $sector.'|'.$starts;
                if (isset($seen[$key])) {
                    $validator->errors()->add('assignments.'.$index.'.sector_id', 'No repitas el mismo sector y fecha de inicio.');
                }
                $seen[$key] = true;
            }
        }];
    }

    /** @return list<array{sector_id: int, starts_on: string, responsibility?: string|null, ends_on?: string|null, is_primary?: bool}>|null */
    public function assignments(): ?array
    {
        $rows = $this->validated('assignments');
        if (! is_array($rows)) {
            return null;
        }
        $assignments = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $sector = $row['sector_id'] ?? null;
            $starts = $row['starts_on'] ?? null;
            if ((! is_int($sector) && ! is_string($sector)) || ! is_string($starts)) {
                continue;
            }
            $assignment = ['sector_id' => (int) $sector, 'starts_on' => $starts];
            if (array_key_exists('responsibility', $row)) {
                $assignment['responsibility'] = is_string($row['responsibility']) ? $row['responsibility'] : null;
            }
            if (array_key_exists('ends_on', $row)) {
                $assignment['ends_on'] = is_string($row['ends_on']) ? $row['ends_on'] : null;
            }
            if (array_key_exists('is_primary', $row)) {
                $assignment['is_primary'] = (bool) $row['is_primary'];
            }
            $assignments[] = $assignment;
        }

        return $assignments;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'first_name.required' => 'Escribe los nombres de la persona.',
            'last_name.required' => 'Escribe los apellidos de la persona.',
            'document_number.required' => 'Escribe el documento de identificación.',
            'document_number.unique' => 'Ya existe una persona con ese documento.',
            'email.email' => 'Escribe un correo electrónico válido.',
            'status.in' => 'El estado debe ser active o inactive.',
            'assignments.required' => 'Asigna al responsable a uno o más sectores.',
            'assignments.min' => 'Asigna al responsable a uno o más sectores.',
            'assignments.*.sector_id.exists' => 'Uno de los sectores seleccionados no existe.',
            'assignments.*.starts_on.required' => 'Indica la fecha de inicio de la asignación.',
            'assignments.*.ends_on.after_or_equal' => 'La fecha de fin no puede ser anterior al inicio.',
        ];
    }
}
