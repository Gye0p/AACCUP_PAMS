<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\AccreditationCycle;
use App\Entity\AreaAssignment;
use App\Entity\Evidence;
use App\Entity\InternalAccreditorAssignment;
use App\Entity\Program;
use App\Entity\User;

/**
 * Functional HTTP tests for Internal Accreditor endpoint authorization and
 * area-level isolation on Gantt, report, and evidence download.
 */
class UnassignedInternalAccreditorTest extends ApiWebTestCase
{
    private Program $program;
    private AccreditationCycle $cycle;
    private AccreditationCycle $otherCycle;
    private AreaAssignment $areaAssignmentA;
    private AreaAssignment $areaAssignmentB;
    private Evidence $evidenceA;
    private Evidence $evidenceB;
    private User $ia;

    protected function setUp(): void
    {
        parent::setUp();

        $fixture = $this->createBaseCycleFixture('2026-2027');
        $this->program = $fixture['program'];
        $this->cycle = $fixture['cycle'];
        $this->areaAssignmentA = $fixture['assignmentA'];
        $this->areaAssignmentB = $fixture['assignmentB'];

        $this->ia = $this->createUser('ROLE_INTERNAL_ACCREDITOR');
        $uploader = $this->createUser('ROLE_QUAMC_ADMIN');

        $this->createApprovedActivity($this->areaAssignmentA, 'Area A Approved Activity');
        $this->createApprovedActivity($this->areaAssignmentB, 'Area B Approved Activity');

        $this->evidenceA = $this->createEvidenceWithFile($this->areaAssignmentA, $uploader, 'area-a');
        $this->evidenceB = $this->createEvidenceWithFile($this->areaAssignmentB, $uploader, 'area-b');

        $this->otherCycle = (new AccreditationCycle())
            ->setProgram($this->program)
            ->setAcademicYear('2027-2028')
            ->setSarReceivedDate(new \DateTimeImmutable('2027-01-01'))
            ->setAccreditationLevel('Level III')
            ->setProgramType(Program::PROGRAM_TYPE_GRADUATE)
            ->setAccreditationPhase(AccreditationCycle::PHASE_2);
        $otherCycleArea = (new AreaAssignment())->setCycle($this->otherCycle)->setArea($fixture['areaB']);

        $this->em->persist($this->otherCycle);
        $this->em->persist($otherCycleArea);
        $this->em->flush();
    }

    public function testGanttDeniesUnassignedInternalAccreditor(): void
    {
        $token = $this->login($this->ia->getEmail());

        $this->requestWithToken('GET', '/api/gantt/' . $this->cycle->getId(), $token);

        self::assertResponseStatusCodeSame(403);
    }

    public function testReportDeniesUnassignedInternalAccreditor(): void
    {
        $token = $this->login($this->ia->getEmail());

        $this->requestWithToken('GET', '/api/report/' . $this->cycle->getId(), $token);

        self::assertResponseStatusCodeSame(403);
    }

    public function testEvidenceDownloadDeniesUnassignedInternalAccreditor(): void
    {
        $token = $this->login($this->ia->getEmail());

        $this->requestWithToken('GET', '/api/evidence/' . $this->evidenceA->getId() . '/download', $token);

        self::assertResponseStatusCodeSame(403);
    }

    public function testAssignedInternalAccreditorGets200OnAssignedCycleAndScopedGanttActivities(): void
    {
        $this->assignIaToArea($this->areaAssignmentA);
        $token = $this->login($this->ia->getEmail());

        $this->requestWithToken('GET', '/api/gantt/' . $this->cycle->getId(), $token);
        self::assertResponseStatusCodeSame(200);

        $tasks = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $taskNames = array_column($tasks, 'name');
        self::assertCount(1, $taskNames);
        self::assertStringContainsString('Area A Approved Activity', $taskNames[0]);

        $this->requestWithToken('GET', '/api/gantt/' . $this->otherCycle->getId(), $token);
        self::assertResponseStatusCodeSame(403);
    }

    public function testAssignedInternalAccreditorGets200OnAssignedCycleReportAnd403OnUnassignedCycle(): void
    {
        $this->assignIaToArea($this->areaAssignmentA);
        $token = $this->login($this->ia->getEmail());

        $this->requestWithToken('GET', '/api/report/' . $this->cycle->getId(), $token);
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('content-type', 'application/pdf');
        self::assertStringStartsWith('%PDF-', (string) $this->client->getResponse()->getContent());

        $this->requestWithToken('GET', '/api/report/' . $this->otherCycle->getId(), $token);
        self::assertResponseStatusCodeSame(403);
    }

    public function testAssignedInternalAccreditorGets200ForAssignedAreaEvidenceAnd403ForAnotherAreaInSameCycle(): void
    {
        $this->assignIaToArea($this->areaAssignmentA);
        $token = $this->login($this->ia->getEmail());

        $this->requestWithToken('GET', '/api/evidence/' . $this->evidenceA->getId() . '/download', $token);
        self::assertResponseStatusCodeSame(200);

        // Same cycle, unassigned area: must still return 403.
        $this->requestWithToken('GET', '/api/evidence/' . $this->evidenceB->getId() . '/download', $token);
        self::assertResponseStatusCodeSame(403);
    }

    private function assignIaToArea(AreaAssignment $areaAssignment): void
    {
        $assignment = (new InternalAccreditorAssignment())
            ->setInternalAccreditor($this->ia)
            ->setProgram($this->program)
            ->setAreaAssignment($areaAssignment);

        $this->em->persist($assignment);
        $this->em->flush();
    }
}
