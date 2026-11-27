<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Enums\PermitStatus;
use App\Models\Permit;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Auth\Access\Response;

/**
 * Applicants act on the permits of their own organization only; staff act on
 * permits that have been submitted. A permit the user may not know about is
 * reported as "not found" rather than "forbidden".
 *
 * For staff the policy decides *who* may act; whether the permit is in the
 * right stage is decided by the state machine inside the Action, so a stale
 * page gets an explanation instead of a 403.
 */
class PermitPolicy
{
    /**
     * Registering, correcting or deleting requests at the office: any of these
     * opens a registered request.
     *
     * @var list<Permission>
     */
    private const array WORKS_ON_REQUESTS = [Permission::RegisterApplicants, Permission::UpdateRegisteredPermits, Permission::DeleteRegisteredPermits];

    public function view(User $user, Permit $permit): Response
    {
        return $this->isVisibleToStaff($user, $permit) && ! $this->hidesIssued($user, $permit)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    /**
     * An issued permit (in force, expired or revoked) is seen only with
     * `permits.view-issued`. Institution permits have their own page.
     */
    private function hidesIssued(User $user, Permit $permit): bool
    {
        return ! $permit->is_institutional
            && in_array($permit->status, Permit::ISSUED_STATUSES, true)
            && ! $user->can(Permission::ViewIssuedPermits->value);
    }

    /**
     * Reaching the review queue.
     */
    public function viewQueue(User $user): bool
    {
        return $user->can(Permission::ViewReviewQueue->value);
    }

    public function startReview(User $user, Permit $permit): Response
    {
        return $this->staffWith($user, $permit, Permission::ReviewPermits);
    }

    /**
     * A Reviewer gives an opinion on a letter's vehicles an Approver sent
     * them; someone who may decide may also record one without being asked.
     * A request without a letter (from before letters) is open to every
     * Reviewer, since it has no page to be sent from.
     */
    public function recommend(User $user, Permit $permit): Response
    {
        $allowed = $this->staffWith($user, $permit, Permission::ReviewPermits);

        if ($allowed->denied()
            || $permit->request_letter_id === null
            || $user->can(Permission::ApprovePermits->value)
            || $permit->wasSentForReviewTo($user)) {
            return $allowed;
        }

        return Response::deny(__('letters.review.not_sent'));
    }

    /**
     * Asking Reviewers for an opinion is the deciding person's choice.
     */
    public function sendForReview(User $user, Permit $permit): Response
    {
        return $this->staffWith($user, $permit, Permission::ApprovePermits);
    }

    /**
     * Returning a request for changes: a Reviewer or the person who decides.
     */
    public function requestChanges(User $user, Permit $permit): Response
    {
        // A request for the Authority's own vehicle has no applicant's form to correct: it is refused and asked for again.
        if ($permit->is_institutional) {
            return Response::deny(__('institution.errors.no_changes'));
        }

        $review = $this->staffWith($user, $permit, Permission::ReviewPermits);

        return $review->allowed() ? $review : $this->staffWith($user, $permit, Permission::ApprovePermits);
    }

    public function approve(User $user, Permit $permit): Response
    {
        return $this->staffWith($user, $permit, Permission::ApprovePermits);
    }

    public function reject(User $user, Permit $permit): Response
    {
        return $this->staffWith($user, $permit, Permission::ApprovePermits);
    }

    /**
     * A cashier recording a payment taken at the office or checked with the bank.
     */
    public function recordPayment(User $user, Permit $permit): Response
    {
        // One vehicle of a letter is paid for with the others, on the letter's page.
        if ($permit->isPaidWithLetter()) {
            return Response::deny(__('letters.errors.pay_with_letter'));
        }

        return $this->staffAt($user, $permit, Permission::VerifyPayments);
    }

    /**
     * A cashier taking the one payment of a request letter for this vehicle with the others.
     */
    public function recordLetterPayment(User $user, Permit $permit): Response
    {
        return $this->staffAt($user, $permit, Permission::VerifyPayments);
    }

    /**
     * An Issuer issuing and printing a paid permit.
     */
    public function issue(User $user, Permit $permit): Response
    {
        // One vehicle of a letter is issued with the others, on the letter's page.
        if ($permit->isPaidWithLetter()) {
            return Response::deny(__('letters.errors.issue_with_letter'));
        }

        return $this->staffAt($user, $permit, Permission::IssuePermits);
    }

    /**
     * An Issuer issuing this vehicle with the other paid vehicles of its request letter.
     */
    public function issueWithLetter(User $user, Permit $permit): Response
    {
        return $this->staffAt($user, $permit, Permission::IssuePermits);
    }

    /**
     * The scanned request letter: staff who handle the application, and the
     * Registrar who took it, at its branch.
     */
    public function viewLetter(User $user, Permit $permit): Response
    {
        if ($this->isVisibleToStaff($user, $permit)) {
            return Response::allow();
        }

        return $user->can(Permission::RegisterApplicants->value) && $permit->isInBranchOf($user)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    /**
     * The head office commenting on an application.
     */
    public function comment(User $user, Permit $permit): Response
    {
        return $this->staffAt($user, $permit, Permission::CommentOnPermits);
    }

    /**
     * The Authority's own vehicles: registering them, giving each its permit
     * directly, printing the paper and withdrawing it.
     */
    public function issueInstitutional(User $user): bool
    {
        return $user->can(Permission::IssueInstitutionPermits->value);
    }

    public function revoke(User $user, Permit $permit): Response
    {
        return $this->staffWith($user, $permit, Permission::RevokePermits);
    }

    /**
     * Replacing the QR code and document of an issued permit. Whether the
     * permit is still live is checked by ReissuePermit.
     */
    public function reissue(User $user, Permit $permit): Response
    {
        return $this->staffWith($user, $permit, Permission::RevokePermits);
    }

    /**
     * Opening the permit's PDF: the Registrar who prints it for the
     * applicant, and staff who can see the permit.
     */
    public function download(User $user, Permit $permit): Response
    {
        if ($this->hidesIssued($user, $permit)) {
            return Response::denyAsNotFound();
        }

        // An institution permit's paper is opened by whoever may give such permits.
        if ($permit->is_institutional && $user->can(Permission::IssueInstitutionPermits->value)) {
            return Response::allow();
        }

        // A Registrar prints the issued permit for an applicant who came to the office.
        if ($user->can(Permission::RegisterApplicants->value)
            && $permit->isInBranchOf($user)
            && in_array($permit->status, [PermitStatus::Issued, PermitStatus::Expired], true)) {
            return Response::allow();
        }

        return $this->isVisibleToStaff($user, $permit) ? Response::allow() : Response::denyAsNotFound();
    }

    /**
     * The traffic officer's view of a verification (spec §7).
     */
    public function scan(User $user): bool
    {
        return $user->can(Permission::ScanPermits->value);
    }

    /**
     * Reporting a violation seen at the roadside.
     */
    public function report(User $user, Permit $permit): Response
    {
        if (! $user->can(Permission::ScanPermits->value)) {
            return Response::deny();
        }

        return in_array($permit->status, [PermitStatus::Issued, PermitStatus::Expired, PermitStatus::Revoked], true)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    /**
     * A Registrar working for an applicant at the office (walk-ins): the
     * applicant's applications, in the same stages as the applicant could.
     */
    public function viewFor(User $user, Permit $permit, User $applicant): Response
    {
        if ($this->hidesIssued($user, $permit)) {
            return Response::denyAsNotFound();
        }

        return $this->forApplicant($user, $permit, $applicant, PermitStatus::cases(), self::WORKS_ON_REQUESTS);
    }

    /**
     * Correcting the request: a draft by whoever registers requests or may
     * correct them; at any later stage before it is issued, by whoever may
     * correct requests.
     */
    public function updateFor(User $user, Permit $permit, User $applicant): Response
    {
        return $permit->status === PermitStatus::Draft
            ? $this->forApplicant($user, $permit, $applicant, [PermitStatus::Draft], [Permission::RegisterApplicants, Permission::UpdateRegisteredPermits])
            : $this->forApplicant($user, $permit, $applicant, $this->correctableStatuses(), [Permission::UpdateRegisteredPermits]);
    }

    /**
     * Sending the request (again): a draft, or a request returned for changes.
     */
    public function submitFor(User $user, Permit $permit, User $applicant): Response
    {
        return $permit->status->isEditable()
            ? $this->updateFor($user, $permit, $applicant)
            : $this->forApplicant($user, $permit, $applicant, [], [Permission::UpdateRegisteredPermits]);
    }

    /**
     * Deleting a request at any stage before it is issued: it is withdrawn and stays in the record.
     */
    public function deleteFor(User $user, Permit $permit, User $applicant): Response
    {
        return $this->forApplicant($user, $permit, $applicant, $this->correctableStatuses(), [Permission::DeleteRegisteredPermits]);
    }

    /**
     * The stages at which a request may still be corrected or deleted.
     *
     * @return list<PermitStatus>
     */
    private function correctableStatuses(): array
    {
        return array_values(array_filter(PermitStatus::cases(), fn (PermitStatus $status): bool => $status->isCorrectable()));
    }

    /**
     * Correcting a vehicle of the request (plate, type, owner): the request may
     * be corrected, the vehicle is on it, and no other request that has gone
     * further carries it, so an issued certificate never changes under it.
     */
    public function updateVehicleFor(User $user, Permit $permit, User $applicant, Vehicle $vehicle): Response
    {
        $may = $this->updateFor($user, $permit, $applicant);

        if ($may->denied()) {
            return $may;
        }

        if (! $permit->vehicles()->whereKey($vehicle->getKey())->exists()) {
            return Response::denyAsNotFound();
        }

        return $vehicle->isOnlyOnOpenRequests($permit->id) ? Response::allow() : Response::deny(__('permits.errors.vehicle_on_other_permit'));
    }

    /**
     * @param  list<PermitStatus>  $statuses
     * @param  list<Permission>  $permissions  any one of them will do
     */
    private function forApplicant(User $user, Permit $permit, User $applicant, array $statuses, array $permissions): Response
    {
        $may = fn (array $any): bool => collect($any)->contains(fn (Permission $permission): bool => $user->can($permission->value));

        if (! $may(self::WORKS_ON_REQUESTS)
            || ! $applicant->can(Permission::ApplyForPermits->value)
            || $applicant->organization_id === null
            || $applicant->organization_id !== $permit->organization_id
            || ! $permit->isInBranchOf($user)) {
            return Response::denyAsNotFound();
        }

        // Someone who works on registered requests sees this one, but this action is another permission's.
        return $may($permissions) && in_array($permit->status, $statuses, true) ? Response::allow() : Response::deny();
    }

    /**
     * Drafts and withdrawn applications are the applicant's business only,
     * and staff placed at a branch see that branch's applications only.
     */
    private function isVisibleToStaff(User $user, Permit $permit): bool
    {
        return $user->can(Permission::ViewReviewQueue->value)
            && $permit->status->isVisibleToStaff()
            && $permit->isInBranchOf($user);
    }

    /**
     * Staff who do not work the review queue (cashiers, issuers): the
     * permission itself, for applications of their own branch.
     */
    private function staffAt(User $user, Permit $permit, Permission $permission): Response
    {
        if (! $permit->status->isVisibleToStaff() || ! $permit->isInBranchOf($user)) {
            return Response::denyAsNotFound();
        }

        if ($user->can($permission->value)) {
            return Response::allow();
        }

        // Someone who can see the application is told no; anyone else is not told it exists.
        return $this->isVisibleToStaff($user, $permit) ? Response::deny() : Response::denyAsNotFound();
    }

    private function staffWith(User $user, Permit $permit, Permission $permission): Response
    {
        if (! $this->isVisibleToStaff($user, $permit)) {
            return Response::denyAsNotFound();
        }

        return $user->can($permission->value)
            ? Response::allow()
            : Response::deny();
    }
}
