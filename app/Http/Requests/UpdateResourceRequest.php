<?php

namespace App\Http\Requests;

class UpdateResourceRequest extends ResourceRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return $this->resourceRules(true);
    }
}
