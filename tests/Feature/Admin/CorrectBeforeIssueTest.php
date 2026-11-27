<?php

use App\Domain\Permits\FeeCalculator;
use App\Domain\Permits\ValidityRules;
use App\Enums\Permission;
use App\Enums\PermitStatus;
use App\Enums\Role;
use App\Models\Permit;
use App\Models\Role as RoleModel;
use App\Models\VehicleType;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * permits.update-registered and permits.delete-registered reach every stage
 * before a permit is issued (owner's decision, 2026-11-27): waiting for
 * review, in review, waiting for payment or to be issued, as well as drafts
 * and returned requests. An issued permit is never edited or deleted: it is
 * revoked or reissued.
 */

beforeEach(function () {
    Notification::fake();
    withFeeSchedule();
    $this->registrar = staffUser(Role::Registrar);
    $this->type = VehicleType::factory()->create();
    $this->otherType = VehicleType::factory()->create();
    $this->permit = registeredLetter()->permits()->with('vehicles')->orderBy('id')->firstOrFail();
});

/** @return array<string, mixed> */
function beforeIssuePayload(Permit $permit, string $reason = 'Corrected reason'): array
{
    $vehicle = $permit->vehicles->first();
    $rate = app(FeeCalculator::class)->rates($permit->permit_type, (int) $vehicle->vehicle_type_id, ValidityRules::today())[0];

    return [
        'permit_type' => $permit->permit_type->value,
        'reason' => $reason,
        'route' => '',
        'fee_schedule_id' => $rate['id'],
        'valid_from' => ValidityRules::today()->addDays(3)->toDateString(),
        'any_time' => true,
        'letter_number' => $permit->letter_number,
        'letter_date' => $permit->letter_date?->toDateString(),
        'vehicles' => [[
            'plate' => $vehicle->plate_raw,
            'vehicle_type_id' => $vehicle->vehicle_type_id,
            'owner_name' => $vehicle->owner_name ?? 'Owner',
        ]],
    ];
}

it('edits a request waiting for review, leaving it where it was', function (PermitStatus $status) {
    $this->permit->forceFill(['status' => $status])->save();

    $this->actingAs($this->registrar)->get(route('admin.permits.edit', $this->permit))->assertOk();

    $this->actingAs($this->registrar)
        ->put(route('admin.permits.update', $this->permit), beforeIssuePayload($this->permit))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success', __('permits.messages.corrected'));

    expect($this->permit->refresh()->reason)->toBe('Corrected reason')
        ->and($this->permit->status)->toBe($status);

    // It is not sent again: it is already with the Authority.
    $this->actingAs($this->registrar)
        ->get(route('admin.permits.show', $this->permit))
        ->assertInertia(fn (Assert $page) => $page->where('actions.update', true)->where('actions.submit', false)->where('actions.delete', true));
})->with([
    'waiting for review' => PermitStatus::Submitted,
    'in review' => PermitStatus::UnderReview,
]);

it('deletes a request at any stage before issue, keeping it in the record', function (PermitStatus $status) {
    $this->permit->forceFill(['status' => $status])->save();

    $this->actingAs($this->registrar)
        ->delete(route('admin.permits.destroy', $this->permit))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('admin.permits.index'));

    expect($this->permit->refresh()->status)->toBe(PermitStatus::Withdrawn);
})->with([
    'waiting for review' => PermitStatus::Submitted,
    'in review' => PermitStatus::UnderReview,
    'waiting for payment' => PermitStatus::AwaitingPayment,
    'payment being checked' => PermitStatus::PaymentSubmitted,
    'waiting to be issued' => PermitStatus::PaymentConfirmed,
]);

it('never edits or deletes an issued, refused or closed permit', function (PermitStatus $status) {
    $this->permit->forceFill(['status' => $status])->save();

    $this->actingAs($this->registrar)->get(route('admin.permits.edit', $this->permit))->assertForbidden();
    $this->actingAs($this->registrar)->delete(route('admin.permits.destroy', $this->permit))->assertForbidden();

    expect($this->permit->refresh()->status)->toBe($status);
})->with([
    'issued' => PermitStatus::Issued,
    'expired' => PermitStatus::Expired,
    'revoked' => PermitStatus::Revoked,
    'rejected' => PermitStatus::Rejected,
]);

it('needs its own permission for each: editing and deleting', function () {
    $this->permit->forceFill(['status' => PermitStatus::UnderReview])->save();

    $role = RoleModel::query()->create(['name' => 'desk', 'guard_name' => 'web', 'scope_type' => 'global']);
    $role->givePermissionTo(Permission::ViewReviewQueue->value, Permission::UpdateRegisteredPermits->value);
    $clerk = staffUser(Role::Registrar);
    $clerk->syncRoles([$role]);

    $this->actingAs($clerk)->get(route('admin.permits.edit', $this->permit))->assertOk();
    $this->actingAs($clerk)->delete(route('admin.permits.destroy', $this->permit))->assertForbidden();

    // The review page offers what this person may do.
    $this->actingAs($clerk)
        ->get(route('staff.permits.show', $this->permit))
        ->assertInertia(fn (Assert $page) => $page
            ->where('correction.edit', route('admin.permits.edit', $this->permit))
            ->where('correction.delete', false));

    $role->revokePermissionTo(Permission::UpdateRegisteredPermits->value);
    $role->givePermissionTo(Permission::DeleteRegisteredPermits->value);
    $clerk->refresh();

    $this->actingAs($clerk)->get(route('admin.permits.edit', $this->permit))->assertForbidden();
    $this->actingAs($clerk)
        ->get(route('staff.permits.show', $this->permit))
        ->assertInertia(fn (Assert $page) => $page->where('correction.edit', null)->where('correction.delete', true));

    $this->actingAs($clerk)->delete(route('admin.permits.destroy', $this->permit))->assertRedirect(route('admin.permits.index'));
    expect($this->permit->refresh()->status)->toBe(PermitStatus::Withdrawn);
});
