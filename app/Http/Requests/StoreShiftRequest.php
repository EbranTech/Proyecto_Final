<?php

namespace App\Http\Requests;

class StoreShiftRequest extends ShiftRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return $this->shiftRules(false);
    }
}
