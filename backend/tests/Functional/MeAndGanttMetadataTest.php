<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\AreaCoordinatorAssignment;
use App\Entity\InternalAccreditorAssignment;

/**
 * Verifies /api/me scope payload and enriched /api/gantt metadata needed by the UI.
 */
class MeAndGanttMetadataTest extends ApiWebTestCase
{
    public function testMeReturnsUserCollegeAndProgramAndGanttIncludesTooltipMetadata(): void
    {
        $fixture = $this->createBaseCycleFixture('2026-2027');
        $college = $fixture['college'];
        $program = $fixture['program'];
        $cycle = $fixture['cycle'];
        $assignmentA = $fixture['assignmentA'];
        $assignmentB = $fixture['assignmentB'];

        $programHead = $this->createUser('ROLE_PROGRAM_HEAD', $college, $program);
        $coordinator = $this->createUser('ROLE_AREA_COORDINATOR', null, null);
        $ia = $this->createUser('ROLE_INTERNAL_ACCREDITOR', null, null);

        $acLink = (new AreaCoordinatorAssignment())
            ->setAreaCoordinator($coordinator)
            ->setAreaAssignment($assignmentA);
        $iaLink = (new InternalAccreditorAssignment())
            ->setInternalAccreditor($ia)
            ->setProgram($program)
            ->setAreaAssignment($assignmentA);
        $this->em->persist($acLink);
        $this->em->persist($iaLink);

        $activityA = $this->createApprovedActivity($assignmentA, 'Syllabus alignment');
        $this->createApprovedActivity($assignmentB, 'Unassigned area activity');
        $evidence = $this->createEvidenceWithFile($assignmentA, $coordinator, 'syllabus');
        $evidence->setAreaAssignment(null)->setActivity($activityA);

        $this->em->flush();

        // /api/me for Program Head includes college and program.
        $phToken = $this->login($programHead->getEmail());
        $this->requestWithToken('GET', '/api/me', $phToken);
        self::assertResponseStatusCodeSame(200);
        $me = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($college->getCode(), $me['college']['code']);
        self::assertSame($program->getCode(), $me['program']['code']);

        // /api/gantt for IA returns only assigned area task with full tooltip metadata.
        $iaToken = $this->login($ia->getEmail());
        $this->requestWithToken('GET', '/api/gantt', $iaToken);
        self::assertResponseStatusCodeSame(200);
        $tasks = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(1, $tasks);
        self::assertSame($activityA->getId(), $tasks[0]['activityId']);
        self::assertSame($college->getCode(), $tasks[0]['collegeCode']);
        self::assertSame($program->getCode(), $tasks[0]['programCode']);
        self::assertSame(1, $tasks[0]['evidenceCount']);
        self::assertSame('Test User', $tasks[0]['personResponsible']);
        self::assertSame($cycle->getComplianceDeadline()->format('Y-m-d'), $tasks[0]['complianceDeadline']);
    }
}
