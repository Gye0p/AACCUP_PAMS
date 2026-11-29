<?php

namespace App\Security;

use App\Entity\AccreditationCycle;
use App\Entity\AreaAssignment;
use App\Entity\User;
use App\Repository\AreaCoordinatorAssignmentRepository;
use App\Repository\InternalAccreditorAssignmentRepository;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Centralizes cycle- and area-level read authorization for controllers.
 */
final class CycleAccessResolver
{
    public function __construct(
        private Security $security,
        private InternalAccreditorAssignmentRepository $iaAssignmentRepository,
        private AreaCoordinatorAssignmentRepository $acAssignmentRepository,
    ) {}

    public function canViewCycle(User $user, AccreditationCycle $cycle): bool
    {
        return $this->hasFullCycleAccess($user, $cycle)
            || $this->visibleAreaAssignments($user, $cycle) !== [];
    }

    public function canViewAreaAssignment(User $user, AreaAssignment $areaAssignment): bool
    {
        $cycle = $areaAssignment->getCycle();
        if (!$cycle instanceof AccreditationCycle) {
            return false;
        }

        if ($this->hasFullCycleAccess($user, $cycle)) {
            return true;
        }

        return $this->isAssignedToArea($user, $areaAssignment);
    }

    /**
     * @return AreaAssignment[]
     */
    public function visibleAreaAssignments(User $user, AccreditationCycle $cycle): array
    {
        $assignments = $cycle->getAreaAssignments()->toArray();
        if ($this->hasFullCycleAccess($user, $cycle)) {
            return $assignments;
        }

        return array_values(array_filter(
            $assignments,
            fn (AreaAssignment $areaAssignment): bool => $this->isAssignedToArea($user, $areaAssignment)
        ));
    }

    private function hasFullCycleAccess(User $user, AccreditationCycle $cycle): bool
    {
        if ($this->security->isGranted('ROLE_QUAMC_ADMIN')
            || $this->security->isGranted('ROLE_PRESIDENT')
            || $this->security->isGranted('ROLE_CAMPUS_DIRECTOR')
            || $this->security->isGranted('ROLE_VPAA')) {
            return true;
        }

        if ($this->security->isGranted('ROLE_PROGRAM_HEAD')) {
            return $user->getProgram() !== null && $cycle->getProgram() === $user->getProgram();
        }

        if ($this->security->isGranted('ROLE_DEAN')) {
            return $user->getCollege() !== null && $cycle->getProgram()?->getCollege() === $user->getCollege();
        }

        return false;
    }

    private function isAssignedToArea(User $user, AreaAssignment $areaAssignment): bool
    {
        if ($this->security->isGranted('ROLE_INTERNAL_ACCREDITOR')
            && $this->iaAssignmentRepository->findOneBy([
                'internalAccreditor' => $user,
                'areaAssignment' => $areaAssignment,
            ]) !== null) {
            return true;
        }

        if ($this->security->isGranted('ROLE_AREA_COORDINATOR')
            && $this->acAssignmentRepository->findOneBy([
                'areaCoordinator' => $user,
                'areaAssignment' => $areaAssignment,
            ]) !== null) {
            return true;
        }

        return false;
    }
}
