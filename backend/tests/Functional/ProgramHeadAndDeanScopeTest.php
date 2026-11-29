<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\AaccupArea;
use App\Entity\AccreditationCycle;
use App\Entity\AreaAssignment;
use App\Entity\AreaCoordinatorAssignment;
use App\Entity\College;
use App\Entity\ComplianceActivity;
use App\Entity\Evidence;
use App\Entity\InternalAccreditorAssignment;
use App\Entity\Program;
use App\Entity\SarRecommendation;
use App\Entity\User;

/**
 * Functional HTTP tests for Program Head, Dean, and cross-cycle /api/gantt scoping.
 */
class ProgramHeadAndDeanScopeTest extends ApiWebTestCase
{
    private College $collegeOne;
    private College $collegeTwo;
    private Program $programOne;
    private Program $programTwoSameCollege;
    private Program $programThreeOtherCollege;
    private AccreditationCycle $cycleOne;
    private AccreditationCycle $cycleTwoSameCollege;
    private AccreditationCycle $cycleThreeOtherCollege;
    private AreaAssignment $aaOneA;
    private AreaAssignment $aaOneB;
    private AreaAssignment $aaTwo;
    private AreaAssignment $aaThree;
    private ComplianceActivity $actOneA;
    private ComplianceActivity $actOneB;
    private ComplianceActivity $actTwo;
    private ComplianceActivity $actThree;
    private SarRecommendation $sarOne;
    private SarRecommendation $sarTwo;
    private SarRecommendation $sarThree;
    private Evidence $evOneActivity;
    private Evidence $evOneArea;
    private Evidence $evTwoActivity;
    private Evidence $evTwoArea;
    private Evidence $evThreeActivity;
    private Evidence $evThreeArea;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = $this->createUser('ROLE_QUAMC_ADMIN');

        $fixture = $this->createBaseCycleFixture('2026-2027');
        $this->collegeOne = $fixture['college'];
        $this->programOne = $fixture['program'];
        $this->cycleOne = $fixture['cycle'];
        $this->aaOneA = $fixture['assignmentA'];
        $this->aaOneB = $fixture['assignmentB'];

        // Second program in the SAME college (tests PH isolation from same-college peers and Dean visibility).
        $this->programTwoSameCollege = (new Program())
            ->setName('College One Second Program')
            ->setCode('C1P2')
            ->setCollege($this->collegeOne)
            ->setAccreditationLevel('Level III')
            ->setProgramType(Program::PROGRAM_TYPE_UNDERGRADUATE);
        $this->cycleTwoSameCollege = (new AccreditationCycle())
            ->setProgram($this->programTwoSameCollege)
            ->setAcademicYear('2026-2027')
            ->setSarReceivedDate(new \DateTimeImmutable('2026-02-01'))
            ->setAccreditationLevel('Level III')
            ->setProgramType(Program::PROGRAM_TYPE_UNDERGRADUATE)
            ->setAccreditationPhase(AccreditationCycle::PHASE_2);
        $areaTwo = (new AaccupArea())
            ->setAreaNumber('X')
            ->setName('Administration')
            ->setFramework(AaccupArea::FRAMEWORK_STANDARD_10)
            ->setCode('STANDARD_X_P2')
            ->setSortOrder(10);
        $this->aaTwo = (new AreaAssignment())->setCycle($this->cycleTwoSameCollege)->setArea($areaTwo);

        // Second college and program (tests Dean isolation from other colleges).
        $this->collegeTwo = (new College())
            ->setName('Other Test College')
            ->setCode('OTC2');
        $this->programThreeOtherCollege = (new Program())
            ->setName('College Two Program')
            ->setCode('C2P1')
            ->setCollege($this->collegeTwo)
            ->setAccreditationLevel('Level III')
            ->setProgramType(Program::PROGRAM_TYPE_GRADUATE);
        $this->cycleThreeOtherCollege = (new AccreditationCycle())
            ->setProgram($this->programThreeOtherCollege)
            ->setAcademicYear('2026-2027')
            ->setSarReceivedDate(new \DateTimeImmutable('2026-03-01'))
            ->setAccreditationLevel('Level III')
            ->setProgramType(Program::PROGRAM_TYPE_GRADUATE)
            ->setAccreditationPhase(AccreditationCycle::PHASE_2);
        $areaThree = (new AaccupArea())
            ->setAreaNumber('I')
            ->setName('Vision and Mission')
            ->setFramework(AaccupArea::FRAMEWORK_STANDARD_10)
            ->setCode('STANDARD_I_P3')
            ->setSortOrder(1);
        $this->aaThree = (new AreaAssignment())->setCycle($this->cycleThreeOtherCollege)->setArea($areaThree);

        foreach ([
            $this->programTwoSameCollege,
            $this->cycleTwoSameCollege,
            $areaTwo,
            $this->aaTwo,
            $this->collegeTwo,
            $this->programThreeOtherCollege,
            $this->cycleThreeOtherCollege,
            $areaThree,
            $this->aaThree,
        ] as $entity) {
            $this->em->persist($entity);
        }

        $this->actOneA = $this->createApprovedActivity($this->aaOneA, 'P1 Area A Activity');
        $this->actOneB = $this->createApprovedActivity($this->aaOneB, 'P1 Area B Activity');
        $this->actTwo = $this->createApprovedActivity($this->aaTwo, 'P2 Same College Activity');
        $this->actThree = $this->createApprovedActivity($this->aaThree, 'P3 Other College Activity');

        $this->sarOne = (new SarRecommendation())
            ->setAreaAssignment($this->aaOneA)
            ->setRecommendationText('Program One SAR Recommendation');
        $this->sarTwo = (new SarRecommendation())
            ->setAreaAssignment($this->aaTwo)
            ->setRecommendationText('Program Two SAR Recommendation');
        $this->sarThree = (new SarRecommendation())
            ->setAreaAssignment($this->aaThree)
            ->setRecommendationText('Program Three SAR Recommendation');
        foreach ([$this->sarOne, $this->sarTwo, $this->sarThree] as $sar) {
            $this->em->persist($sar);
        }

        $this->evOneActivity = $this->createEvidenceWithFile($this->aaOneA, $admin, 'p1-act')
            ->setAreaAssignment(null)
            ->setActivity($this->actOneA);
        $this->evOneArea = $this->createEvidenceWithFile($this->aaOneA, $admin, 'p1-area');

        $this->evTwoActivity = $this->createEvidenceWithFile($this->aaTwo, $admin, 'p2-act')
            ->setAreaAssignment(null)
            ->setActivity($this->actTwo);
        $this->evTwoArea = $this->createEvidenceWithFile($this->aaTwo, $admin, 'p2-area');

        $this->evThreeActivity = $this->createEvidenceWithFile($this->aaThree, $admin, 'p3-act')
            ->setAreaAssignment(null)
            ->setActivity($this->actThree);
        $this->evThreeArea = $this->createEvidenceWithFile($this->aaThree, $admin, 'p3-area');

        $this->em->flush();
    }

    public function testProgramHeadSeesOnlyOwnProgramCyclesActivitiesSarAndBothEvidenceLevels(): void
    {
        $programHead = $this->createUser('ROLE_PROGRAM_HEAD', $this->collegeOne, $this->programOne);
        $this->em->flush();

        $token = $this->login($programHead->getEmail());

        // Cycles: only Program One cycle
        $this->requestWithToken('GET', '/api/accreditation_cycles', $token);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$this->cycleOne->getId()], array_column($this->decodeHydraMembers(), 'id'));

        $this->requestWithToken('GET', '/api/accreditation_cycles/' . $this->cycleTwoSameCollege->getId(), $token);
        self::assertResponseStatusCodeSame(404);

        // Compliance activities: only Program One activities
        $this->requestWithToken('GET', '/api/compliance_activities', $token);
        self::assertResponseStatusCodeSame(200);
        $actIds = array_column($this->decodeHydraMembers(), 'id');
        sort($actIds);
        $expectedActIds = [$this->actOneA->getId(), $this->actOneB->getId()];
        sort($expectedActIds);
        self::assertSame($expectedActIds, $actIds);

        $this->requestWithToken('GET', '/api/compliance_activities/' . $this->actTwo->getId(), $token);
        self::assertResponseStatusCodeSame(404);

        // SAR recommendations: only Program One recommendations
        $this->requestWithToken('GET', '/api/sar_recommendations', $token);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$this->sarOne->getId()], array_column($this->decodeHydraMembers(), 'id'));

        $this->requestWithToken('GET', '/api/sar_recommendations/' . $this->sarTwo->getId(), $token);
        self::assertResponseStatusCodeSame(404);

        // Evidence: includes BOTH activity-level and area-level evidence for Program One only
        $this->requestWithToken('GET', '/api/evidence', $token);
        self::assertResponseStatusCodeSame(200);
        $evIds = array_column($this->decodeHydraMembers(), 'id');
        sort($evIds);
        $expectedEvIds = [$this->evOneActivity->getId(), $this->evOneArea->getId()];
        sort($expectedEvIds);
        self::assertSame($expectedEvIds, $evIds);

        $this->requestWithToken('GET', '/api/evidence?activity=' . $this->actTwo->getId(), $token);
        self::assertResponseStatusCodeSame(200);
        self::assertCount(0, $this->decodeHydraMembers());

        $this->requestWithToken('GET', '/api/evidence?areaAssignment=' . $this->aaTwo->getId(), $token);
        self::assertResponseStatusCodeSame(200);
        self::assertCount(0, $this->decodeHydraMembers());

        $this->requestWithToken('GET', '/api/evidence/' . $this->evTwoActivity->getId(), $token);
        self::assertResponseStatusCodeSame(404);
        $this->requestWithToken('GET', '/api/evidence/' . $this->evTwoArea->getId(), $token);
        self::assertResponseStatusCodeSame(404);

        // User fields in activity:read and assignment:read expose only id and fullName (no email)
        $this->requestWithToken('GET', '/api/compliance_activities/' . $this->actOneA->getId(), $token);
        self::assertResponseStatusCodeSame(200);
        $actPayload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $actUser = $actPayload['evidences'][0]['uploadedBy'] ?? [];
        self::assertArrayHasKey('id', $actUser);
        self::assertArrayHasKey('fullName', $actUser);
        self::assertArrayNotHasKey('email', $actUser);

        $this->requestWithToken('GET', '/api/area_assignments/' . $this->aaOneA->getId(), $token);
        self::assertResponseStatusCodeSame(200);
        $aaPayload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $aaUser = $aaPayload['complianceActivities'][0]['evidences'][0]['uploadedBy'] ?? [];
        self::assertArrayHasKey('id', $aaUser);
        self::assertArrayHasKey('fullName', $aaUser);
        self::assertArrayNotHasKey('email', $aaUser);

        $this->requestWithToken('GET', '/api/evidence/' . $this->evOneActivity->getId() . '/download', $token);
        self::assertResponseStatusCodeSame(200);
        $this->requestWithToken('GET', '/api/evidence/' . $this->evOneArea->getId() . '/download', $token);
        self::assertResponseStatusCodeSame(200);
        $this->requestWithToken('GET', '/api/evidence/' . $this->evTwoActivity->getId() . '/download', $token);
        self::assertResponseStatusCodeSame(403);
        $this->requestWithToken('GET', '/api/evidence/' . $this->evTwoArea->getId() . '/download', $token);
        self::assertResponseStatusCodeSame(403);
    }

    public function testDeanSeesOnlyOwnCollegeCyclesActivitiesSarAndBothEvidenceLevels(): void
    {
        $dean = $this->createUser('ROLE_DEAN', $this->collegeOne, null);
        $this->em->flush();

        $token = $this->login($dean->getEmail());

        // Cycles: both College One cycles, never College Two
        $this->requestWithToken('GET', '/api/accreditation_cycles', $token);
        self::assertResponseStatusCodeSame(200);
        $cycleIds = array_column($this->decodeHydraMembers(), 'id');
        sort($cycleIds);
        $expectedCycles = [$this->cycleOne->getId(), $this->cycleTwoSameCollege->getId()];
        sort($expectedCycles);
        self::assertSame($expectedCycles, $cycleIds);

        $this->requestWithToken('GET', '/api/accreditation_cycles/' . $this->cycleThreeOtherCollege->getId(), $token);
        self::assertResponseStatusCodeSame(404);

        // Compliance activities: only College One activities
        $this->requestWithToken('GET', '/api/compliance_activities', $token);
        self::assertResponseStatusCodeSame(200);
        $actIds = array_column($this->decodeHydraMembers(), 'id');
        sort($actIds);
        $expectedActs = [$this->actOneA->getId(), $this->actOneB->getId(), $this->actTwo->getId()];
        sort($expectedActs);
        self::assertSame($expectedActs, $actIds);

        $this->requestWithToken('GET', '/api/compliance_activities/' . $this->actThree->getId(), $token);
        self::assertResponseStatusCodeSame(404);

        // SAR recommendations: only College One recommendations
        $this->requestWithToken('GET', '/api/sar_recommendations', $token);
        self::assertResponseStatusCodeSame(200);
        $sarIds = array_column($this->decodeHydraMembers(), 'id');
        sort($sarIds);
        $expectedSars = [$this->sarOne->getId(), $this->sarTwo->getId()];
        sort($expectedSars);
        self::assertSame($expectedSars, $sarIds);

        $this->requestWithToken('GET', '/api/sar_recommendations/' . $this->sarThree->getId(), $token);
        self::assertResponseStatusCodeSame(404);

        // Evidence: includes BOTH activity-level and area-level evidence for College One only
        $this->requestWithToken('GET', '/api/evidence', $token);
        self::assertResponseStatusCodeSame(200);
        $evIds = array_column($this->decodeHydraMembers(), 'id');
        sort($evIds);
        $expectedEvs = [
            $this->evOneActivity->getId(),
            $this->evOneArea->getId(),
            $this->evTwoActivity->getId(),
            $this->evTwoArea->getId(),
        ];
        sort($expectedEvs);
        self::assertSame($expectedEvs, $evIds);

        $this->requestWithToken('GET', '/api/evidence?activity=' . $this->actThree->getId(), $token);
        self::assertResponseStatusCodeSame(200);
        self::assertCount(0, $this->decodeHydraMembers());

        $this->requestWithToken('GET', '/api/evidence?areaAssignment=' . $this->aaThree->getId(), $token);
        self::assertResponseStatusCodeSame(200);
        self::assertCount(0, $this->decodeHydraMembers());

        $this->requestWithToken('GET', '/api/evidence/' . $this->evThreeActivity->getId(), $token);
        self::assertResponseStatusCodeSame(404);
        $this->requestWithToken('GET', '/api/evidence/' . $this->evThreeArea->getId(), $token);
        self::assertResponseStatusCodeSame(404);

        $this->requestWithToken('GET', '/api/evidence/' . $this->evTwoActivity->getId() . '/download', $token);
        self::assertResponseStatusCodeSame(200);
        $this->requestWithToken('GET', '/api/evidence/' . $this->evTwoArea->getId() . '/download', $token);
        self::assertResponseStatusCodeSame(200);
        $this->requestWithToken('GET', '/api/evidence/' . $this->evThreeActivity->getId() . '/download', $token);
        self::assertResponseStatusCodeSame(403);
        $this->requestWithToken('GET', '/api/evidence/' . $this->evThreeArea->getId() . '/download', $token);
        self::assertResponseStatusCodeSame(403);
    }

    public function testGanttAllActiveCyclesReturnsStrictlyScopedTasksAcrossRolesAndEmptyForUnscopedUser(): void
    {
        $dean = $this->createUser('ROLE_DEAN', $this->collegeOne, null);
        $programHead = $this->createUser('ROLE_PROGRAM_HEAD', $this->collegeOne, $this->programOne);
        $ac = $this->createUser('ROLE_AREA_COORDINATOR', null, null);
        $ia = $this->createUser('ROLE_INTERNAL_ACCREDITOR', null, null);
        $unscopedUser = $this->createUser('ROLE_PROGRAM_HEAD', null, null);

        $acLink = (new AreaCoordinatorAssignment())
            ->setAreaCoordinator($ac)
            ->setAreaAssignment($this->aaOneA);
        $iaLink = (new InternalAccreditorAssignment())
            ->setInternalAccreditor($ia)
            ->setProgram($this->programOne)
            ->setAreaAssignment($this->aaOneB);
        $this->em->persist($acLink);
        $this->em->persist($iaLink);
        $this->em->flush();

        // Dean: sees College One cycles (actOneA, actOneB, actTwo)
        $this->assertGanttActivityIds($dean, [
            $this->actOneA->getId(),
            $this->actOneB->getId(),
            $this->actTwo->getId(),
        ]);

        // Program Head: sees Program One cycle (actOneA, actOneB)
        $this->assertGanttActivityIds($programHead, [
            $this->actOneA->getId(),
            $this->actOneB->getId(),
        ]);

        // Area Coordinator: sees ONLY assigned aaOneA (actOneA)
        $this->assertGanttActivityIds($ac, [$this->actOneA->getId()]);

        // Internal Accreditor: sees ONLY assigned aaOneB (actOneB)
        $this->assertGanttActivityIds($ia, [$this->actOneB->getId()]);

        // Unscoped user: empty array
        $this->assertGanttActivityIds($unscopedUser, []);
    }

    public function testSingleComplianceActivityGetFromAnotherCollegeReturns404ForAllScopedRoles(): void
    {
        $dean = $this->createUser('ROLE_DEAN', $this->collegeOne, null);
        $ph = $this->createUser('ROLE_PROGRAM_HEAD', $this->collegeOne, $this->programOne);
        $ac = $this->createUser('ROLE_AREA_COORDINATOR', null, null);
        $ia = $this->createUser('ROLE_INTERNAL_ACCREDITOR', null, null);

        $this->em->persist((new AreaCoordinatorAssignment())->setAreaCoordinator($ac)->setAreaAssignment($this->aaOneA));
        $this->em->persist(
            (new InternalAccreditorAssignment())
                ->setInternalAccreditor($ia)
                ->setProgram($this->programOne)
                ->setAreaAssignment($this->aaOneA)
        );
        $this->em->flush();

        foreach ([$dean, $ph, $ac, $ia] as $user) {
            $token = $this->login($user->getEmail());
            $this->requestWithToken('GET', '/api/compliance_activities/' . $this->actThree->getId(), $token);
            self::assertResponseStatusCodeSame(
                404,
                sprintf('Expected 404 for %s reading other-college activity.', $user->getRole())
            );
        }
    }

    /**
     * @param list<int> $expectedActivityIds
     */
    private function assertGanttActivityIds(User $user, array $expectedActivityIds): void
    {
        $token = $this->login($user->getEmail());
        $this->requestWithToken('GET', '/api/gantt', $token);
        self::assertResponseStatusCodeSame(200);

        $tasks = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $actualIds = array_column($tasks, 'activityId');
        sort($actualIds);
        sort($expectedActivityIds);
        self::assertSame($expectedActivityIds, $actualIds);
    }
}
