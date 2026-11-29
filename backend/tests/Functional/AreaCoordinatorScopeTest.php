<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\AccreditationCycle;
use App\Entity\AreaAssignment;
use App\Entity\AreaCoordinatorAssignment;
use App\Entity\College;
use App\Entity\Evidence;
use App\Entity\Program;
use App\Entity\SarRecommendation;

/**
 * Real HTTP scoping tests proving Area Coordinator access is decided strictly
 * by AreaCoordinatorAssignment records, not by User.college or User.program.
 */
class AreaCoordinatorScopeTest extends ApiWebTestCase
{
    private College $college;
    private Program $program;
    private AccreditationCycle $cycle;
    private AreaAssignment $areaAssignmentA;
    private AreaAssignment $areaAssignmentB;
    private Evidence $evidenceA;
    private Evidence $evidenceB;
    private SarRecommendation $sarA;
    private SarRecommendation $sarB;

    protected function setUp(): void
    {
        parent::setUp();

        $fixture = $this->createBaseCycleFixture('2026-2027');
        $this->college = $fixture['college'];
        $this->program = $fixture['program'];
        $this->cycle = $fixture['cycle'];
        $this->areaAssignmentA = $fixture['assignmentA'];
        $this->areaAssignmentB = $fixture['assignmentB'];

        $uploader = $this->createUser('ROLE_QUAMC_ADMIN');

        $this->createApprovedActivity($this->areaAssignmentA, 'AC Area A Approved');
        $this->createApprovedActivity($this->areaAssignmentB, 'AC Area B Approved');

        $this->sarA = (new SarRecommendation())
            ->setAreaAssignment($this->areaAssignmentA)
            ->setRecommendationText('Assigned Area A recommendation');
        $this->sarB = (new SarRecommendation())
            ->setAreaAssignment($this->areaAssignmentB)
            ->setRecommendationText('Unassigned Area B recommendation');
        $this->em->persist($this->sarA);
        $this->em->persist($this->sarB);

        $this->evidenceA = $this->createEvidenceWithFile($this->areaAssignmentA, $uploader, 'ac-area-a');
        $this->evidenceB = $this->createEvidenceWithFile($this->areaAssignmentB, $uploader, 'ac-area-b');

        $this->em->flush();
    }

    public function testCoordinatorWithAreaAssignmentAndNullCollegeAndProgramAccessesOnlyAssignedAreaOverHttp(): void
    {
        $coordinator = $this->createUser('ROLE_AREA_COORDINATOR', null, null);
        $assignment = (new AreaCoordinatorAssignment())
            ->setAreaCoordinator($coordinator)
            ->setAreaAssignment($this->areaAssignmentA);
        $this->em->persist($assignment);
        $this->em->flush();

        self::assertNull($coordinator->getCollege());
        self::assertNull($coordinator->getProgram());

        $token = $this->login($coordinator->getEmail());

        // Cycles collection must include the cycle (must NOT be locked out by null college/program).
        $this->requestWithToken('GET', '/api/accreditation_cycles', $token);
        self::assertResponseStatusCodeSame(200);
        $cycles = $this->decodeHydraMembers();
        self::assertCount(1, $cycles);
        self::assertSame($this->cycle->getId(), $cycles[0]['id']);

        // Area assignments collection and item endpoints must expose ONLY areaA, not areaB in the same cycle.
        $this->requestWithToken('GET', '/api/area_assignments', $token);
        self::assertResponseStatusCodeSame(200);
        $areas = $this->decodeHydraMembers();
        self::assertCount(1, $areas);
        self::assertSame($this->areaAssignmentA->getId(), $areas[0]['id']);

        $this->requestWithToken('GET', '/api/area_assignments/' . $this->areaAssignmentA->getId(), $token);
        self::assertResponseStatusCodeSame(200);

        $this->requestWithToken('GET', '/api/area_assignments/' . $this->areaAssignmentB->getId(), $token);
        self::assertResponseStatusCodeSame(404);

        // SAR recommendations must also scope to assigned area only.
        $this->requestWithToken('GET', '/api/sar_recommendations', $token);
        self::assertResponseStatusCodeSame(200);
        $sarMembers = $this->decodeHydraMembers();
        self::assertCount(1, $sarMembers);
        self::assertSame('Assigned Area A recommendation', $sarMembers[0]['recommendationText']);

        $this->requestWithToken('GET', '/api/sar_recommendations/' . $this->sarA->getId(), $token);
        self::assertResponseStatusCodeSame(200);

        $this->requestWithToken('GET', '/api/sar_recommendations/' . $this->sarB->getId(), $token);
        self::assertResponseStatusCodeSame(404);

        // Gantt, Report, and Evidence download must allow assigned area and deny other area in same cycle.
        $this->requestWithToken('GET', '/api/gantt/' . $this->cycle->getId(), $token);
        self::assertResponseStatusCodeSame(200);
        $ganttTasks = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(1, $ganttTasks);
        self::assertStringContainsString('AC Area A Approved', $ganttTasks[0]['name']);

        $this->requestWithToken('GET', '/api/report/' . $this->cycle->getId(), $token);
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('content-type', 'application/pdf');

        $this->requestWithToken('GET', '/api/evidence/' . $this->evidenceA->getId() . '/download', $token);
        self::assertResponseStatusCodeSame(200);

        $this->requestWithToken('GET', '/api/evidence/' . $this->evidenceB->getId() . '/download', $token);
        self::assertResponseStatusCodeSame(403);
    }

    public function testCoordinatorWithMatchingCollegeAndProgramButNoAssignmentIsDeniedOverHttp(): void
    {
        $unassignedCoordinator = $this->createUser('ROLE_AREA_COORDINATOR', $this->college, $this->program);
        $this->em->flush();

        $token = $this->login($unassignedCoordinator->getEmail());

        $this->requestWithToken('GET', '/api/accreditation_cycles', $token);
        self::assertResponseStatusCodeSame(200);
        self::assertCount(0, $this->decodeHydraMembers());

        $this->requestWithToken('GET', '/api/area_assignments', $token);
        self::assertResponseStatusCodeSame(200);
        self::assertCount(0, $this->decodeHydraMembers());

        $this->requestWithToken('GET', '/api/sar_recommendations', $token);
        self::assertResponseStatusCodeSame(200);
        self::assertCount(0, $this->decodeHydraMembers());

        $this->requestWithToken('GET', '/api/gantt/' . $this->cycle->getId(), $token);
        self::assertResponseStatusCodeSame(403);

        $this->requestWithToken('GET', '/api/report/' . $this->cycle->getId(), $token);
        self::assertResponseStatusCodeSame(403);

        $this->requestWithToken('GET', '/api/evidence/' . $this->evidenceA->getId() . '/download', $token);
        self::assertResponseStatusCodeSame(403);
    }
}
