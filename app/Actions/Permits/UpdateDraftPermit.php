<?php

namespace App\Actions\Permits;

use App\Data\PermitData;
use App\Domain\Audit\AuditEvent;
use App\Domain\Audit\AuditLog;
use App\Domain\Permits\FeeCalculator;
use App\Domain\Permits\OverlapGuard;
use App\Domain\Permits\PermitTransitions;
use App\Domain\Permits\PermitVehicles;
use App\Domain\Permits\RequestLetters;
use App\Domain\Permits\ValidityRules;
use App\Enums\PermitStatus;
use App\Exceptions\PermitRuleViolation;
use App\Models\Permit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

class UpdateDraftPermit
{
    public function __construct(
        private readonly PermitTransitions $transitions,
        private readonly PermitVehicles $vehicles,
        private readonly ValidityRules $validity,
        private readonly RequestLetters $letters,
        private readonly OverlapGuard $overlap,
        private readonly FeeCalculator $fees,
        private readonly AuditLog $audit,
    ) {}

    /**
     * Change an application that is not issued yet: a draft, one the
     * Authority sent back for changes, or (by staff who may correct
     * requests) one further on. The status does not change. A request that
     * already holds its vehicles is checked again for overlaps, and one
     * still waiting for payment is charged by its corrected details; what
     * was already paid is not changed.
     *
     * @param  bool  $keepBranch  true when a Registrar edits it: the application stays at its branch
     *
     * @throws PermitRuleViolation
     */
    public function handle(Permit $permit, PermitData $data, bool $keepBranch = false): Permit
    {
        $this->validity->ensureValid($data->validFrom, $data->validTo);

        $letter = $data->letter === null ? null : $this->letters->store($data->letter);

        try {
            return $this->update($permit, $data, $keepBranch, $letter);
        } catch (Throwable $exception) {
            $this->letters->discard($letter);

            throw $exception;
        }
    }

    private function update(Permit $permit, PermitData $data, bool $keepBranch, ?string $letter): Permit
    {
        return DB::transaction(function () use ($permit, $data, $keepBranch, $letter): Permit {
            $this->transitions->lock($permit);

            if (! $permit->status->isCorrectable()) {
                throw new PermitRuleViolation('not_editable');
            }

            if (! $keepBranch) {
                $permit->branch_id = $data->branchId;
            }

            $permit->update($data->toAttributes());

            if ($data->letter !== null) {
                $this->letters->attach($permit, $data->letter, $letter);
            }
            $this->vehicles->replace($permit, $data->primaryVehicleId, $data->trailerVehicleIds);

            if (! $permit->status->isEditable()) {
                $this->afterCorrection($permit);
            }

            return $permit;
        });
    }

    /**
     * A request corrected after it reached the Authority: the same checks the
     * stage it is at was passed with, and a line in the audit log.
     */
    private function afterCorrection(Permit $permit): void
    {
        if ($permit->status->blocksVehicles()) {
            $this->overlap->ensureNoOverlap($permit, lock: true);
        }

        if ($permit->status === PermitStatus::AwaitingPayment && ! $permit->is_institutional) {
            $permit->fee_cents = $this->fees->requireAmountForPermit($permit, ValidityRules::today());
            $permit->save();
        }

        $actor = auth()->user();

        $this->audit->record(AuditEvent::PermitCorrected, $permit, $actor instanceof User ? $actor : null, context: [
            'status' => $permit->status->value,
        ]);
    }
}
