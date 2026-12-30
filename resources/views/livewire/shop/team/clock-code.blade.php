<?php

use App\Livewire\Concerns\ManagesTeam;
use App\Models\{AttendanceSite, StaffPhone, User};
use App\Services\Team\{StaffRequests, TeamAccess};
use App\Support\QrCode;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Title('Clock-in code')] class extends Component
{
    use ManagesTeam;

    /** @var array<string, mixed> */
    public array $form = [];

    public function mount(): void
    {
        $site = AttendanceSite::of($this->shop());
        [$latitude, $longitude] = $site->position() ?? ['', ''];
        $this->form = ['latitude' => (string) $latitude, 'longitude' => (string) $longitude, 'radius' => (string) $site->radius, 'late_after' => (string) $site->late_after];
    }

    public function with(TeamAccess $access): array
    {
        $people = $access->staffOf($this->shop())->get();
        $site = AttendanceSite::of($this->shop());

        return ['site' => $site, 'svg' => QrCode::svg($site->url(), 'QR code for attendance'), 'people' => $people, 'access' => $access, 'viewer' => $this->me(), 'phones' => StaffPhone::whereIn('user_id', $people->modelKeys())->get()->keyBy('user_id')];
    }

    public function save(): void
    {
        $data = $this->validate(AttendanceSite::rules('form.'), [], ['form.latitude' => 'latitude', 'form.longitude' => 'longitude', 'form.radius' => 'distance', 'form.late_after' => 'minutes']);
        AttendanceSite::of($this->shop())->update($data['form']);
        $this->toast('Saved.');
    }

    public function newCode(): void
    {
        AttendanceSite::of($this->shop())->update(['code' => AttendanceSite::newCode()]);
        $this->toast('The new code works now. Print it and write the NFC stickers again.');
    }

    public function forgetPhone(int $id, StaffRequests $requests, TeamAccess $access): void
    {
        $this->attempt(fn () => $requests->forgetPhone($this->me(), $access->personAt($this->shop(), $id)), 'The next phone they sign in on becomes theirs.');
    }
}; ?>

<div>
    <x-ui.header title="Clock-in code" parent="Team" />
    <div class="row">
        <div class="col-xl-5">
            <div class="card">
                <div class="card-header"><h5 class="card-title mb-0">QR code and NFC sticker</h5></div>
                <div class="card-body text-center">
                    <div class="border rounded mx-auto mb-3" style="max-width: 240px">{!! $svg !!}</div>
                    <p class="text-muted">Hang this up where people come in. They scan it with the Fryline Attendance app. NFC stickers with the same code are written in the app, under "Branch code".</p>
                    <a class="btn btn-primary" href="{{ route('shop.clock-code.print') }}" target="_blank" rel="noopener"><i class="ri-printer-line me-1"></i>Print</a>
                    <button type="button" class="btn btn-light-warning" x-data x-on:click="$confirm('The printed code and all NFC stickers of this branch stop working at once.', () => $wire.newCode(), { title: 'Make a new code?', button: 'New code' })">New code</button>
                </div>
            </div>
        </div>
        <div class="col-xl-7">
            <form class="card" wire:submit="save" x-data="{ busy: false, note: '', find() {
                if (! navigator.geolocation) { this.note = 'This browser cannot tell where it is.'; return }
                this.busy = true; this.note = '';
                navigator.geolocation.getCurrentPosition(
                    at => { this.busy = false; $wire.form.latitude = at.coords.latitude.toFixed(6); $wire.form.longitude = at.coords.longitude.toFixed(6); this.note = `Found, exact to about ${Math.round(at.coords.accuracy)} metres. Now save it.${at.coords.accuracy > 100 ? ' That is not very exact. Better do this on a phone.' : ''}` },
                    () => { this.busy = false; this.note = 'The browser did not give the position. Allow it, or do this in the app.' }, { enableHighAccuracy: true, timeout: 20000 })
            } }">
                <div class="card-header"><h5 class="card-title mb-0">Where the branch is</h5></div>
                <div class="card-body">
                    @if ($site->position() === null) <div class="alert alert-warning">There is no position yet, so nobody's location is checked.</div>
                    @elseif ($site->isFromAddress()) <div class="alert alert-info">This position only comes from the postcode. Set it at the shop to make the check exact.</div> @endif
                    <div class="row">
                        <x-ui.input col="col-sm-6 mb-4" label="Latitude" model="form.latitude" inputmode="decimal" required />
                        <x-ui.input col="col-sm-6 mb-4" label="Longitude" model="form.longitude" inputmode="decimal" required />
                    </div>
                    <div class="mb-4"><button type="button" class="btn btn-light" x-on:click="find()" x-bind:disabled="busy"><i class="ri-map-pin-line me-1"></i>I am at the shop, use my position</button><div class="form-text" x-text="note"></div></div>
                    <div class="row">
                        <x-ui.input col="col-sm-6 mb-4" label="How far away is still fine" model="form.radius" suffix="metres" inputmode="numeric" hint="Phones are less exact indoors. 150 is a good start." required />
                        <x-ui.input col="col-sm-6 mb-4" label="Late after" model="form.late_after" suffix="minutes" inputmode="numeric" required />
                    </div>
                    <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Save</button>
                </div>
            </form>
            <x-ui.table title="Phones" :rows="$people" empty="Nobody works at this branch yet.">
                <x-slot:head><th>Name</th><th>Phone</th><th></th></x-slot:head>
                @foreach ($people as $user)
                    @php($phone = $phones->get($user->id))
                    <tr wire:key="phone-{{ $user->id }}">
                        <td class="fw-medium">{{ $user->name }}<div class="text-muted fs-12 fw-normal">{{ $user->role->label() }}</div></td>
                        <td>@if ($phone?->uuid) {{ $phone->name }}<div class="text-muted fs-12">Since {{ local_time($phone->since, 'j M Y') }}</div> @else <span class="text-muted">Has not signed in yet</span> @endif</td>
                        <td class="text-end">@if ($phone?->uuid && $access->canDecide($viewer, $user)) <x-ui.action icon="ri-link-unlink" color="warning" label="Remove phone" x-on:click="$confirm('It is signed out, and the next phone they sign in on becomes theirs. Use this for a lost phone.', () => $wire.forgetPhone({{ $user->id }}), { button: 'Remove' })" /> @endif</td>
                    </tr>
                @endforeach
            </x-ui.table>
        </div>
    </div>
</div>
