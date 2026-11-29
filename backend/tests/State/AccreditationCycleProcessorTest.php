<?php

namespace App\Tests\State;

use App\Entity\AccreditationCycle;
use App\Entity\AreaAssignment;
use App\Entity\InternalAccreditorAssignment;
use App\Entity\AreaCoordinatorAssignment;
use App\Entity\User;
use App\Repository\AreaCoordinatorAssignmentRepository;
use App\Repository\InternalAccreditorAssignmentRepository;
use App\Doctrine\Extension\DataScopeExtension;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;
use App\State\AccreditationCycleProcessor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class AccreditationCycleProcessorTest extends TestCase
{
    public function testUndergraduateLevelThreeUsesInstructionAndExtension(): void
    {
        self::assertSame(['III', 'VI'], AccreditationCycleProcessor::mandatoryAreaNumbers('undergraduate'));
    }

    public function testGraduateLevelThreeUsesInstructionAndResearch(): void
    {
        self::assertSame(['III', 'V'], AccreditationCycleProcessor::mandatoryAreaNumbers('graduate'));
    }

    public function testStandardCycleUsesTenStandardAreas(): void
    {
        self::assertSame(
            ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X'],
            AccreditationCycleProcessor::standardAreaNumbers()
        );
    }

    public function testLevelFourUsesFiveOutcomeAreas(): void
    {
        self::assertSame(
            ['IV-1', 'IV-2', 'IV-3', 'IV-4', 'IV-5'],
            AccreditationCycleProcessor::levelFourOutcomeAreaNumbers()
        );
    }

    public function testUndergraduateLevelThreeAcceptsAllowedOptionalAreas(): void
    {
        AccreditationCycleProcessor::validateLevelThreeOptionalAreaCodes(
            ['STANDARD_V', 'STANDARD_VII'],
            'undergraduate'
        );
        self::assertTrue(true);
    }

    public function testGraduateLevelThreeAcceptsAllowedOptionalAreas(): void
    {
        AccreditationCycleProcessor::validateLevelThreeOptionalAreaCodes(
            ['STANDARD_VI', 'LEVEL3_CONSORTIA_LINKAGES'],
            'graduate'
        );
        self::assertTrue(true);
    }

    public function testLevelThreeRejectsDuplicateOptionalAreas(): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        AccreditationCycleProcessor::validateLevelThreeOptionalAreaCodes(
            ['STANDARD_V', 'STANDARD_V'],
            'undergraduate'
        );
    }

    public function testLevelThreeRejectsOneOptionalArea(): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        AccreditationCycleProcessor::validateLevelThreeOptionalAreaCodes(
            ['STANDARD_V'],
            'undergraduate'
        );
    }

    public function testUndergraduateLevelThreeRejectsMandatoryAreaOverlap(): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        AccreditationCycleProcessor::validateLevelThreeOptionalAreaCodes(
            ['STANDARD_VI', 'STANDARD_VII'],
            'undergraduate'
        );
    }

    public function testGraduateLevelThreeRejectsMandatoryAreaOverlap(): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        AccreditationCycleProcessor::validateLevelThreeOptionalAreaCodes(
            ['STANDARD_V', 'STANDARD_VII'],
            'graduate'
        );
    }

    public function testUnlockedOptionalAreaSelectionAllowsProgramHeadEdit(): void
    {
        AccreditationCycleProcessor::assertOptionalAreaSelectionEditable(false, true, false);
        self::assertTrue(true);
    }

    public function testLockedOptionalAreaSelectionRejectsProgramHeadEdit(): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        AccreditationCycleProcessor::assertOptionalAreaSelectionEditable(true, true, false);
    }

    public function testLockedOptionalAreaSelectionAllowsAdminEdit(): void
    {
        AccreditationCycleProcessor::assertOptionalAreaSelectionEditable(true, true, true);
        self::assertTrue(true);
    }

    public function testLockedOptionalAreaSelectionRejectsUnauthenticatedEdit(): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        AccreditationCycleProcessor::assertOptionalAreaSelectionEditable(true, false, false);
    }

    public function testPhaseTwoCycleCanReferencePhaseOneCycleForSarRecommendations(): void
    {
        $phaseOne = new AccreditationCycle();
        $phaseTwo = new AccreditationCycle();
        $phaseTwo->setPhaseOneCycle($phaseOne);

        self::assertSame($phaseOne, $phaseTwo->getSarSourceCycle());
    }

    public function testCycleWithoutPhaseOneLinkUsesItsOwnSarRecommendations(): void
    {
        $cycle = new AccreditationCycle();
        self::assertSame($cycle, $cycle->getSarSourceCycle());
    }

    public function testAssignedInternalAccreditorMatchesOnlyTheAssignedArea(): void
    {
        $assignedArea = new AreaAssignment();
        $otherArea = new AreaAssignment();
        $reflection = new \ReflectionProperty(AreaAssignment::class, 'id');
        $reflection->setValue($assignedArea, 10);
        $reflection->setValue($otherArea, 20);
        $assignment = new InternalAccreditorAssignment();
        $assignment->setAreaAssignment($assignedArea);

        self::assertFalse($assignment->appliesToArea($otherArea));
        self::assertTrue($assignment->appliesToArea($assignedArea));
    }

    public function testInternalAccreditorWithNoAreaAssignmentIsRejected(): void
    {
        $area = new AreaAssignment();
        $assignment = new InternalAccreditorAssignment();

        self::assertFalse($assignment->appliesToArea($area));
    }

    public function testOptionalAreaAuditFieldsRecordActorAndTime(): void
    {
        $cycle = new AccreditationCycle();
        $actor = new User();
        $selectedAt = new \DateTimeImmutable();

        $cycle->setOptionalAreasLocked(true);
        $cycle->setOptionalAreasSelectedBy($actor);
        $cycle->setOptionalAreasSelectedAt($selectedAt);

        self::assertTrue($cycle->isOptionalAreasLocked());
        self::assertSame($actor, $cycle->getOptionalAreasSelectedBy());
        self::assertSame($selectedAt, $cycle->getOptionalAreasSelectedAt());
    }

    public function testDashboardAndActivityCollectionDenyInternalAccreditorWithNoAssignments(): void
    {
        $user = new User();
        $user->setRole('ROLE_INTERNAL_ACCREDITOR');

        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);
        $security->method('isGranted')->willReturnCallback(
            fn (string $role) => $role === 'ROLE_INTERNAL_ACCREDITOR'
        );

        $iaRepo = $this->createMock(InternalAccreditorAssignmentRepository::class);
        $iaRepo->method('findOneBy')->willReturn(null);

        $builder = $this->createMock(QueryBuilder::class);
        $builder->method('getRootAliases')->willReturn(['dashboard_cycle']);
        $builder->expects($this->atLeastOnce())->method('andWhere')->with('1 = 0');

        $queryNameGenerator = $this->createMock(QueryNameGeneratorInterface::class);
        $acRepo = $this->createMock(AreaCoordinatorAssignmentRepository::class);
        $scope = new DataScopeExtension($security, $iaRepo, $acRepo);

        $scope->applyToCollection(
            $builder,
            $queryNameGenerator,
            \App\Entity\AccreditationCycle::class
        );
        $scope->applyToCollection(
            $builder,
            $queryNameGenerator,
            \App\Entity\ComplianceActivity::class
        );
    }

    /**
     * ROLE_PROGRAM_HEAD with no program and ROLE_DEAN with no college must see
     * no data: DataScopeExtension injects "1 = 0".
     *
     * ROLE_AREA_COORDINATOR is intentionally excluded here because Area Coordinator
     * access is decided by AreaCoordinatorAssignment records, not User.college/program.
     */
    public function testScopedRoleWithNoCollegeOrProgramSeesNoData(): void
    {
        foreach (['ROLE_PROGRAM_HEAD', 'ROLE_DEAN'] as $role) {
            $user = new User();
            $user->setRole($role);

            $security = $this->createMock(Security::class);
            $security->method('getUser')->willReturn($user);
            $security->method('isGranted')->willReturnCallback(
                fn (string $requested) => $requested === $role
            );

            $iaRepo = $this->createMock(InternalAccreditorAssignmentRepository::class);
            $builder = $this->createMock(QueryBuilder::class);
            $builder->method('getRootAliases')->willReturn(['root']);
            $builder->expects($this->once())->method('andWhere')->with('1 = 0');

            $acRepo = $this->createMock(AreaCoordinatorAssignmentRepository::class);
            $scope = new DataScopeExtension($security, $iaRepo, $acRepo);
            $scope->applyToCollection(
                $builder,
                $this->createMock(QueryNameGeneratorInterface::class),
                \App\Entity\AccreditationCycle::class
            );
        }
    }

    /**
     * An Area Coordinator with no AreaCoordinatorAssignment at all must see
     * no data: the unassigned-AC early-exit in DataScopeExtension injects
     * "1 = 0".
     */
    public function testUnassignedAreaCoordinatorSeesNoData(): void
    {
        $user = new User();
        $user->setRole('ROLE_AREA_COORDINATOR');

        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);
        $security->method('isGranted')->willReturnCallback(
            fn (string $role) => $role === 'ROLE_AREA_COORDINATOR'
        );

        $iaRepo = $this->createMock(InternalAccreditorAssignmentRepository::class);
        $acRepo = $this->createMock(AreaCoordinatorAssignmentRepository::class);
        $acRepo->method('findOneBy')->willReturn(null);

        $builder = $this->createMock(QueryBuilder::class);
        $builder->method('getRootAliases')->willReturn(['root']);
        $builder->expects($this->once())->method('andWhere')->with('1 = 0');

        $scope = new DataScopeExtension($security, $iaRepo, $acRepo);
        $scope->applyToCollection(
            $builder,
            $this->createMock(QueryNameGeneratorInterface::class),
            \App\Entity\AccreditationCycle::class
        );
    }

    /**
     * An Area Coordinator with an AreaCoordinatorAssignment and null college/program
     * must not hit "1 = 0"; DataScopeExtension must join AreaCoordinatorAssignment.
     * (End-to-end HTTP tests live in AreaCoordinatorScopeTest.)
     */
    public function testAssignedAreaCoordinatorWithNullCollegeAndProgramScopesByAssignment(): void
    {
        $user = new User();
        $user->setRole('ROLE_AREA_COORDINATOR');
        $userReflection = new \ReflectionProperty(User::class, 'id');
        $userReflection->setValue($user, 42);

        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);
        $security->method('isGranted')->willReturnCallback(
            fn (string $role) => $role === 'ROLE_AREA_COORDINATOR'
        );

        $iaRepo = $this->createMock(InternalAccreditorAssignmentRepository::class);
        $acRepo = $this->createMock(AreaCoordinatorAssignmentRepository::class);
        $acRepo->method('findOneBy')->willReturn(new AreaCoordinatorAssignment());

        $builder = $this->createMock(QueryBuilder::class);
        $builder->method('getRootAliases')->willReturn(['root']);
        $builder->expects($this->atLeastOnce())->method('join')->willReturnSelf();
        $builder->expects($this->once())->method('andWhere')->with('aca.areaCoordinator = :userId')->willReturnSelf();
        $builder->expects($this->once())->method('setParameter')->with('userId', 42)->willReturnSelf();

        $scope = new DataScopeExtension($security, $iaRepo, $acRepo);
        $scope->applyToCollection(
            $builder,
            $this->createMock(QueryNameGeneratorInterface::class),
            AreaAssignment::class
        );
    }
}
