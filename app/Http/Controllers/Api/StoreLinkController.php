<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\PosException;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;

/** What an app needs to know about a store link, before anyone has signed in. Public, so nothing private belongs here. */
class StoreLinkController extends Controller
{
    public function __invoke(string $slug): JsonResponse
    {
        $tenant = Tenant::where('slug', $slug)->first() ?? throw new PosException('There is no store at this address.', 'unknown_brand', 404);
        if (! $tenant->is_active) {
            throw new PosException('This brand has been suspended.', 'suspended', 403);
        }

        return response()->json([
            'brand' => ['name' => $tenant->name, 'slug' => $tenant->slug, 'logo' => $tenant->logoUrl()],
            'api' => url('api/v1'),
        ]);
    }
}
