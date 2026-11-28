<?php

use App\Enums\Permission;
use App\Enums\PermitStatus;
use App\Enums\Role;
use App\Models\Permit;
use App\Models\Role as RoleModel;
use App\Models\VehicleType;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Every request waiting for a decision goes straight to every Reviewer of its
 * branch: nobody chooses Reviewers or sends it to them first. A Reviewer may
 * record an opinion; the person who decides may approve, refuse or return the
 * vehicles whether or not an opinion was recorded. Who may do what is decided
 * by permissions alone.
 */

beforeEach(function () {
    Notification::fake();
    withFeeSchedule();
    $this->registrar = staffUser(Role::Registrar);
    $this->type = VehicleType::factory()->create();
    $this->otherType = VehicleType::factory()->create();

    // Reviewers here give opinions only: the deciding permission is the Approver's.
    RoleModel::findByName(Role::Reviewer->value)->revokePermissionTo(Permission::ApprovePermits->value);

    $this->letter = registeredLetter();
    $this->permits = $this->letter->permits()->orderBy('id')->get();
    $this->approver = staffUser(Role::Approver);
    $this->reviewer = staffUser(Role::Reviewer);
    $this->otherReviewer = staffUser(Role::Reviewer);
});

it('puts every new request in every reviewer\'s queue without being sent', function () {
    $approverRows = 0;
    $this->actingAs($this->approver)
        ->get(route('staff.permits.index'))
        ->assertInertia(function (Assert $page) use (&$approverRows) {
            $approverRows = count($page->toArray()['props']['permits']['data']);
        });

    expect($approverRows)->toBeGreaterThan(0);

    foreach ([$this->reviewer, $this->otherReviewer] as $reviewer) {
        $this->actingAs($reviewer)
            ->get(route('staff.permits.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('permits.data', $approverRows)
                // The letter is one row that opens its page, as for the person who decides.
                ->where('letterPayments', fn ($rows) => collect($rows)->first()['url'] === route('letters.show', $this->letter)
                    && collect($rows)->first()['stage'] === 'review'
                    && collect($rows)->first()['vehicles'] === $this->permits->count()));
    }
});

it('lets every reviewer give an opinion on every waiting vehicle', function () {
    $all = $this->permits->pluck('id')->sort()->values()->all();

    foreach ([$this->reviewer, $this->otherReviewer] as $reviewer) {
        $this->actingAs($reviewer)
            ->get(route('letters.show', $this->letter))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('can.recommend', true)
                ->where('can.decide', false)
                ->missing('can.sendForReview')
                ->missing('reviewers')
                ->where('reviewable', fn ($ids) => collect($ids)->sort()->values()->all() === $all));
    }

    $this->actingAs($this->reviewer)
        ->post(route('letters.recommend', $this->letter), ['permits' => [$this->permits[0]->id], 'recommendation' => 'reject', 'note' => 'The route crosses the centre.'])
        ->assertSessionHasNoErrors();

    $this->actingAs($this->otherReviewer)
        ->post(route('letters.recommend', $this->letter), ['permits' => [$this->permits[1]->id], 'recommendation' => 'approve', 'note' => 'Looks fine.'])
        ->assertSessionHasNoErrors();

    // The person who decides sees every opinion recorded.
    $this->actingAs($this->approver)
        ->get(route('letters.show', $this->letter))
        ->assertInertia(fn (Assert $page) => $page
            ->where('can.decide', true)
            ->has('review.opinions', 2)
            ->missing('review.sent')
            ->where('review.opinions', fn ($opinions) => collect($opinions)->pluck('reviewer')->sort()->values()->all()
                === collect([$this->reviewer->name, $this->otherReviewer->name])->sort()->values()->all()));
});

it('lets the person who decides approve without any opinion', function () {
    $this->actingAs($this->approver)
        ->get(route('letters.show', $this->letter))
        ->assertInertia(fn (Assert $page) => $page
            ->where('can.decide', true)
            ->where('review.opinions', []));

    // Nobody has given an opinion; the approver approves anyway, straight from "submitted".
    $this->actingAs($this->approver)
        ->post(route('letters.approve', $this->letter), ['permits' => $this->permits->pluck('id')->all()])
        ->assertSessionHasNoErrors();

    expect(Permit::query()->pluck('status')->unique()->all())->toBe([PermitStatus::AwaitingPayment]);
});

it('lets the person who decides approve after an opinion, whatever it says', function () {
    $this->actingAs($this->reviewer)
        ->post(route('letters.recommend', $this->letter), ['permits' => $this->permits->pluck('id')->all(), 'recommendation' => 'reject', 'note' => 'Too many vehicles at once.'])
        ->assertSessionHasNoErrors();

    $this->actingAs($this->approver)
        ->post(route('letters.approve', $this->letter), ['permits' => $this->permits->pluck('id')->all()])
        ->assertSessionHasNoErrors();

    expect(Permit::query()->pluck('status')->unique()->all())->toBe([PermitStatus::AwaitingPayment]);
});

it('keeps the decision with whoever holds permits.approve', function () {
    $this->actingAs($this->reviewer)
        ->post(route('letters.approve', $this->letter), ['permits' => [$this->permits[0]->id]])
        ->assertForbidden();

    expect($this->permits[0]->fresh()->status->isAwaitingReview())->toBeTrue();
});

it('no longer has a send-for-review step', function () {
    $this->actingAs($this->approver)
        ->post('/letters/'.$this->letter->id.'/send-for-review', [
            'permits' => [$this->permits[0]->id],
            'reviewers' => [$this->reviewer->id],
        ])
        ->assertNotFound();

    expect(Route::has('letters.send-for-review'))->toBeFalse();
});
