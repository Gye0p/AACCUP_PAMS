<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\AccreditationCycle;
use App\Entity\AreaAssignment;
use App\Entity\ComplianceActivity;
use App\Entity\User;
use App\Repository\AreaCoordinatorAssignmentRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Shared authorization and workflow-lock enforcement for evidence mutation paths
 * (/api/evidence/upload controller, /api/evidence POST processor, and DELETE remove processor).
 */
final class EvidenceUploadGuard
{
    public const LOCKED_ACTIVITY_MESSAGE = "Evidence can't be changed while an activity is under review or after approval";
    public const INACTIVE_CYCLE_AREA_MESSAGE = 'Area-level evidence can only be changed while the cycle is active.';

    public function __construct(
        private Security $security,
        private AreaCoordinatorAssignmentRepository $acAssignmentRepository,
    ) {}

    public function assertCanUpload(User $user, ?ComplianceActivity $activity, ?AreaAssignment $areaAssignment): void
    {
        $this->assertCanModify($user, $activity, $areaAssignment);
    }

    public function assertCanModify(User $user, ?ComplianceActivity $activity, ?AreaAssignment $areaAssignment): void
    {
        $targetArea = $areaAssignment ?? $activity?->getAreaAssignment();
        if (!$targetArea instanceof AreaAssignment) {
            throw new AccessDeniedHttpException('Evidence must belong to an activity or an area assignment.');
        }

        if ($this->security->isGranted('ROLE_AREA_COORDINATOR') && !$this->security->isGranted('ROLE_QUAMC_ADMIN')) {
            $assigned = $this->acAssignmentRepository->findOneBy([
                'areaCoordinator' => $user,
                'areaAssignment' => $targetArea,
            ]);
            if ($assigned === null) {
                throw new AccessDeniedHttpException('You may only modify evidence in assigned areas.');
            }
        } elseif ($this->security->isGranted('ROLE_PROGRAM_HEAD') && !$this->security->isGranted('ROLE_QUAMC_ADMIN')) {
            if ($user->getProgram() !== $targetArea->getCycle()?->getProgram()) {
                throw new AccessDeniedHttpException('You may only modify evidence in your assigned program.');
            }
        } elseif (!$this->security->isGranted('ROLE_QUAMC_ADMIN')) {
            throw new AccessDeniedHttpException('You are not allowed to modify evidence.');
        }

        if ($activity !== null) {
            if (!in_array($activity->getState(), [ComplianceActivity::STATE_DRAFT, ComplianceActivity::STATE_NEEDS_REVISION], true)) {
                throw new UnprocessableEntityHttpException(self::LOCKED_ACTIVITY_MESSAGE);
            }

            return;
        }

        if ($targetArea->getCycle()?->getStatus() !== AccreditationCycle::STATUS_ACTIVE) {
            throw new UnprocessableEntityHttpException(self::INACTIVE_CYCLE_AREA_MESSAGE);
        }
    }
}
