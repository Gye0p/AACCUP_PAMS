<?php

namespace App\Doctrine\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Extension\QueryItemExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Patch;
use App\Entity\AccreditationCycle;
use App\Entity\AreaAssignment;
use App\Entity\ComplianceActivity;
use App\Entity\Evidence;
use App\Entity\MonitoringReport;
use App\Entity\Notification;
use App\Entity\Program;
use App\Entity\SarRecommendation;
use App\Entity\User;
use App\Repository\AreaCoordinatorAssignmentRepository;
use App\Repository\InternalAccreditorAssignmentRepository;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

class DataScopeExtension implements QueryCollectionExtensionInterface, QueryItemExtensionInterface
{
    public function __construct(
        private Security $security,
        private InternalAccreditorAssignmentRepository $iaAssignmentRepository,
        private AreaCoordinatorAssignmentRepository $areaCoordinatorAssignmentRepository
    ) {}

    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $this->addWhere($queryBuilder, $resourceClass);
    }

    public function applyToItem(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, array $identifiers, ?Operation $operation = null, array $context = []): void
    {
        // Let write security / voters return 403 Forbidden rather than hiding items behind 404/400.
        if (ComplianceActivity::class === $resourceClass && ($operation instanceof Patch || $operation instanceof Delete)) {
            return;
        }
        if (AccreditationCycle::class === $resourceClass && $operation instanceof Patch) {
            return;
        }

        $rootOperation = $context['root_operation'] ?? null;
        if (
            AreaAssignment::class === $resourceClass
            && ($context['api_denormalize'] ?? false) === true
            && $rootOperation instanceof Operation
            && ComplianceActivity::class === $rootOperation->getClass()
        ) {
            return;
        }

        $this->addWhere($queryBuilder, $resourceClass);
    }

    private function addWhere(QueryBuilder $queryBuilder, string $resourceClass): void
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return;
        }

        // Notifications are ALWAYS scoped to the logged-in recipient, regardless of role.
        if (Notification::class === $resourceClass) {
            $rootAlias = $queryBuilder->getRootAliases()[0];
            $queryBuilder->andWhere(sprintf('%s.recipient = :currentUserId', $rootAlias));
            $queryBuilder->setParameter('currentUserId', $user->getId());
            return;
        }

        // QUAMC Admin, President, Campus Director, VPAA can see everything
        if ($this->security->isGranted('ROLE_QUAMC_ADMIN') ||
            $this->security->isGranted('ROLE_PRESIDENT') ||
            $this->security->isGranted('ROLE_CAMPUS_DIRECTOR') ||
            $this->security->isGranted('ROLE_VPAA')) {
            return;
        }

        $rootAlias = $queryBuilder->getRootAliases()[0];

        // Scoped roles with no assigned scope must see no data.
        if (
            ($this->security->isGranted('ROLE_PROGRAM_HEAD') && $user->getProgram() === null)
            || ($this->security->isGranted('ROLE_DEAN') && $user->getCollege() === null)
        ) {
            $queryBuilder->andWhere('1 = 0');
            return;
        }

        if ($this->security->isGranted('ROLE_INTERNAL_ACCREDITOR')
            && $this->iaAssignmentRepository->findOneBy(['internalAccreditor' => $user]) === null) {
            $queryBuilder->andWhere('1 = 0');
            return;
        }

        if ($this->security->isGranted('ROLE_AREA_COORDINATOR')
            && $this->areaCoordinatorAssignmentRepository->findOneBy(['areaCoordinator' => $user]) === null) {
            $queryBuilder->andWhere('1 = 0');
            return;
        }

        // --- PROGRAM HEAD SCOPE ---
        if ($this->security->isGranted('ROLE_PROGRAM_HEAD') && $user->getProgram()) {
            $programId = $user->getProgram()->getId();

            if (Program::class === $resourceClass) {
                $queryBuilder->andWhere(sprintf('%s.id = :programId', $rootAlias));
                $queryBuilder->setParameter('programId', $programId);
            } elseif (AccreditationCycle::class === $resourceClass) {
                $queryBuilder->andWhere(sprintf('%s.program = :programId', $rootAlias));
                $queryBuilder->setParameter('programId', $programId);
            } elseif (AreaAssignment::class === $resourceClass) {
                $queryBuilder->join(sprintf('%s.cycle', $rootAlias), 'cycle_ph');
                $queryBuilder->andWhere('cycle_ph.program = :programId');
                $queryBuilder->setParameter('programId', $programId);
            } elseif (ComplianceActivity::class === $resourceClass) {
                $queryBuilder->join(sprintf('%s.areaAssignment', $rootAlias), 'aa_ph');
                $queryBuilder->join('aa_ph.cycle', 'cycle_ph2');
                $queryBuilder->andWhere('cycle_ph2.program = :programId');
                $queryBuilder->setParameter('programId', $programId);
            } elseif (Evidence::class === $resourceClass) {
                $queryBuilder->leftJoin(sprintf('%s.activity', $rootAlias), 'act_ph');
                $queryBuilder->leftJoin('act_ph.areaAssignment', 'aa_ph2');
                $queryBuilder->leftJoin(sprintf('%s.areaAssignment', $rootAlias), 'aa_ph_direct');
                $queryBuilder->leftJoin('aa_ph2.cycle', 'cycle_ph3');
                $queryBuilder->leftJoin('aa_ph_direct.cycle', 'cycle_ph_direct');
                $queryBuilder->andWhere('(cycle_ph3.program = :programId OR cycle_ph_direct.program = :programId)');
                $queryBuilder->setParameter('programId', $programId);
                $queryBuilder->distinct();
            } elseif (SarRecommendation::class === $resourceClass) {
                $queryBuilder->join(sprintf('%s.areaAssignment', $rootAlias), 'aa_sar_ph');
                $queryBuilder->join('aa_sar_ph.cycle', 'cycle_sar_ph');
                $queryBuilder->andWhere('cycle_sar_ph.program = :programId');
                $queryBuilder->setParameter('programId', $programId);
            } elseif (MonitoringReport::class === $resourceClass) {
                $queryBuilder->join(sprintf('%s.cycle', $rootAlias), 'cycle_report_ph');
                $queryBuilder->andWhere('cycle_report_ph.program = :programId');
                $queryBuilder->setParameter('programId', $programId);
            }
        }

        // --- AREA COORDINATOR SCOPE ---
        // Area Coordinators see only the AreaAssignments (and activities) they are assigned to.
        if ($this->security->isGranted('ROLE_AREA_COORDINATOR')) {
            if (Program::class === $resourceClass) {
                $queryBuilder->join('App\Entity\AccreditationCycle', 'ac_program_cycle', 'WITH', 'ac_program_cycle.program = ' . $rootAlias);
                $queryBuilder->join('ac_program_cycle.areaAssignments', 'ac_program_area');
                $queryBuilder->join('App\Entity\AreaCoordinatorAssignment', 'ac_program_link', 'WITH', 'ac_program_link.areaAssignment = ac_program_area');
                $queryBuilder->andWhere('ac_program_link.areaCoordinator = :userId');
                $queryBuilder->setParameter('userId', $user->getId());
                $queryBuilder->distinct();
            } elseif (AreaAssignment::class === $resourceClass) {
                $queryBuilder->join('App\Entity\AreaCoordinatorAssignment', 'aca', 'WITH', sprintf('aca.areaAssignment = %s.id', $rootAlias));
                $queryBuilder->andWhere('aca.areaCoordinator = :userId');
                $queryBuilder->setParameter('userId', $user->getId());
            } elseif (ComplianceActivity::class === $resourceClass) {
                $queryBuilder->join('App\Entity\AreaCoordinatorAssignment', 'aca2', 'WITH', sprintf('aca2.areaAssignment = %s.areaAssignment', $rootAlias));
                $queryBuilder->andWhere('aca2.areaCoordinator = :userId');
                $queryBuilder->setParameter('userId', $user->getId());
            } elseif (Evidence::class === $resourceClass) {
                $queryBuilder->leftJoin(sprintf('%s.activity', $rootAlias), 'ev_activity_ac');
                $queryBuilder->leftJoin('ev_activity_ac.areaAssignment', 'ev_activity_aa_ac');
                $queryBuilder->leftJoin(sprintf('%s.areaAssignment', $rootAlias), 'ev_area_aa_ac');
                $queryBuilder->join(
                    'App\Entity\AreaCoordinatorAssignment',
                    'ev_aca',
                    'WITH',
                    '(ev_aca.areaAssignment = ev_activity_aa_ac.id OR ev_aca.areaAssignment = ev_area_aa_ac.id)'
                );
                $queryBuilder->andWhere('ev_aca.areaCoordinator = :userId');
                $queryBuilder->setParameter('userId', $user->getId());
                $queryBuilder->distinct();
            } elseif (AccreditationCycle::class === $resourceClass) {
                $queryBuilder->join(sprintf('%s.areaAssignments', $rootAlias), 'aa_ac');
                $queryBuilder->join('App\Entity\AreaCoordinatorAssignment', 'aca3', 'WITH', 'aca3.areaAssignment = aa_ac.id');
                $queryBuilder->andWhere('aca3.areaCoordinator = :userId');
                $queryBuilder->setParameter('userId', $user->getId());
                $queryBuilder->distinct();
            } elseif (SarRecommendation::class === $resourceClass) {
                $queryBuilder->join(sprintf('%s.areaAssignment', $rootAlias), 'ac_sar_area');
                $queryBuilder->join('App\Entity\AreaCoordinatorAssignment', 'ac_sar_link', 'WITH', 'ac_sar_link.areaAssignment = ac_sar_area');
                $queryBuilder->andWhere('ac_sar_link.areaCoordinator = :userId');
                $queryBuilder->setParameter('userId', $user->getId());
            } elseif (MonitoringReport::class === $resourceClass) {
                $queryBuilder->join(sprintf('%s.cycle', $rootAlias), 'ac_report_cycle');
                $queryBuilder->join('ac_report_cycle.areaAssignments', 'ac_report_area');
                $queryBuilder->join('App\Entity\AreaCoordinatorAssignment', 'ac_report_link', 'WITH', 'ac_report_link.areaAssignment = ac_report_area');
                $queryBuilder->andWhere('ac_report_link.areaCoordinator = :userId');
                $queryBuilder->setParameter('userId', $user->getId());
                $queryBuilder->distinct();
            }
        }

        // --- DEAN SCOPE ---
        if ($this->security->isGranted('ROLE_DEAN') && $user->getCollege()) {
            $collegeId = $user->getCollege()->getId();

            if (Program::class === $resourceClass) {
                $queryBuilder->andWhere(sprintf('%s.college = :collegeId', $rootAlias));
                $queryBuilder->setParameter('collegeId', $collegeId);
            } elseif (AccreditationCycle::class === $resourceClass) {
                $queryBuilder->join(sprintf('%s.program', $rootAlias), 'prog_dean');
                $queryBuilder->andWhere('prog_dean.college = :collegeId');
                $queryBuilder->setParameter('collegeId', $collegeId);
            } elseif (AreaAssignment::class === $resourceClass) {
                $queryBuilder->join(sprintf('%s.cycle', $rootAlias), 'cycle_dean');
                $queryBuilder->join('cycle_dean.program', 'prog_dean2');
                $queryBuilder->andWhere('prog_dean2.college = :collegeId');
                $queryBuilder->setParameter('collegeId', $collegeId);
            } elseif (ComplianceActivity::class === $resourceClass) {
                $queryBuilder->join(sprintf('%s.areaAssignment', $rootAlias), 'aa_dean');
                $queryBuilder->join('aa_dean.cycle', 'cycle_dean2');
                $queryBuilder->join('cycle_dean2.program', 'prog_dean3');
                $queryBuilder->andWhere('prog_dean3.college = :collegeId');
                $queryBuilder->setParameter('collegeId', $collegeId);
            } elseif (Evidence::class === $resourceClass) {
                $queryBuilder->leftJoin(sprintf('%s.activity', $rootAlias), 'act_dean');
                $queryBuilder->leftJoin('act_dean.areaAssignment', 'aa_dean2');
                $queryBuilder->leftJoin(sprintf('%s.areaAssignment', $rootAlias), 'aa_dean_direct');
                $queryBuilder->leftJoin('aa_dean2.cycle', 'cycle_dean3');
                $queryBuilder->leftJoin('aa_dean_direct.cycle', 'cycle_dean_direct');
                $queryBuilder->leftJoin('cycle_dean3.program', 'prog_dean4');
                $queryBuilder->leftJoin('cycle_dean_direct.program', 'prog_dean_direct');
                $queryBuilder->andWhere('(prog_dean4.college = :collegeId OR prog_dean_direct.college = :collegeId)');
                $queryBuilder->setParameter('collegeId', $collegeId);
                $queryBuilder->distinct();
            } elseif (SarRecommendation::class === $resourceClass) {
                $queryBuilder->join(sprintf('%s.areaAssignment', $rootAlias), 'aa_sar_dean');
                $queryBuilder->join('aa_sar_dean.cycle', 'cycle_sar_dean');
                $queryBuilder->join('cycle_sar_dean.program', 'prog_sar_dean');
                $queryBuilder->andWhere('prog_sar_dean.college = :collegeId');
                $queryBuilder->setParameter('collegeId', $collegeId);
            } elseif (MonitoringReport::class === $resourceClass) {
                $queryBuilder->join(sprintf('%s.cycle', $rootAlias), 'cycle_report_dean');
                $queryBuilder->join('cycle_report_dean.program', 'prog_report_dean');
                $queryBuilder->andWhere('prog_report_dean.college = :collegeId');
                $queryBuilder->setParameter('collegeId', $collegeId);
            }
        }

        // --- INTERNAL ACCREDITOR SCOPE ---
        if ($this->security->isGranted('ROLE_INTERNAL_ACCREDITOR')) {
            if (AccreditationCycle::class === $resourceClass) {
                $queryBuilder->join(
                    sprintf('%s.areaAssignments', $rootAlias),
                    'ia_area_cycle'
                );
                $queryBuilder->join(
                    'App\Entity\InternalAccreditorAssignment',
                    'iaa_cycle',
                    'WITH',
                    'iaa_cycle.areaAssignment = ia_area_cycle'
                );
                $queryBuilder->andWhere('iaa_cycle.internalAccreditor = :userId');
                $queryBuilder->setParameter('userId', $user->getId());
                $queryBuilder->distinct();
            } elseif (AreaAssignment::class === $resourceClass) {
                $queryBuilder->join(
                    'App\Entity\InternalAccreditorAssignment',
                    'iaa',
                    'WITH',
                    sprintf('iaa.areaAssignment = %s', $rootAlias)
                );
                $queryBuilder->andWhere('iaa.internalAccreditor = :userId');
                $queryBuilder->setParameter('userId', $user->getId());
            } elseif (ComplianceActivity::class === $resourceClass) {
                $queryBuilder->join(sprintf('%s.areaAssignment', $rootAlias), 'ia_aa');
                $queryBuilder->join(
                    'App\Entity\InternalAccreditorAssignment',
                    'iaa2',
                    'WITH',
                    'iaa2.areaAssignment = ia_aa'
                );
                $queryBuilder->andWhere('iaa2.internalAccreditor = :userId');
                $queryBuilder->setParameter('userId', $user->getId());
            } elseif (Evidence::class === $resourceClass) {
                $queryBuilder->leftJoin(sprintf('%s.activity', $rootAlias), 'ia_evidence_activity');
                $queryBuilder->leftJoin('ia_evidence_activity.areaAssignment', 'ia_evidence_activity_area');
                $queryBuilder->leftJoin(sprintf('%s.areaAssignment', $rootAlias), 'ia_evidence_direct_area');
                $queryBuilder->join(
                    'App\Entity\InternalAccreditorAssignment',
                    'ia_evidence_assignment',
                    'WITH',
                    '(ia_evidence_assignment.areaAssignment = ia_evidence_activity_area.id OR ia_evidence_assignment.areaAssignment = ia_evidence_direct_area.id)'
                );
                $queryBuilder->andWhere('ia_evidence_assignment.internalAccreditor = :userId');
                $queryBuilder->setParameter('userId', $user->getId());
                $queryBuilder->distinct();
            } elseif (MonitoringReport::class === $resourceClass) {
                $queryBuilder->join(sprintf('%s.cycle', $rootAlias), 'cycle_report_ia');
                $queryBuilder->join('cycle_report_ia.areaAssignments', 'ia_report_area');
                $queryBuilder->join(
                    'App\\Entity\\InternalAccreditorAssignment',
                    'iaa3',
                    'WITH',
                    'iaa3.areaAssignment = ia_report_area'
                );
                $queryBuilder->andWhere('iaa3.internalAccreditor = :userId');
                $queryBuilder->setParameter('userId', $user->getId());
                $queryBuilder->distinct();
            }
        }
    }
}
