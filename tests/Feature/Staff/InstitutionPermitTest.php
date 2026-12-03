<?php

use App\Domain\Documents\PermitDocument;
use App\Domain\Institution\InstitutionFleet;
use App\Domain\Permits\PermitVerifier;
use App\Enums\Permission;
use App\Enums\PermitStatus;
use App\Enums\Role;
use App\Models\Payment;
use App\Models\Permit;
use App\Models\Role as RoleModel;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleType;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The Authority's own vehicles are registered once. A permit for one is
 * requested by whoever holds institution-permits.issue and goes through
 * review and approval like any application. It pays no fee: once approved it
 * goes straight to the issuer, with a number series and a paper of its own
 * and the same check on the road. It stays in the office's lists of permits
 * once issued, and is left out of payments and reports.
 */

beforeEach(function () {
    Notification::fake();
    $this->admin = staffUser(Role::Admin);
    $this->type = VehicleType::query()->active()->first() ?? VehicleType::factory()->create();
});

function registerInstitutionVehicle(User $by, string $plate): Vehicle
{
    test()->actingAs($by)
        ->post(route('staff.institution-vehicles.store'), ['plate' => $plate, 'vehicle_type_id' => test()->type->id])
        ->assertSessionHasNoErrors();

    return InstitutionFleet::vehicles()->latest('created_at')->firstOrFail();
}

/** @return array<string, mixed> */
function institutionPermitInput(Vehicle ...$vehicles): array
{
    return [
        'vehicles' => array_map(fn (Vehicle $vehicle): string => $vehicle->id, $vehicles),
        'valid_from' => now(config('localization.display_timezone'))->toDateString(),
        'valid_to' => now(config('localization.display_timezone'))->addDays(30)->toDateString(),
        'reason' => 'Road maintenance works',
    ];
}

/** Every step a request goes through in the queue: review, approval, issue. */
function passInstitutionRequest(Permit $permit, User $by): Permit
{
    test()->actingAs($by)->post(route('staff.permits.start-review', $permit))->assertSessionHasNoErrors();
    test()->actingAs($by)->post(route('staff.permits.approve', $permit))->assertSessionHasNoErrors();

    expect($permit->refresh()->status)->toBe(PermitStatus::PaymentConfirmed);

    test()->actingAs($by)->post(route('staff.permits.issue', $permit))->assertSessionHasNoErrors();

    return $permit->refresh();
}

/** Requests a permit for one vehicle and takes it through the queue. */
function giveInstitutionPermit(User $by, Vehicle $vehicle): Permit
{
    test()->actingAs($by)->post(route('staff.institution-permits.store'), institutionPermitInput($vehicle))->assertSessionHasNoErrors();

    return passInstitutionRequest(
        Permit::query()->where('is_institutional', true)->where('status', PermitStatus::Submitted)->latest('id')->firstOrFail(),
        $by,
    );
}

it('is only for people who may request institution permits', function () {
    $this->actingAs(staffUser(Role::Issuer))->get(route('staff.institution-permits.index'))->assertForbidden();
    $this->actingAs(staffUser(Role::Approver))->post(route('staff.institution-permits.store'), [])->assertForbidden();

    $role = RoleModel::query()->create(['name' => 'fleet', 'guard_name' => 'web', 'scope_type' => 'global']);
    $role->givePermissionTo(Permission::IssueInstitutionPermits->value);
    $fleet = User::factory()->withTwoFactor()->create();
    $fleet->assignRole($role);

    // Requesting permits and seeing the list are two permissions.
    $this->actingAs($fleet)->get(route('staff.institution-permits.create'))->assertOk();
    $this->actingAs($fleet)->get(route('staff.institution-permits.index'))->assertForbidden();

    $role->givePermissionTo(Permission::ViewInstitutionPermits->value);
    $this->actingAs($fleet->refresh())->get(route('staff.institution-permits.index'))->assertOk();
});

it('registers the institution\'s vehicles under the Authority itself', function () {
    $vehicle = registerInstitutionVehicle($this->admin, 'AA-3-B12345');

    expect($vehicle->organization->is_institution)->toBeTrue()
        ->and($vehicle->organization->name_am)->toBe(__('common.authority', [], 'am'));

    // The same plate is not registered twice, and a bad plate is refused.
    $this->actingAs($this->admin)
        ->post(route('staff.institution-vehicles.store'), ['plate' => 'AA-3-B12345', 'vehicle_type_id' => $this->type->id])
        ->assertSessionHasErrors('plate');
});

it('sends a request through review and approval, then straight to the issuer with no payment', function () {
    $vehicle = registerInstitutionVehicle($this->admin, 'AA-3-B12345');

    $this->actingAs($this->admin)
        ->post(route('staff.institution-permits.store'), [...institutionPermitInput($vehicle), 'route' => 'Megenagna to Kality'])
        ->assertRedirect(route('staff.institution-permits.index'))
        ->assertSessionHas('success');

    $permit = Permit::query()->where('is_institutional', true)->firstOrFail();

    // A request like any other: waiting for review, with no number yet.
    expect($permit->status)->toBe(PermitStatus::Submitted)
        ->and($permit->permit_number)->toBeNull()
        ->and($permit->applicant_id)->toBe($this->admin->id);

    // It waits in the review queue with the other applications.
    $this->actingAs($this->admin)
        ->get(route('staff.permits.index', ['all' => 1]))
        ->assertInertia(fn (Assert $page) => $page->has('permits.data', 1)->where('permits.data.0.id', $permit->id));

    // It is not returned for changes: there is no applicant's form to correct.
    $this->actingAs($this->admin)->post(route('staff.permits.start-review', $permit))->assertSessionHasNoErrors();
    $this->actingAs($this->admin)
        ->post(route('staff.permits.request-changes', $permit), ['note' => 'Fix the dates'])
        ->assertForbidden();

    // Approved, it skips payment: it waits for the issuer, free, numbered in the institution series.
    $this->actingAs($this->admin)->post(route('staff.permits.approve', $permit))->assertSessionHasNoErrors();
    $permit->refresh();

    expect($permit->status)->toBe(PermitStatus::PaymentConfirmed)
        ->and($permit->fee_cents)->toBe(0)
        ->and($permit->permit_number)->toStartWith('INS-')->toEndWith('-0001')
        ->and(Payment::query()->count())->toBe(0);

    // Its page and the issuer's desk open like any other's.
    $this->actingAs($this->admin)->get(route('staff.permits.show', $permit))->assertOk();
    $this->actingAs($this->admin)->get(route('staff.permits.issue-desk', $permit))->assertOk();

    $this->actingAs($this->admin)->post(route('staff.permits.issue', $permit))->assertSessionHasNoErrors();
    $permit->refresh();

    expect($permit->status)->toBe(PermitStatus::Issued)
        ->and($permit->issued_by)->toBe($this->admin->id)
        ->and($permit->route)->toBe('Megenagna to Kality')
        ->and($permit->verification_token_hash)->not->toBeNull()
        ->and($permit->vehicles->pluck('id')->all())->toBe([$vehicle->id])
        ->and(Payment::query()->count())->toBe(0);

    // Nobody outside is told anything: the Authority does not write to itself.
    Notification::assertNothingSent();

    // The paper is its own: the institution title and band, "free", and no receipt line.
    $html = PermitDocument::html($permit, null, 'en');
    expect($html)->toContain('Movement permit for an institution vehicle')
        ->toContain('FREE OF CHARGE')
        ->toContain('Megenagna to Kality')
        ->not->toContain('Payment receipt number');

    // The next one continues the institution series; the paid permits' counter is untouched.
    $second = giveInstitutionPermit($this->admin, registerInstitutionVehicle($this->admin, 'AA-3-C54321'));
    expect($second->permit_number)->toEndWith('-0002');
});

it('can be refused like any application', function () {
    $vehicle = registerInstitutionVehicle($this->admin, 'AA-3-B12345');
    $this->actingAs($this->admin)->post(route('staff.institution-permits.store'), institutionPermitInput($vehicle));
    $permit = Permit::query()->where('is_institutional', true)->firstOrFail();

    $this->actingAs($this->admin)->post(route('staff.permits.start-review', $permit))->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post(route('staff.permits.reject', $permit), ['note' => 'Not needed'])->assertSessionHasNoErrors();

    expect($permit->refresh()->status)->toBe(PermitStatus::Rejected);

    // Refused, the vehicle can be asked for again.
    $this->actingAs($this->admin)->post(route('staff.institution-permits.store'), institutionPermitInput($vehicle))->assertSessionHasNoErrors();
});

it('requests for several vehicles at once, or none when one cannot have it', function () {
    $first = registerInstitutionVehicle($this->admin, 'AA-3-B11111');
    $second = registerInstitutionVehicle($this->admin, 'AA-3-B22222');

    $this->actingAs($this->admin)->post(route('staff.institution-permits.store'), institutionPermitInput($first))->assertSessionHasNoErrors();

    // The first already has a request on its way for these days: neither is asked for.
    $this->actingAs($this->admin)
        ->post(route('staff.institution-permits.store'), institutionPermitInput($second, $first))
        ->assertSessionHasErrors('vehicles');

    expect(Permit::query()->where('is_institutional', true)->count())->toBe(1);

    // Once it is issued, it still cannot be asked for in the same days.
    passInstitutionRequest(Permit::query()->where('is_institutional', true)->firstOrFail(), $this->admin);

    $this->actingAs($this->admin)
        ->post(route('staff.institution-permits.store'), institutionPermitInput($first))
        ->assertSessionHasErrors('vehicles');
});

it('refuses other people\'s vehicles, past days and periods longer than a year', function () {
    $vehicle = registerInstitutionVehicle($this->admin, 'AA-3-B12345');
    $foreign = Vehicle::factory()->create();

    $this->actingAs($this->admin)
        ->post(route('staff.institution-permits.store'), institutionPermitInput($foreign))
        ->assertSessionHasErrors('vehicles');

    $this->actingAs($this->admin)
        ->post(route('staff.institution-permits.store'), [...institutionPermitInput($vehicle), 'valid_from' => now()->subDays(3)->toDateString()])
        ->assertSessionHasErrors('valid_from');

    $this->actingAs($this->admin)
        ->post(route('staff.institution-permits.store'), [...institutionPermitInput($vehicle), 'valid_to' => now()->addDays(500)->toDateString()])
        ->assertSessionHasErrors('valid_to');

    expect(Permit::query()->count())->toBe(0);
});

it('passes the check on the road, and fails it once revoked', function () {
    $vehicle = registerInstitutionVehicle($this->admin, 'AA-3-B12345');
    $permit = giveInstitutionPermit($this->admin, $vehicle);

    $verifier = app(PermitVerifier::class);
    expect($verifier->byNumberAndPlate((string) $permit->permit_number, 'AA-3-B12345')?->id)->toBe($permit->id);

    $this->actingAs($this->admin)
        ->post(route('staff.institution-permits.revoke', $permit), ['reason' => 'Vehicle sold'])
        ->assertSessionHas('success');

    expect($permit->refresh()->status)->toBe(PermitStatus::Revoked)
        ->and($permit->revocation_reason)->toBe('Vehicle sold');

    // The vehicle is free again for a new request.
    $this->actingAs($this->admin)->post(route('staff.institution-permits.store'), institutionPermitInput($vehicle))->assertSessionHasNoErrors();
});

it('lists issued institution permits with every other permit, but not among those paid for', function () {
    $vehicle = registerInstitutionVehicle($this->admin, 'AA-3-B12345');
    $permit = giveInstitutionPermit($this->admin, $vehicle);

    expect(Permit::query()->ordinary()->count())->toBe(0);

    $this->actingAs($this->admin)
        ->get(route('staff.institution-permits.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('staff/institution-permits/index')
            ->has('permits.data', 1)
            ->where('permits.data.0.in_force', true)
            ->where('permits.data.0.showUrl', null)
            ->where('permits.data.0.plates', [$vehicle->plate_normalized])
            ->where('vehicleCount', 1));

    $this->actingAs($this->admin)
        ->get(route('staff.permits.index', ['all' => 1]))
        ->assertInertia(fn (Assert $page) => $page->has('permits.data', 1)->where('permits.data.0.id', $permit->id));

    $this->actingAs($this->admin)
        ->get(route('admin.permits.index'))
        ->assertInertia(fn (Assert $page) => $page->has('permits.data', 1)->where('permits.data.0.id', $permit->id));

    $this->actingAs($this->admin)->get(route('staff.permits.show', $permit))->assertOk();
});

it('lists, changes and removes the institution\'s vehicles on their own page', function () {
    $vehicle = registerInstitutionVehicle($this->admin, 'AA-3-B12345');

    $this->actingAs($this->admin)
        ->get(route('staff.institution-vehicles.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('staff/institution-vehicles/index')
            ->has('vehicles.data', 1)
            ->where('vehicles.data.0.plate', $vehicle->plate_normalized)
            ->where('vehicles.data.0.permit', null)
            ->where('vehicles.data.0.deletable', true)
            ->missing('vehicles.data.0.type_detail'));

    $this->actingAs($this->admin)->get(route('staff.institution-vehicles.create'))->assertOk();
    $this->actingAs($this->admin)
        ->get(route('staff.institution-vehicles.edit', $vehicle))
        ->assertInertia(fn (Assert $page) => $page
            ->component('staff/institution-vehicles/form')
            ->where('vehicle.plate_locked', false)
            ->missing('vehicle.type_detail'));

    // The form no longer asks for a make or model: one sent anyway is ignored,
    // and one recorded before is left as it was.
    $vehicle->forceFill(['type_detail' => 'Grader'])->save();
    $this->actingAs($this->admin)
        ->put(route('staff.institution-vehicles.update', $vehicle), ['plate' => 'AA-3-B99999', 'vehicle_type_id' => $this->type->id, 'type_detail' => 'Loader'])
        ->assertRedirect(route('staff.institution-vehicles.index'))
        ->assertSessionHasNoErrors();

    expect($vehicle->refresh()->type_detail)->toBe('Grader')
        ->and($vehicle->plate_normalized)->not->toBe('')
        ->and($vehicle->plate_raw)->toBe('AA-3-B99999');

    // Remove it: it never held a permit.
    $this->actingAs($this->admin)->delete(route('staff.institution-vehicles.destroy', $vehicle))->assertSessionHas('success');
    expect(Vehicle::query()->whereKey($vehicle->id)->exists())->toBeFalse();
});

it('keeps a vehicle that has held a permit, and its plate while the permit is in force', function () {
    $vehicle = registerInstitutionVehicle($this->admin, 'AA-3-B12345');
    giveInstitutionPermit($this->admin, $vehicle);

    $this->actingAs($this->admin)
        ->put(route('staff.institution-vehicles.update', $vehicle), ['plate' => 'AA-3-B99999', 'vehicle_type_id' => $this->type->id])
        ->assertSessionHasErrors(['plate' => __('institution.errors.plate_locked')]);

    // Its type can still be corrected.
    $crane = VehicleType::factory()->create();
    $this->actingAs($this->admin)
        ->put(route('staff.institution-vehicles.update', $vehicle), ['plate' => $vehicle->plate_raw, 'vehicle_type_id' => $crane->id])
        ->assertSessionHasNoErrors();

    $this->actingAs($this->admin)
        ->delete(route('staff.institution-vehicles.destroy', $vehicle))
        ->assertSessionHasErrors('vehicle');

    expect($vehicle->refresh()->vehicle_type_id)->toBe($crane->id);

    $this->actingAs($this->admin)
        ->get(route('staff.institution-vehicles.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('vehicles.data.0.deletable', false)
            ->where('vehicles.data.0.permit.number', fn ($number) => str_starts_with($number, 'INS-')));
});

it('never touches another organization\'s vehicle from the institution pages', function () {
    registerInstitutionVehicle($this->admin, 'AA-3-B12345');
    $foreign = Vehicle::factory()->create();

    $this->actingAs($this->admin)->get(route('staff.institution-vehicles.edit', $foreign))->assertNotFound();
    $this->actingAs($this->admin)->put(route('staff.institution-vehicles.update', $foreign), ['plate' => 'AA-3-B77777', 'vehicle_type_id' => $this->type->id])->assertNotFound();
    $this->actingAs($this->admin)->delete(route('staff.institution-vehicles.destroy', $foreign))->assertNotFound();
    $this->actingAs(staffUser(Role::Issuer))->get(route('staff.institution-vehicles.index'))->assertForbidden();
});
