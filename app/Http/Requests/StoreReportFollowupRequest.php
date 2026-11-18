<?php

namespace App\Http\Requests;

use App\Models\Report;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreReportFollowupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'expected_status' => ['required', Rule::in(Report::STATUSES)],
            'status' => ['required', Rule::in(Report::STATUSES)],
            'comment' => ['required', 'string', 'max:5000'],
            'evidences' => ['sometimes', 'array', 'list', 'max:5'],
            'evidences.*' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'extensions:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'actor_id' => ['prohibited'], 'report_id' => ['prohibited'],
            'created_at' => ['prohibited'], 'previous_status' => ['prohibited'],
        ];
    }
}
