<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

abstract class TenantModel extends Model
{
    use BelongsToTenant;

    // tenant_id comes from the TenantContext, never from user input.
    protected $guarded = ['id', 'tenant_id'];
}
