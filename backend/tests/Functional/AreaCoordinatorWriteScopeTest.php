<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\AreaAssignment;
use App\Entity\AreaCoordinatorAssignment;
use App\Entity\ComplianceActivity;

/**
 * Verifies Area Coordinator POST and PATCH authorization on /api/compliance_activities
 * for assigned vs. unassigned areas within the same accreditation cycle.
 */
class AreaCoordinatorWriteScopeTest extends ApiWebTestCase
{
    private AreaAssignment $areaA;
    private AreaAssignment $areaB;
    private ComplianceActivity $draftActivityA;
    private ComplianceActivity $draftActivityB;

    protected function setUp(): void
    {
        parent::setUp();

        $fixture = $this->createBaseCycleFixture('2026-2027');
        $this->areaA = $fixture['assignmentA'];
        $this->areaB = $fixture['assignmentB'];

        $this->draftActivityA = (new ComplianceActivity())
            ->setAreaAssignment($this->areaA)
            ->setTitle('Draft Activity Area A')
            ->setDescription('Editable by assigned AC')
            ->setStartDate(new \DateTimeImmutable('2026-02-01'))
            ->setEndDate(new \DateTimeImmutable('2026-03-01'))
            ->setState(ComplianceActivity::STATE_DRAFT);

        $this->draftActivityB = (new ComplianceActivity())
            ->setAreaAssignment($this->areaB)
            ->setTitle('Draft Activity Area B')
            ->setDescription('Not editable by AC assigned only to A')
            ->setStartDate(new \DateTimeImmutable('2026-02-01'))
            ->setEndDate(new \DateTimeImmutable('2026-03-01'))
            ->setState(ComplianceActivity::STATE_DRAFT);

        $this->em->persist($this->draftActivityA);
        $this->em->persist($this->draftActivityB);
        $this->em->flush();
    }

    public function testAreaCoordinatorPostAndPatchAllowedForAssignedAreaAnd403ForUnassignedAreaInSameCycle(): void
    {
        $coordinator = $this->createUser('ROLE_AREA_COORDINATOR', null, null);
        $link = (new AreaCoordinatorAssignment())
            ->setAreaCoordinator($coordinator)
            ->setAreaAssignment($this->areaA);
        $this->em->persist($link);
        $this->em->flush();

        $token = $this->login($coordinator->getEmail());

        // Assigned area POST -> 201 Created
        $this->client->request(
            'POST',
            '/api/compliance_activities',
            server: [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
                'CONTENT_TYPE' => 'application/ld+json',
                'HTTP_ACCEPT' => 'application/ld+json',
            ],
            content: json_encode([
                'areaAssignment' => '/api/area_assignments/' . $this->areaA->getId(),
                'title' => 'New Assigned Area Activity',
                'description' => 'Created by AC',
                'startDate' => '2026-02-10',
                'endDate' => '2026-02-20',
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(201);

        // Assigned area PATCH -> 200 OK
        $this->client->request(
            'PATCH',
            '/api/compliance_activities/' . $this->draftActivityA->getId(),
            server: [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
                'CONTENT_TYPE' => 'application/merge-patch+json',
                'HTTP_ACCEPT' => 'application/ld+json',
            ],
            content: json_encode([
                'title' => 'Updated Assigned Area Activity',
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(200);

        // Unassigned area in SAME cycle POST -> must be 403 Forbidden
        $this->client->request(
            'POST',
            '/api/compliance_activities',
            server: [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
                'CONTENT_TYPE' => 'application/ld+json',
                'HTTP_ACCEPT' => 'application/ld+json',
            ],
            content: json_encode([
                'areaAssignment' => '/api/area_assignments/' . $this->areaB->getId(),
                'title' => 'Unauthorized Area B Activity',
                'description' => 'Should be denied',
                'startDate' => '2026-02-10',
                'endDate' => '2026-02-20',
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(403);

        // Unassigned area in SAME cycle PATCH -> must be 403 Forbidden
        $this->client->request(
            'PATCH',
            '/api/compliance_activities/' . $this->draftActivityB->getId(),
            server: [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
                'CONTENT_TYPE' => 'application/merge-patch+json',
                'HTTP_ACCEPT' => 'application/ld+json',
            ],
            content: json_encode([
                'title' => 'Unauthorized Area B Update',
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(403);
        // Reassigning an assigned activity to an unassigned area in the same cycle -> must be 403 Forbidden
        $this->client->request(
            'PATCH',
            '/api/compliance_activities/' . $this->draftActivityA->getId(),
            server: [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
                'CONTENT_TYPE' => 'application/merge-patch+json',
                'HTTP_ACCEPT' => 'application/ld+json',
            ],
            content: json_encode([
                'areaAssignment' => '/api/area_assignments/' . $this->areaB->getId(),
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(403);
    }
}
