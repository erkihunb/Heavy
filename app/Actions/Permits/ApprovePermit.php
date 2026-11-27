<?php

namespace App\Actions\Permits;

use App\Domain\Notifications\PermitNotifier;
use App\Domain\Permits\FeeCalculator;
use App\Domain\Permits\OverlapGuard;
use App\Domain\Permits\PermitNumberGenerator;
use App\Domain\Permits\PermitTransitions;
use App\Enums\Permission;
use App\Enums\PermitStatus;
use App\Exceptions\InvalidPermitTransition;
use App\Exceptions\OverlappingPermit;
use App\Exceptions\PermitRuleViolation;
use App\Models\Branch;
use App\Models\Payment;
use App\Models\Permit;
use App\Models\User;
use App\Notifications\PermitApproved;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Gate;

class ApprovePermit
{
    /** The message raised by the overlap triggers on permit_vehicles. */
    private const string OVERLAP_SIGNAL = 'permit_vehicles_no_overlap';

    public function __construct(
        private readonly PermitTransitions $transitions,
        private readonly OverlapGuard $overlap,
        private readonly PermitNumberGenerator $numbers,
        private readonly FeeCalculator $fees,
        private readonly PermitNotifier $notifier,
    ) {}

    /**
     * An Approver accepts an application under review. The permit gets its
     * number, starts reserving its vehicles for its dates and waits for
     * payment. The fee is copied onto the permit from the schedule in force
     * today, so later changes to the schedule never change what is owed.
     *
     * @throws InvalidPermitTransition
     * @throws OverlappingPermit
     * @throws PermitRuleViolation when the fee schedule has no line for this permit
     */
    public function handle(Permit $permit, User $approver, ?string $note = null, bool $notify = true): Permit
    {
        Gate::forUser($approver)->authorize(Permission::ApprovePermits->value);

        $approved = $this->approve($permit, $approver, $note);

        // The organization is told what to pay (queued, after commit); for a letter, once for all its vehicles.
        if ($notify) {
            $this->notifier->send($approved, new PermitApproved($approved, $note));
        }

        return $approved;
    }

    /**
     * @throws InvalidPermitTransition
     * @throws OverlappingPermit
     * @throws PermitRuleViolation
     */
    private function approve(Permit $permit, User $approver, ?string $note): Permit
    {
        try {
            // The Authority's own vehicle is free of the service fee: approved, it waits for the issuer, not for payment.
            $next = $permit->is_institutional ? PermitStatus::PaymentConfirmed : PermitStatus::AwaitingPayment;

            return $this->transitions->apply($permit, $next, $approver, $note, function (Permit $permit) use ($approver): void {
                // Authoritative: the vehicle rows stay locked until the approval commits.
                $this->overlap->ensureNoOverlap($permit, lock: true);

                $now = CarbonImmutable::now();

                if ($permit->is_institutional) {
                    $permit->fee_cents = 0;
                    $permit->permit_number = $this->numbers->nextInstitutional($now);
                } else {
                    $permit->fee_cents = $this->fees->requireAmountForPermit(
                        $permit,
                        $now->setTimezone(config('localization.display_timezone')),
                    );

                    // The number carries the branch the application was made at.
                    $permit->permit_number = $this->numbers->next($now, $permit->branch_id === null ? null : Branch::query()->find($permit->branch_id), $permit->permit_type);
                }

                $permit->approved_by = $approver->id;
                $permit->approved_at = $now;
            });
        } catch (QueryException $exception) {
            if (! str_contains($exception->getMessage(), self::OVERLAP_SIGNAL)) {
                throw $exception;
            }

            // The database refused an overlap the guard did not see. The
            // approval was rolled back; say which vehicle if it can be found.
            $permit->refresh();
            $this->overlap->ensureNoOverlap($permit);

            throw new OverlappingPermit;
        }
    }
}
