<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Users\RegisterWalkInApplication;
use App\Domain\Institution\InstitutionFleet;
use App\Domain\Permits\FeeCalculator;
use App\Domain\Permits\ValidityRules;
use App\Enums\Permission;
use App\Enums\PermitStatus;
use App\Enums\PermitType;
use App\Enums\PlateRegion;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\RegisterApplicantRequest;
use App\Http\Resources\FeeRateResource;
use App\Http\Resources\VehicleTypeResource;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A new request taken at the office (Permits › Add new): the one-page form
 * registers the applicant, their organization and vehicles with the request,
 * or files the request for an organization already on record, found by the
 * lookup below. The applicant's account is a record only: nobody signs in.
 */
class ApplicantController extends Controller
{
    private const int LOOKUP_LIMIT = 8;

    /**
     * Organizations already on record that match the text (the contact's name
     * or e-mail, the organization's name, TIN or phone), for a new request of
     * theirs: the request is filed under the same record instead of a second
     * account.
     */
    public function organizations(Request $request): JsonResponse
    {
        Gate::authorize('registerApplicant', User::class);

        $search = is_string($request->query('search')) ? trim($request->query('search')) : '';

        if (mb_strlen($search) < 2) {
            return response()->json(['data' => []]);
        }

        $like = '%'.addcslashes($search, '%_\\').'%';
        // Phones are stored as +251…; "0911…" and "251911…" are the same number.
        $digits = (string) preg_replace(['/\D/', '/^(251|0)/'], '', $search);
        $locale = app()->getLocale();

        $applicants = User::query()
            ->permission(Permission::ApplyForPermits->value)
            ->whereNotNull('organization_id')
            // The Authority itself is chosen with its own option on the form, by who may ask for its vehicles.
            ->whereRelation('organization', 'is_institution', false)
            ->with('organization:id,name_am,name_en,tin,phone')
            ->where(fn (Builder $query) => $query
                ->whereLike('name', $like)
                ->orWhereLike('email', $like)
                ->orWhereHas('organization', fn (Builder $query) => $query
                    ->whereLike('name_am', $like)
                    ->orWhereLike('name_en', $like)
                    ->orWhereLike('tin', $like)
                    // Phones are compared by their digits, and only when the text has some.
                    ->when(strlen($digits) >= 3, fn (Builder $query) => $query->orWhereLike('phone', "%{$digits}%"))))
            ->orderBy('name')
            ->limit(self::LOOKUP_LIMIT)
            ->get();

        return response()->json([
            'data' => $applicants->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'organization' => (string) $user->organization?->localizedName($locale),
                'tin' => $user->organization?->tin,
                'phone' => $user->organization?->phone,
            ])->values()->all(),
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('registerApplicant', User::class);

        $user = request()->user();
        // The Authority's own vehicles follow every step and pay no fee: offered to who may ask for them.
        $institution = $user !== null && $user->can(Permission::IssueInstitutionPermits->value)
            ? InstitutionFleet::applicantFor($user)
            : null;

        return Inertia::render('admin/permits/create', [
            'institution' => $institution === null ? null : [
                'id' => $institution->id,
                'name' => $institution->name,
                'email' => $institution->email,
                'organization' => (string) $institution->organization?->localizedName(app()->getLocale()),
                'tin' => $institution->organization?->tin,
                'phone' => $institution->organization?->phone,
            ],
            'locales' => config('localization.supported'),
            // The vehicle and permit parts of the one-page form.
            'vehicleTypes' => VehicleTypeResource::collection(VehicleType::cachedOrdered()->filter(fn (VehicleType $type): bool => $type->is_active)->values()),
            'plateRegions' => array_map(
                fn (PlateRegion $region): array => ['value' => $region->value, 'latin' => $region->latinCode()],
                PlateRegion::cases(),
            ),
            'limits' => [
                'max_trailers' => (int) config('permits.max_trailers'),
                'max_duration_days' => ValidityRules::maxDurationDays(),
                // The most vehicles one letter may ask for; each gets a permit of its own.
                'max_letter_vehicles' => (int) config('permits.max_letter_vehicles'),
            ],
        ]);
    }

    /**
     * The fee rates the request on the one-page form can be registered at,
     * by today's schedule, for its permit type and its vehicle's type: the
     * clerk picks one, and the permit runs for its days. With the start date
     * on the form, each rate tells the day the permit would end.
     */
    public function feeRates(Request $request, FeeCalculator $fees): JsonResponse
    {
        Gate::authorize('workOnRegisteredRequests', User::class);

        $validated = $request->validate([
            'permit_type' => ['required', Rule::enum(PermitType::class)],
            'vehicle_type_id' => ['required', 'integer', Rule::exists(VehicleType::class, 'id')],
            'valid_from' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $rates = $fees->rates(PermitType::from($validated['permit_type']), (int) $validated['vehicle_type_id'], ValidityRules::today());

        return response()->json([
            'rates' => FeeRateResource::list($rates, $this->startDate($validated['valid_from'] ?? null), $request),
        ]);
    }

    /**
     * What each vehicle type costs for the letter's number of days, by
     * today's schedule (FeeCalculator::amountFor, as approval charges it):
     * the form adds up the letter's fee and warns of a type with no fee.
     */
    public function feeEstimate(Request $request, FeeCalculator $fees): JsonResponse
    {
        Gate::authorize('registerApplicant', User::class);

        $validated = $request->validate([
            'permit_type' => ['required', Rule::enum(PermitType::class)],
            'days' => ['required', 'integer', 'min:1', 'max:'.ValidityRules::maxDurationDays()],
            'types' => ['required', 'array', 'min:1', 'max:50'],
            'types.*' => ['integer', Rule::exists(VehicleType::class, 'id')],
        ]);

        $type = PermitType::from($validated['permit_type']);
        $today = ValidityRules::today();
        $amounts = [];

        foreach (array_unique(array_map('intval', $validated['types'])) as $vehicleType) {
            $amounts[$vehicleType] = $fees->amountFor($type, $vehicleType, (int) $validated['days'], $today);
        }

        return response()->json(['amounts' => $amounts, 'currency' => 'ETB']);
    }

    /**
     * The vehicles an organization on record already has, by plate, so the
     * form fills in a known vehicle's type when its plate is typed.
     */
    public function vehicles(User $applicant): JsonResponse
    {
        Gate::authorize('registerApplicant', User::class);

        abort_unless($applicant->isApplicant() && $applicant->organization_id !== null, 404);

        return response()->json([
            'data' => Vehicle::query()
                ->where('organization_id', $applicant->organization_id)
                ->orderBy('plate_normalized')
                ->limit(1000)
                ->get(['plate_normalized', 'vehicle_type_id'])
                ->map(fn (Vehicle $vehicle): array => ['plate' => $vehicle->plate_normalized, 'vehicle_type_id' => $vehicle->vehicle_type_id])
                ->values()
                ->all(),
        ]);
    }

    private function startDate(?string $date): ?CarbonImmutable
    {
        return $date === null ? null : CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC');
    }

    public function store(RegisterApplicantRequest $request, RegisterWalkInApplication $register): RedirectResponse
    {
        $existing = $request->existingApplicant();

        ['permit' => $permit, 'letter' => $letter] = $existing !== null
            ? $register->forExisting($existing, $request->vehicles(), $request->permitData(), $request->user(), $request->moreVehicles())
            : $register->handle(
                $request->string('contact_name')->toString(),
                $request->string('contact_email')->toString(),
                $request->string('locale')->toString(),
                $request->toData(),
                $request->vehicles(),
                $request->permit(),
                $request->user(),
                $request->moreVehicles(),
            );

        // A letter for several vehicles opens on the letter, where they are followed together.
        if ($letter !== null && $request->moreVehicles() !== []) {
            return to_route('letters.show', $letter)->with('success', trim(
                ($existing !== null ? '' : __('applicants.messages.registered').' ').__('letters.messages.registered', ['count' => $letter->permits()->count()]),
            ));
        }

        $message = $existing !== null ? '' : __('applicants.messages.registered').' ';

        // To the request when there is one; a person registered without a request is
        // found with the lookup when their request comes.
        return $permit === null
            ? to_route('admin.permits.create')->with('success', trim($message))
            : to_route('admin.permits.show', $permit)->with('success', $message.__(
                $permit->status === PermitStatus::Submitted ? 'applicants.messages.submitted' : 'applicants.messages.draft',
            ));
    }
}
