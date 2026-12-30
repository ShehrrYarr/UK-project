<?php

namespace App\Http\Controllers\Api;

use App\Auth\Login;
use App\Exceptions\PosException;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\Shift;
use App\Models\Shop;
use App\Models\StaffPhone;
use App\Models\Tenant;
use App\Models\Till;
use App\Models\User;
use App\Services\Team\TeamAccess;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Signing an app in and out, and choosing where the device stands. */
class DeviceController extends Controller
{
    public function __construct(private TenantContext $context) {}

    public function login(Request $request, Login $login): JsonResponse
    {
        $data = $request->validate([
            'app' => ['required', Rule::in(array_keys(Device::APPS))],
            'brand' => 'required|string|max:100',
            'email' => 'required|string|max:255',
            'password' => 'required|string|max:255',
            'device_id' => 'required|uuid',
            'device_name' => 'required|string|max:100',
        ]);
        $tenant = Tenant::where('slug', strtolower(trim($data['brand'])))->first();
        if ($tenant === null) {
            throw new PosException('There is no brand with that name. It is the last part of your login address.', 'unknown_brand', 404);
        }
        if (! $tenant->is_active) {
            throw new PosException('This brand has been suspended.', 'suspended', 403);
        }

        $this->context->set($tenant);
        $user = $login->check($data['email'], $data['password']);
        if (! in_array($user->role, Device::APPS[$data['app']], true)) {
            throw new PosException('Only a Shop Admin or Super Admin can set up a device.', 'no_access', 403);
        }
        if ($data['app'] === Device::TEAM) {
            return $this->loginToTeam($user, $data);
        }
        [, $token] = Device::signIn($user, $data['app'], $data['device_id'], $data['device_name']);

        return response()->json(['token' => $token, 'brand' => ['name' => $tenant->name, 'slug' => $tenant->slug], 'user' => ['id' => $user->id, 'name' => $user->name]], 201);
    }

    /** The staff app: everybody with their own login, on their own phone. */
    private function loginToTeam(User $user, array $data): JsonResponse
    {
        StaffPhone::claim($user, $data['device_id'], $data['device_name']);
        [, $token] = Device::signIn($user, Device::TEAM, $data['device_id'], $data['device_name']);
        $tenant = $this->context->tenant();

        return response()->json(['token' => $token, 'brand' => ['name' => $tenant->name, 'slug' => $tenant->slug, 'logo' => $tenant->logoUrl()],
            'user' => TeamController::person($user), 'manager' => app(TeamAccess::class)->isManager($user)], 201);
    }

    /** Frees the till for another device. */
    public function logout(Request $request): JsonResponse
    {
        $uuid = $this->device($request)->uuid;
        DB::transaction(function () use ($uuid) {
            Till::where('device_id', $uuid)->update(['device_id' => null]);
            Device::revoke($uuid);
        });

        return response()->json(['ok' => true]);
    }

    /** The shops this person may set the device up for, with their tills. */
    public function shops(Request $request): JsonResponse
    {
        $shops = $this->device($request)->user->accessibleShops();
        $tills = Till::whereIn('shop_id', $shops->modelKeys())->where('is_active', true)->orderBy('code')->get()->groupBy('shop_id');
        $open = Shift::whereIn('shop_id', $shops->modelKeys())->where('status', 'open')->pluck('till_id')->flip();
        $uuid = $this->device($request)->uuid;
        $isDemo = $this->context->tenant()->is_demo;

        return response()->json($shops->map(fn (Shop $shop) => [
            'id' => $shop->id, 'name' => $shop->name,
            'tills' => $tills->get($shop->id, collect())->map(fn (Till $till) => [
                'id' => $till->id, 'name' => $till->name, 'code' => $till->code, 'shift_open' => $open->has($till->id),
                // In the demo the next visitor simply takes over.
                'taken' => ! $isDemo && $till->device_id !== null && $till->device_id !== $uuid,
            ])->values(),
        ])->values());
    }

    public function linkTill(Request $request): JsonResponse
    {
        $data = $request->validate(['shop_id' => 'required|integer', 'till_id' => 'required|integer']);
        $device = $this->device($request);
        if ($device->shop_id !== null) {
            throw new PosException('This device already has a till. Sign out to choose another one.', 'already_linked', 409);
        }
        $shop = $this->shopFor($device, $data['shop_id']);
        $this->context->setShop($shop);
        DB::transaction(function () use ($data, $device, $shop) {
            Till::link($data['till_id'], $device->uuid, takeOver: $this->context->tenant()->is_demo);
            $device->update(['shop_id' => $shop->id]);
        });

        return response()->json(['ok' => true]);
    }

    /** For an app that works in a shop without a till: only the shops. */
    public function shopNames(Request $request): JsonResponse
    {
        return response()->json($this->device($request)->user->accessibleShops()->map(fn (Shop $shop) => ['id' => $shop->id, 'name' => $shop->name])->values());
    }

    public function linkShop(Request $request): JsonResponse
    {
        $data = $request->validate(['shop_id' => 'required|integer']);
        $device = $this->device($request);
        if ($device->shop_id !== null) {
            throw new PosException('This device already has a shop. Sign out to choose another one.', 'already_linked', 409);
        }
        $device->update(['shop_id' => $this->shopFor($device, $data['shop_id'])->id]);

        return response()->json(['ok' => true]);
    }

    /** The shop a device is being set up for, if the person who signed it in may use it. */
    private function shopFor(Device $device, int $id): Shop
    {
        $shop = Shop::findOrFail($id);
        if (! $shop->is_active || ! $device->user->canAccessShop($shop)) {
            throw new PosException('You have no access to this shop.', 'no_access', 403);
        }

        return $shop;
    }

    private function device(Request $request): Device
    {
        return $request->attributes->get('device');
    }
}
