<?php

use App\Actions\Permits\SubmitPermit;
use App\Domain\Institution\InstitutionFleet;
use App\Domain\Permits\FeeCalculator;
use App\Domain\Permits\ValidityRules;
use App\Enums\PermitStatus;
use App\Enums\Role;
use App\Exceptions\PermitRuleViolation;
use App\Models\FeeSchedule;
use App\Models\Organization;
use App\Models\Permit;
use App\Models\PermitStatusTransition;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleType;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The office's one-page form, as the paper form: the person, the
 * organization, the vehicle and trailers, and the permit — saved together.
 */

beforeEach(function () {
    Notification::fake();
    // Registering or submitting a permit needs a fee in the schedule.
    withFeeSchedule();
    $this->registrar = staffUser(Role::Registrar);
    $this->type = VehicleType::factory()->create();
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function onePageForm(array $overrides = []): array
{
    $today = ValidityRules::today();
    $type = VehicleType::query()->value('id');

    return withFeeRate([
        'contact_name' => 'Abebe Kebede',
        'contact_email' => 'abebe@example.test',
        'locale' => 'am',
        'name_am' => 'አበበ የጭነት ማጓጓዣ',
        'name_en' => 'Abebe Freight',
        'tin' => '0012345678',
        'phone' => '0911223344',
        'email' => 'office@abebe.test',
        'address' => 'Bole, Addis Ababa',
        'apply' => true,
        'submit' => true,
        'vehicles' => [
            ['plate' => 'ኢት-03-40134', 'vehicle_type_id' => $type, 'owner_name' => 'አበበ ከበደ'],
            ['plate' => 'ኢት-03-40135', 'vehicle_type_id' => $type, 'owner_name' => 'አበበ ከበደ'],
            ['plate' => '', 'vehicle_type_id' => '', 'owner_name' => ''],
        ],
        'permit_type' => 'full_day',
        'valid_from' => $today->addDays(3)->toDateString(),
        'reason' => 'የግንባታ ዕቃ ማጓጓዝ',
        ...letterFields(),
        ...$overrides,
    ]);
}

it('offers the vehicle types, plate regions and limits', function () {
    $this->actingAs($this->registrar)
        ->get(route('admin.permits.create'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/permits/create')
            ->has('vehicleTypes', 1)
            ->has('plateRegions')
            ->where('limits.max_trailers', (int) config('permits.max_trailers')));
});

it('registers the person, the organization, the vehicles and submits the permit in one step', function () {
    $response = $this->actingAs($this->registrar)
        ->post(route('admin.permits.store'), onePageForm())
        ->assertSessionHasNoErrors();

    $user = User::query()->where('email', 'abebe@example.test')->sole();
    $permit = Permit::query()->with('vehicles')->sole();

    $response->assertRedirect(route('admin.permits.show', $permit));

    expect($user->organization_id)->toBe(Organization::query()->sole()->id)
        ->and(Vehicle::query()->where('organization_id', $user->organization_id)->count())->toBe(2)
        ->and($permit->applicant_id)->toBe($user->id)
        ->and($permit->status)->toBe(PermitStatus::Submitted)
        ->and($permit->vehicles->pluck('plate_normalized')->sort()->values()->all())->toHaveCount(2)
        ->and(PermitStatusTransition::query()->where('permit_id', $permit->id)->pluck('actor_id')->unique()->all())->toBe([$this->registrar->id]);

    // The account is a record only: no password link.
    Notification::assertNothingSentTo($user);
});

it('registers a vehicle whose identifier is not a regional plate', function () {
    $form = onePageForm();
    $form['vehicles'][0]['plate'] = 'ሌላ-መከ 5678';
    $form['vehicles'][1]['plate'] = 'ሌላ-መከ-5678';

    // One vehicle however it is typed: the second row is the same vehicle.
    $this->actingAs($this->registrar)
        ->post(route('admin.permits.store'), $form)
        ->assertSessionHasErrors('vehicles.1.plate');

    $form['vehicles'][1]['plate'] = 'ሌላ-LZZ5ELND8JA123456';

    $this->actingAs($this->registrar)
        ->post(route('admin.permits.store'), $form)
        ->assertSessionHasNoErrors();

    expect(Vehicle::query()->orderBy('plate_normalized')->pluck('region_code', 'plate_normalized')->all())
        ->toBe(['LZZ5ELND8JA123456' => 'ሌላ', 'መከ5678' => 'ሌላ']);
});

describe('the Authority\'s own vehicles', function () {
    beforeEach(function () {
        $this->admin = staffUser(Role::Admin);
    });

    /** The form, filled in for the Authority itself. */
    function ownVehiclesForm(User $by, array $overrides = []): array
    {
        return onePageForm(['applicant_id' => InstitutionFleet::applicantFor($by)->id, ...$overrides]);
    }

    it('offers the Authority itself to whoever registers requests, as an option of its own', function () {
        $this->actingAs($this->registrar)
            ->get(route('admin.permits.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('institution.id', InstitutionFleet::applicantFor($this->registrar)->id)
                ->where('institution.organization', InstitutionFleet::organization()->localizedName(app()->getLocale())));

        // One record, however often the form is opened.
        $this->actingAs($this->admin)->get(route('admin.permits.create'))->assertOk();
        expect(User::query()->where('organization_id', InstitutionFleet::organization()->id)->count())->toBe(1);

        // It is not among the organizations found with the lookup.
        $this->actingAs($this->registrar)
            ->getJson(route('admin.permits.organizations', ['search' => InstitutionFleet::organization()->name_am]))
            ->assertJsonCount(0, 'data');

        $this->actingAs($this->registrar)
            ->post(route('admin.permits.store'), ownVehiclesForm($this->registrar))
            ->assertSessionHasNoErrors();

        expect(Permit::query()->sole()->is_institutional)->toBeTrue();
    });

    it('takes them through every step of the form and the queue, without the fee', function () {
        $this->actingAs($this->admin)
            ->post(route('admin.permits.store'), ownVehiclesForm($this->admin))
            ->assertSessionHasNoErrors();

        $permit = Permit::query()->with('vehicles')->sole();

        expect($permit->is_institutional)->toBeTrue()
            ->and($permit->status)->toBe(PermitStatus::Submitted)
            ->and($permit->organization_id)->toBe(InstitutionFleet::organization()->id)
            ->and($permit->letter_number)->not->toBeNull()
            ->and($permit->vehicles)->toHaveCount(2)
            ->and(InstitutionFleet::vehicles()->count())->toBe(2);

        // The request is opened and listed as any request registered at the office.
        $this->actingAs($this->admin)->get(route('admin.permits.show', $permit))->assertOk();
        $this->actingAs($this->admin)->get(route('admin.permits.index'))
            ->assertInertia(fn (Assert $page) => $page->where('permits.data.0.id', $permit->id));

        $this->actingAs($this->admin)->post(route('staff.permits.start-review', $permit))->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('staff.permits.approve', $permit))->assertSessionHasNoErrors();

        // Approved, it waits for the issuer, not for payment.
        expect($permit->refresh()->status)->toBe(PermitStatus::PaymentConfirmed)
            ->and($permit->fee_cents)->toBe(0)
            // Numbered in the same series as every permit.
            ->and($permit->permit_number)->not->toBeNull()
            ->and($permit->permit_number)->not->toStartWith('INS-');

        $this->actingAs($this->admin)->post(route('staff.permits.issue', $permit))->assertSessionHasNoErrors();

        expect($permit->refresh()->status)->toBe(PermitStatus::Issued);

        // Issued, it is still in the list, and opens.
        $this->actingAs($this->admin)->get(route('admin.permits.index'))
            ->assertInertia(fn (Assert $page) => $page->has('permits.data', 1)->where('permits.data.0.id', $permit->id));
        $this->actingAs($this->admin)->get(route('staff.permits.show', $permit))->assertOk();
    });

    it('can be returned for changes, as it has a form to correct', function () {
        $this->actingAs($this->admin)
            ->post(route('admin.permits.store'), ownVehiclesForm($this->admin))
            ->assertSessionHasNoErrors();

        $permit = Permit::query()->sole();

        $this->actingAs($this->admin)->post(route('staff.permits.start-review', $permit))->assertSessionHasNoErrors();
        $this->actingAs($this->admin)
            ->post(route('staff.permits.request-changes', $permit), ['note' => 'Fix the dates'])
            ->assertSessionHasNoErrors();

        expect($permit->refresh()->status)->toBe(PermitStatus::ChangesRequested);

        $this->actingAs($this->admin)->get(route('admin.permits.edit', $permit))->assertOk();
    });

    it('is sent for review whatever the fee schedule says, as it pays nothing', function () {
        $this->actingAs($this->admin)
            ->post(route('admin.permits.store'), ownVehiclesForm($this->admin))
            ->assertSessionHasNoErrors();

        $permit = Permit::query()->sole();
        $permit->forceFill(['status' => PermitStatus::Draft, 'submitted_at' => null])->save();

        FeeSchedule::query()->delete();
        FeeCalculator::forgetCache();

        app(SubmitPermit::class)->handle($permit, $permit->applicant);

        expect($permit->refresh()->status)->toBe(PermitStatus::Submitted);

        // Any other request still waits for its fee.
        $permit->forceFill(['status' => PermitStatus::Draft, 'is_institutional' => false])->save();

        expect(fn () => app(SubmitPermit::class)->handle($permit, $permit->applicant))
            ->toThrow(fn (PermitRuleViolation $e) => expect($e->rule)->toBe('fee_not_set_for_registration'));
    });
});

it('records the organization asking as the owner of its vehicles', function () {
    $form = onePageForm();
    unset($form['vehicles'][0]['owner_name'], $form['vehicles'][1]['owner_name']);

    $this->actingAs($this->registrar)
        ->post(route('admin.permits.store'), $form)
        ->assertSessionHasNoErrors();

    expect(Vehicle::query()->pluck('owner_name')->unique()->all())->toBe(['አበበ የጭነት ማጓጓዣ']);
});

it('always sends the request for a decision: the office keeps no drafts', function () {
    $this->actingAs($this->registrar)
        ->post(route('admin.permits.store'), onePageForm(['submit' => false]))
        ->assertSessionHasNoErrors();

    expect(Permit::query()->sole()->status)->toBe(PermitStatus::Submitted);
});

it('refuses a permit the fee schedule has no fee for, saving nothing', function () {
    FeeSchedule::query()->delete();
    FeeCalculator::forgetCache();

    $this->actingAs($this->registrar)
        ->post(route('admin.permits.store'), onePageForm())
        ->assertSessionHasErrors(['permit_type' => __('permits.errors.fee_not_set_for_registration')]);

    expect(Permit::query()->count())->toBe(0)
        ->and(User::query()->where('email', 'abebe@example.test')->exists())->toBeFalse();
});

it('registers only the person when the permit part is off', function () {
    $this->actingAs($this->registrar)
        ->post(route('admin.permits.store'), onePageForm(['apply' => false, 'vehicles' => [], 'permit_type' => '']))
        ->assertSessionHasNoErrors();

    expect(User::query()->where('email', 'abebe@example.test')->exists())->toBeTrue()
        ->and(Vehicle::query()->count())->toBe(0)
        ->and(Permit::query()->count())->toBe(0);
});

it('saves nothing when a part is wrong', function (array $overrides, string $field) {
    Vehicle::factory()->withPlate('ኢት-03-77777')->create();

    $this->actingAs($this->registrar)
        ->post(route('admin.permits.store'), onePageForm($overrides))
        ->assertSessionHasErrors($field);

    expect(User::query()->where('email', 'abebe@example.test')->exists())->toBeFalse()
        ->and(Organization::query()->where('tin', '0012345678')->exists())->toBeFalse()
        ->and(Permit::query()->count())->toBe(0);
})->with([
    'no vehicle' => [['vehicles' => []], 'vehicles'],
    'malformed plate' => [['vehicles' => [['plate' => 'xyz', 'vehicle_type_id' => 1, 'owner_name' => 'A']]], 'vehicles.0.plate'],
    'plate already registered' => [['vehicles' => [['plate' => 'ኢት-03-77777', 'vehicle_type_id' => 1, 'owner_name' => 'A']]], 'vehicles.0.plate'],
    'same plate twice' => [['vehicles' => [
        ['plate' => 'ኢት-03-40134', 'vehicle_type_id' => 1, 'owner_name' => 'A'],
        ['plate' => 'ኢት-03-40134', 'vehicle_type_id' => 1, 'owner_name' => 'A'],
    ]], 'vehicles.1.plate'],
    'no permit type' => [['permit_type' => ''], 'permit_type'],
    'starts in the past' => [['valid_from' => '2020-01-01'], 'valid_from'],
    'no reason' => [['reason' => ''], 'reason'],
]);

it('accepts at most the allowed number of trailers', function () {
    $type = VehicleType::query()->value('id');
    $rows = array_map(fn (int $n): array => ['plate' => 'ኢት-03-5000'.$n, 'vehicle_type_id' => $type, 'owner_name' => 'A'], range(1, 2 + (int) config('permits.max_trailers')));

    $this->actingAs($this->registrar)
        ->post(route('admin.permits.store'), onePageForm(['vehicles' => $rows]))
        ->assertSessionHasErrors('vehicles');
});

/*
 * A new request of an organization already on record (Permits › Add new,
 * "Already registered"): filed under the same applicant, with no second
 * account and no second copy of a vehicle the organization already has.
 */

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function existingForm(User $applicant, array $overrides = []): array
{
    $form = onePageForm(['applicant_id' => $applicant->id, ...$overrides]);

    // The person and the organization are not typed again.
    foreach (['contact_name', 'contact_email', 'locale', 'name_am', 'name_en', 'tin', 'phone', 'email', 'address'] as $field) {
        unset($form[$field]);
    }

    return $form;
}

it('files a new request for an organization on record, reusing its vehicles by plate', function () {
    $applicant = applicantWithOrganization();
    $known = Vehicle::factory()->for($applicant->organization)->withPlate('ኢት-03-40134')->create();

    $response = $this->actingAs($this->registrar)
        ->post(route('admin.permits.store'), existingForm($applicant))
        ->assertSessionHasNoErrors();

    $permit = Permit::query()->with('vehicles')->sole();

    $response->assertRedirect(route('admin.permits.show', $permit))
        ->assertSessionHas('success', __('applicants.messages.submitted'));

    expect($permit->applicant_id)->toBe($applicant->id)
        ->and($permit->organization_id)->toBe($applicant->organization_id)
        ->and($permit->status)->toBe(PermitStatus::Submitted)
        // The known plate is the same vehicle; the new one joins the register.
        ->and($permit->vehicles->pluck('id'))->toContain($known->id)
        ->and(Vehicle::query()->count())->toBe(2)
        ->and(Vehicle::query()->where('organization_id', $applicant->organization_id)->count())->toBe(2)
        // No second account or organization.
        ->and(User::query()->where('email', 'abebe@example.test')->exists())->toBeFalse()
        ->and(Organization::query()->count())->toBe(1);
});

it('refuses a plate of another organization for one on record', function () {
    $applicant = applicantWithOrganization();
    Vehicle::factory()->withPlate('ኢት-03-40134')->create();

    $this->actingAs($this->registrar)
        ->post(route('admin.permits.store'), existingForm($applicant))
        ->assertSessionHasErrors('vehicles.0.plate');

    expect(Permit::query()->count())->toBe(0);
});

it('files an organization on record only with a request', function () {
    $applicant = applicantWithOrganization();

    $this->actingAs($this->registrar)
        ->post(route('admin.permits.store'), existingForm($applicant, ['apply' => false]))
        ->assertSessionHasErrors(['apply' => __('applicants.intake.existing_needs_request')]);

    expect(Permit::query()->count())->toBe(0);
});

it('files requests only for applicants with an organization', function (Closure $applicant) {
    $this->actingAs($this->registrar)
        ->post(route('admin.permits.store'), existingForm($applicant()))
        ->assertSessionHasErrors(['applicant_id' => __('applicants.intake.existing_unknown')]);

    expect(Permit::query()->count())->toBe(0);
})->with([
    'a staff member' => [fn () => staffUser(Role::Cashier)],
    'an applicant without an organization' => [fn () => userWithRole(Role::Applicant)],
]);
