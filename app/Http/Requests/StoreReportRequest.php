<?php

namespace App\Http\Requests;

use App\Models\Report;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'sector_id' => ['required', 'integer', Rule::exists('sectors', 'id')],
            'related_shift_id' => ['nullable', 'integer', Rule::exists('shifts', 'id')],
            'category' => ['required', Rule::in(Report::CATEGORIES)],
            'title' => ['nullable', 'string', 'max:180'],
            'description' => ['required', 'string', 'max:10000'],
            'location_description' => ['nullable', 'string', 'max:255'],
            'reported_at' => ['required', 'string', 'date', 'before_or_equal:now',
                'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.0{1,6})?(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d)$/'],
            'evidences' => ['sometimes', 'array', 'list', 'max:5'],
            'evidences.*' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'extensions:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'reporter_id' => ['prohibited'], 'report_number' => ['prohibited'], 'status' => ['prohibited'],
            'priority' => ['prohibited'], 'assigned_to' => ['prohibited'], 'resolved_at' => ['prohibited'], 'closed_at' => ['prohibited'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['evidences.*.max' => 'Cada evidencia debe pesar como máximo 5 MB.',
            'evidences.*.mimes' => 'Adjunta imágenes JPG, PNG, WebP o documentos PDF.',
            'evidences.*.extensions' => 'La extensión debe ser JPG, PNG, WebP o PDF.'];
    }
}
