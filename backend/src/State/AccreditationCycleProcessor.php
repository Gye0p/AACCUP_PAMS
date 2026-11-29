<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\AaccupArea;
use App\Entity\AccreditationCycle;
use App\Entity\AreaAssignment;
use App\Entity\AreaCoordinatorAssignment;
use App\Entity\AuditLog;
use App\Entity\Notification;
use App\Entity\Program;
use App\Entity\User;
use App\Repository\AaccupAreaRepository;
use App\Repository\AreaCoordinatorAssignmentRepository;
use App\Repository\InternalAccreditorAssignmentRepository;
use App\Repository\UserRepository;
use App\Service\NotificationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

#[AsDecorator('api_platform.doctrine.orm.state.persist_processor', priority: 10)]
class AccreditationCycleProcessor implements ProcessorInterface
{
    public function __construct(
        private ProcessorInterface $innerProcessor,
        private AaccupAreaRepository $areaRepository,
        private EntityManagerInterface $entityManager,
        private UserRepository $userRepository,
        private NotificationService $notificationService,
        private AreaCoordinatorAssignmentRepository $acAssignmentRepository,
        private InternalAccreditorAssignmentRepository $iaAssignmentRepository,
        private Security $security
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        $isNew = $data instanceof AccreditationCycle && !$data->getId();
        $optionalSelectionAuditPayload = null;

        if ($isNew && $data instanceof AccreditationCycle) {
            $program = $data->getProgram();
            $level = $program?->getAccreditationLevel();
            if (!in_array($level, Program::ACCREDITATION_LEVELS, true)) {
                throw new UnprocessableEntityHttpException('The selected program does not have a valid accreditation level.');
            }
            $data->setAccreditationLevel($level);
            $data->setAccreditationPhase(in_array($level, ['Level III', 'Level IV'], true)
                ? AccreditationCycle::PHASE_2
                : AccreditationCycle::PHASE_1);

            if ($level === 'Level III') {
                // Always derive programType from the Program entity
                $data->setProgramType($program?->getProgramType());

                $optionalIds = $data->getOptionalAreaIds() ?? [];
                if ($optionalIds !== []) {
                    $user = $this->security->getUser();
                    $isAdmin = $this->security->isGranted('ROLE_QUAMC_ADMIN');
                    $reason = $this->extractValidatedAdminReason($data, $isAdmin);
                    $this->validateLevelThreeOptionalAreas($data);
                    $data->setOptionalAreasLocked(true);
                    if ($user instanceof User) {
                        $data->setOptionalAreasSelectedBy($user);
                        $data->setOptionalAreasSelectedAt(new \DateTimeImmutable());
                    }
                    $optionalSelectionAuditPayload = [
                        'previousIds' => null,
                        'newIds' => $data->getOptionalAreaIds(),
                        'reason' => $reason,
                    ];
                } else {
                    $data->setOptionalAreaIds(null);
                    $data->setOptionalAreasLocked(false);
                    $data->setOptionalAreasSelectedBy(null);
                    $data->setOptionalAreasSelectedAt(null);
                }
            } elseif ($level === 'Level IV') {
                $data->setOptionalAreaIds(null);
                $data->setOptionalAreasLocked(true);
            } else {
                $data->setOptionalAreaIds(null);
                $data->setOptionalAreasLocked(false);
            }
        } elseif ($data instanceof AccreditationCycle) {
            $user = $this->security->getUser();
            $isAdmin = $this->security->isGranted('ROLE_QUAMC_ADMIN');
            $isProgramHead = $this->security->isGranted('ROLE_PROGRAM_HEAD');

            if (!$user instanceof User) {
                throw new AccessDeniedHttpException('A valid authenticated user is required.');
            }
            if (!$isAdmin) {
                if (!$isProgramHead || $user->getProgram() === null || $user->getProgram() !== $data->getProgram()) {
                    throw new AccessDeniedHttpException('You can only select optional areas for your assigned program.');
                }
            }

            if ($data->getAccreditationLevel() === 'Level III') {
                if ($data->getProgram() !== null) {
                    $data->setProgramType($data->getProgram()->getProgramType());
                }

                $previous = $context['previous_data'] ?? null;
                $previousLocked = $previous instanceof AccreditationCycle
                    ? $previous->isOptionalAreasLocked()
                    : $data->isOptionalAreasLocked();
                $previousOptionalIds = $previous instanceof AccreditationCycle
                    ? $previous->getOptionalAreaIds()
                    : null;

                if ($data->isOptionalAreaIdsProvided() || !$isAdmin) {
                    self::assertOptionalAreaSelectionEditable(
                        $previousLocked,
                        true,
                        $isAdmin
                    );
                    $reason = $this->extractValidatedAdminReason($data, $isAdmin);
                    $this->validateLevelThreeOptionalAreas($data);
                    $data->setOptionalAreasLocked(true);
                    $data->setOptionalAreasSelectedBy($user);
                    $data->setOptionalAreasSelectedAt(new \DateTimeImmutable());
                    $optionalSelectionAuditPayload = [
                        'previousIds' => $previousOptionalIds,
                        'newIds' => $data->getOptionalAreaIds(),
                        'reason' => $reason,
                    ];
                }
            } elseif (!$isAdmin) {
                throw new AccessDeniedHttpException('Only Level III optional areas can be updated by a Program Head.');
            }
        }

        $result = $this->innerProcessor->process($data, $operation, $uriVariables, $context);

        // Create only the areas for this cycle's accreditation framework.
        if ($isNew && $data instanceof AccreditationCycle) {
            $level = $data->getAccreditationLevel();
            if ($level === 'Level I' || $level === 'Level II') {
                $areas = $this->areaRepository->findBy(
                    ['framework' => AaccupArea::FRAMEWORK_STANDARD_10],
                    ['sortOrder' => 'ASC']
                );
            } elseif ($level === 'Level III') {
                $areas = $this->levelThreeAreas($data);
            } elseif ($level === 'Level IV') {
                $areas = $this->areaRepository->findBy(
                    ['framework' => AaccupArea::FRAMEWORK_LEVEL_IV],
                    ['sortOrder' => 'ASC']
                );
            } else {
                $areas = [];
            }

            foreach ($areas as $area) {
                $this->createAreaAssignmentWithCoordinators($data, $area);
            }
            $this->entityManager->flush();

            if ($optionalSelectionAuditPayload !== null) {
                $this->recordOptionalAreasAuditLog($data, $optionalSelectionAuditPayload);
            }

            // Send notifications
            $this->sendCycleCreatedNotifications($data);
            $this->entityManager->flush();
        } elseif ($data instanceof AccreditationCycle && $optionalSelectionAuditPayload !== null) {
            $this->syncLevelThreeAreaAssignments($data);
            $this->recordOptionalAreasAuditLog($data, $optionalSelectionAuditPayload);
            $this->entityManager->flush();
        }

        return $result;
    }

    public static function mandatoryAreaNumbers(?string $programType): array
    {
        return $programType === 'graduate' ? ['III', 'V'] : ['III', 'VI'];
    }

    public static function standardAreaNumbers(): array
    {
        return ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X'];
    }

    public static function levelFourOutcomeAreaNumbers(): array
    {
        return ['IV-1', 'IV-2', 'IV-3', 'IV-4', 'IV-5'];
    }

    public static function assertOptionalAreaSelectionEditable(
        bool $locked,
        bool $authenticated,
        bool $isAdmin
    ): void {
        if ($locked && (!$authenticated || !$isAdmin)) {
            throw new UnprocessableEntityHttpException(
                'The Level III optional-area selection is locked. Only a QUAMC Admin can change it.'
            );
        }
    }

    private function extractValidatedAdminReason(AccreditationCycle $cycle, bool $isAdmin): ?string
    {
        $reason = trim((string) ($cycle->getOptionalAreasChangeReason() ?? ''));
        if ($isAdmin) {
            if (!$cycle->isOptionalAreasChangeReasonProvided() || $reason === '') {
                throw new UnprocessableEntityHttpException(
                    'A reason is required when a QUAMC Admin records or changes the Level III optional areas.'
                );
            }
            return $reason;
        }

        return $reason !== '' ? $reason : null;
    }

    private function validateLevelThreeOptionalAreas(AccreditationCycle $cycle): void
    {
        $ids = $cycle->getOptionalAreaIds() ?? [];
        $codes = [];

        foreach ($ids as $id) {
            $numericId = is_numeric($id) ? (int) $id : null;
            $area = $numericId ? $this->areaRepository->find($numericId) : null;
            $codes[] = $area instanceof AaccupArea ? $area->getCode() : null;
        }

        self::validateLevelThreeOptionalAreaCodes(
            $codes,
            $cycle->getProgram()?->getProgramType() ?: $cycle->getProgramType()
        );
    }

    public static function validateLevelThreeOptionalAreaCodes(array $codes, ?string $programType): void
    {
        if (!in_array($programType, [Program::PROGRAM_TYPE_UNDERGRADUATE, Program::PROGRAM_TYPE_GRADUATE], true)) {
            throw new UnprocessableEntityHttpException('Select an undergraduate or graduate program type.');
        }
        if (count($codes) !== 2 || count(array_unique($codes)) !== 2 || in_array(null, $codes, true)) {
            throw new UnprocessableEntityHttpException('Level III accreditation requires exactly two different optional areas.');
        }

        $allowedCodes = $programType === Program::PROGRAM_TYPE_GRADUATE
            ? ['STANDARD_II', 'STANDARD_VI', 'STANDARD_VII', 'LEVEL3_LICENSURE_EXAMINATION', 'LEVEL3_CONSORTIA_LINKAGES']
            : ['STANDARD_II', 'STANDARD_V', 'STANDARD_VII', 'LEVEL3_LICENSURE_EXAMINATION', 'LEVEL3_CONSORTIA_LINKAGES'];

        foreach ($codes as $code) {
            if (!in_array($code, $allowedCodes, true)) {
                throw new UnprocessableEntityHttpException('One or more selected Level III optional areas are not allowed for this program type.');
            }
        }
    }

    /** @return AaccupArea[] */
    private function levelThreeAreas(AccreditationCycle $cycle): array
    {
        $programType = $cycle->getProgram()?->getProgramType() ?: $cycle->getProgramType();
        $mandatoryNumbers = self::mandatoryAreaNumbers($programType);
        $areas = [];
        foreach ($mandatoryNumbers as $number) {
            $area = $this->areaRepository->findOneBy(['areaNumber' => $number, 'framework' => AaccupArea::FRAMEWORK_STANDARD_10]);
            if ($area) {
                $areas[] = $area;
            }
        }

        foreach ($cycle->getOptionalAreaIds() ?? [] as $id) {
            if (is_numeric($id)) {
                $area = $this->areaRepository->find((int) $id);
                if ($area instanceof AaccupArea) {
                    $areas[] = $area;
                }
            }
        }

        return $areas;
    }

    private function createAreaAssignmentWithCoordinators(AccreditationCycle $cycle, AaccupArea $area): AreaAssignment
    {
        $assignment = new AreaAssignment();
        $assignment->setCycle($cycle);
        $assignment->setArea($area);
        $cycle->addAreaAssignment($assignment);
        $this->entityManager->persist($assignment);
        $this->entityManager->flush();

        $areaCoordinators = $this->userRepository->findBy([
            'college' => $cycle->getProgram()?->getCollege(),
            'role' => 'ROLE_AREA_COORDINATOR',
        ]);
        foreach ($areaCoordinators as $areaCoordinator) {
            $coordinatorAssignment = new AreaCoordinatorAssignment();
            $coordinatorAssignment->setAreaCoordinator($areaCoordinator);
            $coordinatorAssignment->setAreaAssignment($assignment);
            $this->entityManager->persist($coordinatorAssignment);
        }

        return $assignment;
    }

    private function syncLevelThreeAreaAssignments(AccreditationCycle $cycle): void
    {
        $targetAreas = $this->levelThreeAreas($cycle);
        $targetIds = array_values(array_filter(array_map(
            static fn (AaccupArea $a): ?int => $a->getId(),
            $targetAreas
        )));

        $existingByAreaId = [];
        foreach ($cycle->getAreaAssignments()->toArray() as $assignment) {
            $areaId = $assignment->getArea()?->getId();
            if ($areaId === null || !in_array($areaId, $targetIds, true)) {
                if ($assignment->getComplianceActivities()->count() > 0) {
                    throw new UnprocessableEntityHttpException(
                        sprintf(
                            'Cannot remove %s because it already has compliance activities.',
                            $assignment->getArea()?->getDisplayLabel() ?? 'an optional area'
                        )
                    );
                }
                foreach ($this->acAssignmentRepository->findBy(['areaAssignment' => $assignment]) as $acLink) {
                    $this->entityManager->remove($acLink);
                }
                foreach ($this->iaAssignmentRepository->findBy(['areaAssignment' => $assignment]) as $iaLink) {
                    $this->entityManager->remove($iaLink);
                }
                $cycle->getAreaAssignments()->removeElement($assignment);
                $this->entityManager->remove($assignment);
            } else {
                $existingByAreaId[$areaId] = $assignment;
            }
        }

        foreach ($targetAreas as $area) {
            $areaId = $area->getId();
            if ($areaId !== null && !isset($existingByAreaId[$areaId])) {
                $this->createAreaAssignmentWithCoordinators($cycle, $area);
            }
        }
    }

    /**
     * @param array{previousIds: ?array, newIds: ?array, reason: ?string} $payload
     */
    private function recordOptionalAreasAuditLog(AccreditationCycle $cycle, array $payload): void
    {
        $actor = $this->security->getUser();
        $audit = (new AuditLog())
            ->setActor($actor instanceof User ? $actor : null)
            ->setAction('optional_areas')
            ->setEntityType(AccreditationCycle::class)
            ->setEntityId($cycle->getId() !== null ? (string) $cycle->getId() : null)
            ->setChanges([
                'optionalAreaIds' => [$payload['previousIds'], $payload['newIds']],
                'optionalAreasLocked' => $cycle->isOptionalAreasLocked(),
                'reason' => $payload['reason'],
                'selectedAt' => ($cycle->getOptionalAreasSelectedAt() ?? new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            ]);
        $this->entityManager->persist($audit);
    }

    private function sendCycleCreatedNotifications(AccreditationCycle $cycle): void
    {
        $program = $cycle->getProgram();
        $college = $program->getCollege();
        $link = '/cycles/' . $cycle->getId();
        $message = sprintf(
            'A new accreditation cycle (%s) has been created for %s.',
            $cycle->getAcademicYear(),
            $program->getName()
        );

        // Notify Program Head
        $programHeads = $this->userRepository->findBy(['program' => $program, 'role' => 'ROLE_PROGRAM_HEAD']);
        $this->notificationService->notifyMany($programHeads, Notification::TYPE_CYCLE_CREATED, $message, $link);

        // Notify Deans of the college
        $deans = $this->userRepository->findBy(['college' => $college, 'role' => 'ROLE_DEAN']);
        $this->notificationService->notifyMany($deans, Notification::TYPE_CYCLE_CREATED, $message, $link);

        // Notify Area Coordinators of the college
        $areaCoordinators = $this->userRepository->findBy(['college' => $college, 'role' => 'ROLE_AREA_COORDINATOR']);
        $this->notificationService->notifyMany($areaCoordinators, Notification::TYPE_CYCLE_CREATED, $message, $link);
    }
}
