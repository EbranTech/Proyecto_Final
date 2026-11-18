<?php

namespace App\Http\Requests;

class UpdateResponsibleRequest extends ResponsibleRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return $this->responsibleRules(true);
    }
}
