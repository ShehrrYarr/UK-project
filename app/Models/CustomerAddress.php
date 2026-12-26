<?php

namespace App\Models;

class CustomerAddress extends TenantModel
{
    public function oneLine(): string
    {
        return implode(', ', array_filter([$this->address_line1, $this->address_line2, $this->town, $this->postcode]));
    }
}
