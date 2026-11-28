<?php

namespace App\Tests\State;

use App\Entity\AccreditationCycle;
use App\Entity\AreaAssignment;
use App\Entity\InternalAccreditorAssignment;
use App\Entity\User;
use App\Controller\GanttController;
use App\Controller\ReportController;
use App\Controller\EvidenceDownloadController;
use App\Repository\InternalAccreditorAssignmentRepository;
use App\Repository\AreaCoordinatorAssignmentRepository;
use App\Entity\College;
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

    public function testGanttEndpointDeniesUnassignedInternalAccreditor(): void
    {
        $repo = $this->createMock(InternalAccreditorAssignmentRepository::class);
        $repo->method('findOneBy')->willReturn(null);
        $controller = $this->getMockBuilder(GanttController::class)
            ->setConstructorArgs([$repo])
            ->onlyMethods(['isGranted'])
            ->getMock();
        $controller->method('isGranted')->willReturnCallback(
            fn (string $role) => $role === 'ROLE_INTERNAL_ACCREDITOR'
        );

        $cycle = new AccreditationCycle();
        $method = new \ReflectionMethod(GanttController::class, 'canViewCycle');
        self::assertFalse($method->invoke($controller, new User(), $cycle));
    }

    public function testReportEndpointDeniesUnassignedInternalAccreditor(): void
    {
        $repo = $this->createMock(InternalAccreditorAssignmentRepository::class);
        $repo->method('findOneBy')->willReturn(null);
        $controller = $this->getMockBuilder(ReportController::class)
            ->setConstructorArgs([$this->createMock(\Doctrine\ORM\EntityManagerInterface::class), $repo])
            ->onlyMethods(['isGranted'])
            ->getMock();
        $controller->method('isGranted')->willReturnCallback(
            fn (string $role) => $role === 'ROLE_INTERNAL_ACCREDITOR'
        );

        $cycle = new AccreditationCycle();
        $method = new \ReflectionMethod(ReportController::class, 'canViewCycle');
        self::assertFalse($method->invoke($controller, new User(), $cycle));
    }

    public function testEvidenceDownloadEndpointDeniesUnassignedInternalAccreditor(): void
    {
        $iaRepo = $this->createMock(InternalAccreditorAssignmentRepository::class);
        $iaRepo->method('findOneBy')->willReturn(null);
        $acRepo = $this->createMock(AreaCoordinatorAssignmentRepository::class);
        $controller = $this->getMockBuilder(EvidenceDownloadController::class)
            ->setConstructorArgs([$iaRepo, $acRepo])
            ->onlyMethods(['isGranted'])
            ->getMock();
        $controller->method('isGranted')->willReturnCallback(
            fn (string $role) => $role === 'ROLE_INTERNAL_ACCREDITOR'
        );

        $cycle = new AccreditationCycle();
        $area = new AreaAssignment();
        $area->setCycle($cycle);
        $method = new \ReflectionMethod(EvidenceDownloadController::class, 'canViewEvidence');
        self::assertFalse($method->invoke($controller, new User(), $cycle, $area));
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
        $scope = new DataScopeExtension($security, $iaRepo);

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

    public function testScopedRoleWithNoCollegeOrProgramSeesNoData(): void
    {
        foreach (['ROLE_PROGRAM_HEAD', 'ROLE_DEAN', 'ROLE_AREA_COORDINATOR'] as $role) {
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

            $scope = new DataScopeExtension($security, $iaRepo);
            $scope->applyToCollection(
                $builder,
                $this->createMock(QueryNameGeneratorInterface::class),
                \App\Entity\AccreditationCycle::class
            );
        }
    }
}
