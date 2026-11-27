<?php

namespace App\Actions\Institution;

use App\Domain\Institution\InstitutionFleet;
use App\Domain\Permits\OverlapGuard;
use App\Domain\Permits\PermitTransitions;
use App\Domain\Permits\PermitVehicles;
use App\Enums\Permission;
use App\Enums\PermitStatus;
use App\Enums\PermitType;
use App\Exceptions\OverlappingPermit;
use App\Exceptions\PermitRuleViolation;
use App\Models\Permit;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Asks for a permit for one of the Authority's own vehicles. The request
 * goes through every step an application does: it waits in the review
 * queue, is reviewed and approved (or refused) by the same people. Only the
 * fee is different: the Authority does not pay itself, so an approved
 * request goes straight to the issuer to be printed (ApprovePermit), with a
 * number in the institution series.
 */
final class RequestInstitutionPermit
{
    /** The longest an institution permit may run: a year. */
    public const int MAX_DAYS = 366;

    public function __construct(
        private readonly PermitVehicles $vehicles,
        private readonly OverlapGuard $overlap,
        private readonly PermitTransitions $transitions,
    ) {}

    public function handle(User $staff, Vehicle $vehicle, CarbonImmutable $validFrom, CarbonImmutable $validTo, string $reason, ?string $route = null): Permit
    {
        Gate::forUser($staff)->authorize(Permission::IssueInstitutionPermits->value);

        $organization = InstitutionFleet::organization();

        if ($organization === null || $vehicle->organization_id !== $organization->id) {
            throw ValidationException::withMessages(['vehicles' => __('institution.errors.not_institution_vehicle')]);
        }

        if ($validTo->lessThan($validFrom) || $validFrom->diffInDays($validTo) + 1 > self::MAX_DAYS) {
            throw ValidationException::withMessages(['valid_to' => __('institution.errors.period', ['max' => self::MAX_DAYS])]);
        }

        try {
            return DB::transaction(function () use ($staff, $vehicle, $organization, $validFrom, $validTo, $reason, $route): Permit {
                $permit = new Permit([
                    'permit_type' => PermitType::FullDay,
                    'reason' => trim($reason),
                    'valid_from' => $validFrom,
                    'valid_to' => $validTo,
                ]);
                $permit->is_institutional = true;
                $permit->route = filled($route) ? trim((string) $route) : null;
                $permit->organization_id = $organization->id;
                // Nobody outside applied: the member of staff who asked stands as the applicant,
                // and the request is seen at their branch like one they registered.
                $permit->applicant_id = $staff->id;
                $permit->branch_id = $staff->branch_id;
                $permit->submitted_at = CarbonImmutable::now();
                $permit->status = PermitStatus::Submitted;
                $permit->save();

                $this->vehicles->replace($permit, $vehicle->id, []);
                // Early feedback only; the check that counts is made at approval.
                $this->overlap->ensureNoOverlap($permit);

                // A request already on its way for these days: the vehicle is not asked for twice.
                $waiting = Permit::query()
                    ->where('is_institutional', true)
                    ->whereKeyNot($permit->id)
                    ->whereIn('status', [PermitStatus::Submitted, PermitStatus::UnderReview, PermitStatus::PaymentConfirmed])
                    ->whereDate('valid_from', '<=', $validTo->toDateString())
                    ->whereDate('valid_to', '>=', $validFrom->toDateString())
                    ->whereHas('vehicles', fn ($query) => $query->whereKey($vehicle->id))
                    ->exists();

                if ($waiting) {
                    throw new PermitRuleViolation('overlap');
                }
                $this->transitions->record($permit, null, PermitStatus::Submitted, $staff, __('institution.history.requested', [], 'en'));

                return $permit;
            });
        } catch (OverlappingPermit|PermitRuleViolation|QueryException $exception) {
            // The vehicle already holds a permit in these days (the rule, or the database's own guard).
            if ($exception instanceof QueryException && ! str_contains($exception->getMessage(), 'permit_vehicles')) {
                throw $exception;
            }

            throw ValidationException::withMessages(['vehicles' => __('institution.errors.overlap', ['plate' => $vehicle->plate_normalized])]);
        }
    }
}
