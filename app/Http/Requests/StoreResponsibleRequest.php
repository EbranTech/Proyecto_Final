<?php

namespace App\Http\Requests;

class StoreResponsibleRequest extends ResponsibleRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return $this->responsibleRules(false);
    }
}
