<?php

namespace App\Controller;

use App\Entity\AccreditationCycle;
use App\Entity\AreaAssignment;
use App\Entity\ComplianceActivity;
use App\Entity\User;
use App\Repository\AccreditationCycleRepository;
use App\Repository\AreaCoordinatorAssignmentRepository;
use App\Repository\UserRepository;
use App\Security\CycleAccessResolver;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_FULLY')]
class GanttController extends AbstractController
{
    public function __construct(
        private CycleAccessResolver $cycleAccessResolver,
        private AccreditationCycleRepository $cycleRepository,
        private AreaCoordinatorAssignmentRepository $acAssignmentRepository,
        private UserRepository $userRepository,
    ) {}

    #[Route('/api/gantt', name: 'api_gantt_all', methods: ['GET'])]
    public function listAll(): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException('You are not allowed to view the schedule.');
        }

        $ganttData = [];
        foreach ($this->cycleRepository->findBy(['status' => AccreditationCycle::STATUS_ACTIVE]) as $cycle) {
            if ($this->cycleAccessResolver->canViewCycle($user, $cycle)) {
                array_push($ganttData, ...$this->buildCycleTasks($user, $cycle));
            }
        }

        return $this->json($ganttData);
    }

    #[Route('/api/gantt/{id}', name: 'api_gantt', methods: ['GET'])]
    public function __invoke(AccreditationCycle $cycle): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$this->cycleAccessResolver->canViewCycle($user, $cycle)) {
            throw new AccessDeniedHttpException('You are not allowed to view this cycle.');
        }

        return $this->json($this->buildCycleTasks($user, $cycle));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildCycleTasks(User $user, AccreditationCycle $cycle): array
    {
        $today = new \DateTimeImmutable('today');
        $program = $cycle->getProgram();
        $college = $program?->getCollege();
        $cycleDeadline = $cycle->getComplianceDeadline();

        $areaAssignments = $this->cycleAccessResolver->visibleAreaAssignments($user, $cycle);
        usort($areaAssignments, static function (AreaAssignment $left, AreaAssignment $right): int {
            $leftArea = $left->getArea();
            $rightArea = $right->getArea();
            $order = ($leftArea?->getSortOrder() ?? 0) <=> ($rightArea?->getSortOrder() ?? 0);
            if ($order !== 0) {
                return $order;
            }
            return strcmp($leftArea?->getDisplayLabel() ?? '', $rightArea?->getDisplayLabel() ?? '');
        });

        $programHeads = $program !== null
            ? $this->userRepository->findBy(['program' => $program, 'role' => 'ROLE_PROGRAM_HEAD'])
            : [];
        $fallbackResponsible = $programHeads !== []
            ? implode(', ', array_map(static fn (User $u): string => $u->getFullName(), $programHeads))
            : 'Unassigned';

        $tasks = [];
        foreach ($areaAssignments as $assignment) {
            $area = $assignment->getArea();
            $acAssignments = $this->acAssignmentRepository->findBy(['areaAssignment' => $assignment]);
            $personResponsible = $acAssignments !== []
                ? implode(', ', array_map(
                    static fn ($ac): string => $ac->getAreaCoordinator()?->getFullName() ?? 'Unassigned',
                    $acAssignments
                ))
                : $fallbackResponsible;

            $activities = array_values(array_filter(
                $assignment->getComplianceActivities()->toArray(),
                static fn (ComplianceActivity $a): bool => in_array(
                    $a->getState(),
                    [ComplianceActivity::STATE_APPROVED, ComplianceActivity::STATE_COMPLETED],
                    true
                )
            ));
            usort(
                $activities,
                static fn (ComplianceActivity $a, ComplianceActivity $b): int =>
                    ($a->getStartDate()?->getTimestamp() ?? 0) <=> ($b->getStartDate()?->getTimestamp() ?? 0)
            );

            foreach ($activities as $activity) {
                $isCompleted = $activity->getState() === ComplianceActivity::STATE_COMPLETED;
                $endDate = $activity->getEndDate();
                $isOverdue = !$isCompleted && (
                    ($endDate !== null && $endDate < $today)
                    || ($cycleDeadline !== null && $cycleDeadline < $today)
                );

                $customClass = $isOverdue
                    ? 'bar-overdue'
                    : ($isCompleted ? 'bar-completed' : 'bar-approved');

                $areaLabel = $area?->getDisplayLabel() ?? 'Area';

                $tasks[] = [
                    'id' => 'Task ' . $activity->getId(),
                    'activityId' => $activity->getId(),
                    'name' => sprintf('[%s] %s', $areaLabel, $activity->getTitle()),
                    'title' => $activity->getTitle(),
                    'start' => $activity->getStartDate()?->format('Y-m-d'),
                    'end' => $endDate?->format('Y-m-d'),
                    'progress' => $isCompleted ? 100 : 80,
                    'dependencies' => '',
                    'custom_class' => $customClass,
                    'status' => $activity->getState(),
                    'isOverdue' => $isOverdue,
                    'areaId' => $area?->getId(),
                    'areaAssignmentId' => $assignment->getId(),
                    'areaLabel' => $areaLabel,
                    'areaName' => $area?->getName(),
                    'areaSortOrder' => $area?->getSortOrder() ?? 0,
                    'cycleId' => $cycle->getId(),
                    'academicYear' => $cycle->getAcademicYear(),
                    'complianceDeadline' => $cycleDeadline?->format('Y-m-d'),
                    'programId' => $program?->getId(),
                    'programCode' => $program?->getCode(),
                    'programName' => $program?->getName(),
                    'collegeId' => $college?->getId(),
                    'collegeCode' => $college?->getCode(),
                    'collegeName' => $college?->getName(),
                    'evidenceCount' => $activity->getEvidences()->count(),
                    'personResponsible' => $personResponsible,
                ];
            }
        }

        return $tasks;
    }
}
