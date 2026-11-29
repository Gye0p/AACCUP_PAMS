<?php

namespace App\Controller;

use App\Entity\AccreditationCycle;
use App\Entity\ComplianceActivity;
use App\Entity\User;
use App\Repository\AccreditationCycleRepository;
use App\Repository\AreaCoordinatorAssignmentRepository;
use App\Repository\InternalAccreditorAssignmentRepository;
use App\Security\CycleAccessResolver;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/dashboard', name: 'api_dashboard', methods: ['GET'])]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
class DashboardController extends AbstractController
{
    public function __construct(
        private AccreditationCycleRepository $cycleRepository,
        private InternalAccreditorAssignmentRepository $assignmentRepository,
        private AreaCoordinatorAssignmentRepository $areaCoordinatorAssignmentRepository,
        private CycleAccessResolver $cycleAccessResolver,
    ) {}

    public function __invoke(): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json([]);
        }

        $cycles = $this->cycleRepository->findBy(['status' => AccreditationCycle::STATUS_ACTIVE]);

        $canViewAll = $this->isGranted('ROLE_QUAMC_ADMIN')
            || $this->isGranted('ROLE_PRESIDENT')
            || $this->isGranted('ROLE_CAMPUS_DIRECTOR')
            || $this->isGranted('ROLE_VPAA');

        if (!$canViewAll && $this->isGranted('ROLE_PROGRAM_HEAD')) {
            $cycles = $user->getProgram() !== null
                ? array_filter($cycles, fn ($c) => $c->getProgram() === $user->getProgram())
                : [];
        } elseif (!$canViewAll && $this->isGranted('ROLE_DEAN')) {
            $cycles = $user->getCollege() !== null
                ? array_filter($cycles, fn ($c) => $c->getProgram()->getCollege() === $user->getCollege())
                : [];
        } elseif (!$canViewAll && $this->isGranted('ROLE_INTERNAL_ACCREDITOR')) {
            $cycles = array_filter($cycles, function ($cycle) use ($user): bool {
                foreach ($cycle->getAreaAssignments() as $areaAssignment) {
                    if ($this->assignmentRepository->findOneBy([
                        'internalAccreditor' => $user,
                        'areaAssignment' => $areaAssignment,
                    ]) !== null) {
                        return true;
                    }
                }
                return false;
            });
        } elseif (!$canViewAll && $this->isGranted('ROLE_AREA_COORDINATOR')) {
            $cycles = array_filter($cycles, function ($cycle) use ($user): bool {
                foreach ($cycle->getAreaAssignments() as $assignment) {
                    if ($this->areaCoordinatorAssignmentRepository->findOneBy([
                        'areaCoordinator' => $user,
                        'areaAssignment' => $assignment,
                    ])) {
                        return true;
                    }
                }
                return false;
            });
        } elseif (!$canViewAll) {
            $cycles = [];
        }

        $dashboardData = [];
        $now = new \DateTimeImmutable('today');

        foreach ($cycles as $cycle) {
            $deadline = $cycle->getComplianceDeadline();
            $daysRemaining = $deadline ? (int) $now->diff($deadline)->format('%r%a') : 0;

            $urgency = 'green';
            if ($daysRemaining < 8) {
                $urgency = 'red';
            } elseif ($daysRemaining <= 30) {
                $urgency = 'amber';
            }

            $program = $cycle->getProgram();
            $college = $program?->getCollege();
            $validityEnd = $program?->getValidityEnd();
            $isOverdue = $validityEnd && $validityEnd < $now;

            $visibleAreas = $this->cycleAccessResolver->visibleAreaAssignments($user, $cycle);
            $totalActivities = 0;
            $approvedActivities = 0;
            $approvedAreaCount = 0;
            foreach ($visibleAreas as $aa) {
                if ($aa->getIaStatus() === 'approved') {
                    ++$approvedAreaCount;
                }
                foreach ($aa->getComplianceActivities() as $act) {
                    ++$totalActivities;
                    if (in_array($act->getState(), [ComplianceActivity::STATE_APPROVED, ComplianceActivity::STATE_COMPLETED], true)) {
                        ++$approvedActivities;
                    }
                }
            }

            $optionalAreaIds = $cycle->getOptionalAreaIds();
            $dashboardData[] = [
                'cycleId' => $cycle->getId(),
                'programId' => $program?->getId(),
                'programCode' => $program?->getCode(),
                'programName' => $program?->getName(),
                'collegeId' => $college?->getId(),
                'collegeCode' => $college?->getCode(),
                'collegeName' => $college?->getName(),
                'academicYear' => $cycle->getAcademicYear(),
                'accreditationLevel' => $cycle->getAccreditationLevel(),
                'accreditationPhase' => $cycle->getAccreditationPhase(),
                'programType' => $cycle->getProgramType(),
                'optionalAreasLocked' => $cycle->isOptionalAreasLocked(),
                'optionalAreaIds' => $optionalAreaIds,
                'optionalAreasSelected' => $cycle->getAccreditationLevel() !== 'Level III'
                    || (is_array($optionalAreaIds) && count($optionalAreaIds) === 2),
                'deadline' => $deadline?->format('Y-m-d'),
                'daysRemaining' => $daysRemaining,
                'urgency' => $urgency,
                'isOverdueForRenewal' => $isOverdue,
                'status' => $cycle->getStatus(),
                'areaCount' => count($visibleAreas),
                'approvedAreaCount' => $approvedAreaCount,
                'totalActivities' => $totalActivities,
                'approvedActivities' => $approvedActivities,
            ];
        }

        usort($dashboardData, static fn (array $a, array $b): int => $a['daysRemaining'] <=> $b['daysRemaining']);

        return $this->json($dashboardData);
    }
}
