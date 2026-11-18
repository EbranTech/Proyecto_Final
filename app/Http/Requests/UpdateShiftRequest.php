<?php

namespace App\Http\Requests;

class UpdateShiftRequest extends ShiftRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return $this->shiftRules(true);
    }
}
