<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\AccreditationCycle;
use App\Entity\AaccupArea;
use App\Entity\AreaAssignment;
use App\Entity\Program;
use App\Entity\AreaCoordinatorAssignment;
use App\Entity\Notification;
use App\Entity\User;
use App\Repository\AaccupAreaRepository;
use App\Repository\InternalAccreditorAssignmentRepository;
use App\Repository\UserRepository;
use App\Repository\AreaCoordinatorAssignmentRepository;
use App\Service\NotificationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Bundle\SecurityBundle\Security;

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
                $programType = $data->getProgramType() ?: $program?->getProgramType();
                $data->setProgramType($programType);
                $this->validateLevelThreeOptionalAreas($data);
                $user = $this->security->getUser();
                $data->setOptionalAreasLocked(true);
                if ($user instanceof User) {
                    $data->setOptionalAreasSelectedBy($user);
                    $data->setOptionalAreasSelectedAt(new \DateTimeImmutable());
                }
            } elseif ($level === 'Level IV') {
                $data->setOptionalAreaIds(null);
                $data->setOptionalAreasLocked(true);
            }
        } elseif ($data instanceof AccreditationCycle) {
            if ($data->getAccreditationLevel() === 'Level III' && $data->isOptionalAreasLocked()) {
                $user = $this->security->getUser();
                self::assertOptionalAreaSelectionEditable(
                    $data->isOptionalAreasLocked(),
                    $user instanceof User,
                    $this->security->isGranted('ROLE_QUAMC_ADMIN')
                );
            }
            if ($data->getAccreditationLevel() === 'Level III') {
                $this->validateLevelThreeOptionalAreas($data);
                $user = $this->security->getUser();
                if ($user instanceof User) {
                    $data->setOptionalAreasLocked(true);
                    $data->setOptionalAreasSelectedBy($user);
                    $data->setOptionalAreasSelectedAt(new \DateTimeImmutable());
                }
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
                $assignment = new AreaAssignment();
                $assignment->setCycle($data);
                $assignment->setArea($area);
                $this->entityManager->persist($assignment);
                $this->entityManager->flush();

                $areaCoordinators = $this->userRepository->findBy([
                    'college' => $data->getProgram()->getCollege(),
                    'role' => 'ROLE_AREA_COORDINATOR',
                ]);
                foreach ($areaCoordinators as $areaCoordinator) {
                    $coordinatorAssignment = new AreaCoordinatorAssignment();
                    $coordinatorAssignment->setAreaCoordinator($areaCoordinator);
                    $coordinatorAssignment->setAreaAssignment($assignment);
                    $this->entityManager->persist($coordinatorAssignment);
                }
            }
            $this->entityManager->flush();

            // Send notifications
            $this->sendCycleCreatedNotifications($data);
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
            $cycle->getProgramType() ?: $cycle->getProgram()?->getProgramType()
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
        $mandatoryNumbers = self::mandatoryAreaNumbers($cycle->getProgramType());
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
