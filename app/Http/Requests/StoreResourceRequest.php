<?php

namespace App\Http\Requests;

class StoreResourceRequest extends ResourceRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return $this->resourceRules(false);
    }
}
