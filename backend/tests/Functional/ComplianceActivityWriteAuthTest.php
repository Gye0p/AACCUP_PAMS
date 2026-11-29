<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\AaccupArea;
use App\Entity\AccreditationCycle;
use App\Entity\AreaAssignment;
use App\Entity\AreaCoordinatorAssignment;
use App\Entity\College;
use App\Entity\ComplianceActivity;
use App\Entity\InternalAccreditorAssignment;
use App\Entity\Program;
use App\Entity\User;
use App\Security\Voter\ComplianceActivityVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Verifies HTTP write authorization across roles, cross-college IRIs,
 * IA workflow transitions + REVIEW voter, unauthenticated/deactivated users,
 * and ia_assignment:read email exposure.
 */
class ComplianceActivityWriteAuthTest extends ApiWebTestCase
{
    private College $collegeOne;
    private College $collegeTwo;
    private Program $programOne;
    private Program $programTwo;
    private AccreditationCycle $cycleOne;
    private AccreditationCycle $cycleTwo;
    private AreaAssignment $area1A;
    private AreaAssignment $area1B;
    private AreaAssignment $area2A;

    protected function setUp(): void
    {
        parent::setUp();

        $fixture = $this->createBaseCycleFixture('2026-2027');
        $this->collegeOne = $fixture['college'];
        $this->programOne = $fixture['program'];
        $this->cycleOne = $fixture['cycle'];
        $this->area1A = $fixture['assignmentA'];
        $this->area1B = $fixture['assignmentB'];

        $this->collegeTwo = (new College())
            ->setName('Second College')
            ->setCode('COL2');
        $this->programTwo = (new Program())
            ->setName('Second College Program')
            ->setCode('P2C2')
            ->setCollege($this->collegeTwo)
            ->setAccreditationLevel('Level III')
            ->setProgramType(Program::PROGRAM_TYPE_GRADUATE);
        $this->cycleTwo = (new AccreditationCycle())
            ->setProgram($this->programTwo)
            ->setAcademicYear('2026-2027')
            ->setSarReceivedDate(new \DateTimeImmutable('2026-02-01'))
            ->setAccreditationLevel('Level III')
            ->setProgramType(Program::PROGRAM_TYPE_GRADUATE)
            ->setAccreditationPhase(AccreditationCycle::PHASE_2);
        $areaTwo = (new AaccupArea())
            ->setAreaNumber('II')
            ->setName('Faculty')
            ->setFramework(AaccupArea::FRAMEWORK_STANDARD_10)
            ->setCode('STANDARD_II_C2')
            ->setSortOrder(2);
        $this->area2A = (new AreaAssignment())
            ->setCycle($this->cycleTwo)
            ->setArea($areaTwo);

        foreach ([$this->collegeTwo, $this->programTwo, $this->cycleTwo, $areaTwo, $this->area2A] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
    }

    public function testCrossCollegeAreaAssignmentIriOnPostIsDeniedForAcAndProgramHead(): void
    {
        $ac = $this->createUser('ROLE_AREA_COORDINATOR', null, null);
        $this->em->persist((new AreaCoordinatorAssignment())->setAreaCoordinator($ac)->setAreaAssignment($this->area1A));
        $ph = $this->createUser('ROLE_PROGRAM_HEAD', $this->collegeOne, $this->programOne);
        $this->em->flush();

        $crossCollegeIri = '/api/area_assignments/' . $this->area2A->getId();

        foreach ([$ac, $ph] as $user) {
            $token = $this->login($user->getEmail());
            $this->requestJson('POST', '/api/compliance_activities', $token, [
                'areaAssignment' => $crossCollegeIri,
                'title' => 'Cross-college unauthorized activity',
                'description' => 'Must be rejected',
                'startDate' => '2026-02-10',
                'endDate' => '2026-02-20',
            ]);
            self::assertContains(
                $this->client->getResponse()->getStatusCode(),
                [403, 422],
                sprintf('Expected 403 or 422 for %s cross-college POST.', $user->getRole())
            );
        }
    }

    public function testProgramHeadPatchAndDeleteScopedToOwnProgram(): void
    {
        $ownDraft = $this->createActivity($this->area1A, 'Own Draft Activity', ComplianceActivity::STATE_DRAFT);
        $otherProgramDraft = $this->createActivity($this->area2A, 'Other Program Draft', ComplianceActivity::STATE_DRAFT);
        $ph = $this->createUser('ROLE_PROGRAM_HEAD', $this->collegeOne, $this->programOne);
        $this->em->flush();

        $token = $this->login($ph->getEmail());

        // Other program PATCH and DELETE denied (403 or 404)
        $this->requestJson('PATCH', '/api/compliance_activities/' . $otherProgramDraft->getId(), $token, [
            'title' => 'Cross-program tamper',
        ]);
        self::assertContains($this->client->getResponse()->getStatusCode(), [403, 404]);

        $this->requestWithToken('DELETE', '/api/compliance_activities/' . $otherProgramDraft->getId(), $token);
        self::assertContains($this->client->getResponse()->getStatusCode(), [403, 404]);

        // Own program draft PATCH allowed (200)
        $this->requestJson('PATCH', '/api/compliance_activities/' . $ownDraft->getId(), $token, [
            'title' => 'Updated Own Draft Activity',
        ]);
        self::assertResponseStatusCodeSame(200);

        // Own program draft DELETE allowed (204)
        $this->requestWithToken('DELETE', '/api/compliance_activities/' . $ownDraft->getId(), $token);
        self::assertResponseStatusCodeSame(204);
    }

    public function testDeanAndExecutiveRolesReceive403OnPostPatchAndDelete(): void
    {
        $draftInCollege = $this->createActivity($this->area1A, 'College One Draft', ComplianceActivity::STATE_DRAFT);
        $draftOtherCollege = $this->createActivity($this->area2A, 'College Two Draft', ComplianceActivity::STATE_DRAFT);

        $dean = $this->createUser('ROLE_DEAN', $this->collegeOne, null);
        $president = $this->createUser('ROLE_PRESIDENT', null, null);
        $campusDirector = $this->createUser('ROLE_CAMPUS_DIRECTOR', null, null);
        $vpaa = $this->createUser('ROLE_VPAA', null, null);
        $this->em->flush();

        foreach ([$dean, $president, $campusDirector, $vpaa] as $user) {
            $token = $this->login($user->getEmail());

            $this->requestJson('POST', '/api/compliance_activities', $token, [
                'areaAssignment' => '/api/area_assignments/' . $this->area1A->getId(),
                'title' => 'Unauthorized write by ' . $user->getRole(),
                'description' => 'Must be forbidden',
                'startDate' => '2026-02-10',
                'endDate' => '2026-02-20',
            ]);
            self::assertResponseStatusCodeSame(403, 'Expected 403 POST for ' . $user->getRole());

            $this->requestJson('PATCH', '/api/compliance_activities/' . $draftInCollege->getId(), $token, [
                'title' => 'Unauthorized patch by ' . $user->getRole(),
            ]);
            self::assertResponseStatusCodeSame(403, 'Expected 403 PATCH for ' . $user->getRole());

            $this->requestWithToken('DELETE', '/api/compliance_activities/' . $draftInCollege->getId(), $token);
            self::assertResponseStatusCodeSame(403, 'Expected 403 DELETE for ' . $user->getRole());
        }

        // Also check Dean against another college's activity
        $deanToken = $this->login($dean->getEmail());
        $this->requestJson('POST', '/api/compliance_activities', $deanToken, [
            'areaAssignment' => '/api/area_assignments/' . $this->area2A->getId(),
            'title' => 'Dean cross-college POST',
            'startDate' => '2026-02-10',
            'endDate' => '2026-02-20',
        ]);
        self::assertResponseStatusCodeSame(403);

        $this->requestJson('PATCH', '/api/compliance_activities/' . $draftOtherCollege->getId(), $deanToken, [
            'title' => 'Dean cross-college PATCH',
        ]);
        self::assertResponseStatusCodeSame(403);

        $this->requestWithToken('DELETE', '/api/compliance_activities/' . $draftOtherCollege->getId(), $deanToken);
        self::assertResponseStatusCodeSame(403);
    }

    public function testInternalAccreditorApproveAndReturnAllowedOnlyForAssignedAreaAndVoterReviewChecksAssignment(): void
    {
        $ia = $this->createUser('ROLE_INTERNAL_ACCREDITOR', null, null);
        $this->em->persist(
            (new InternalAccreditorAssignment())
                ->setInternalAccreditor($ia)
                ->setProgram($this->programOne)
                ->setAreaAssignment($this->area1A)
        );

        $assignedToApprove = $this->createActivity($this->area1A, 'Assigned Approve', ComplianceActivity::STATE_UNDER_REVIEW);
        $assignedToReturn = $this->createActivity($this->area1A, 'Assigned Return', ComplianceActivity::STATE_UNDER_REVIEW);
        $sameCycleUnassigned = $this->createActivity($this->area1B, 'Same Cycle Unassigned', ComplianceActivity::STATE_UNDER_REVIEW);
        $otherCycleUnassigned = $this->createActivity($this->area2A, 'Other Cycle Unassigned', ComplianceActivity::STATE_UNDER_REVIEW);
        $this->em->flush();

        // Confirm ComplianceActivityVoter REVIEW branch does NOT return true unconditionally
        $voter = $this->client->getContainer()->get(ComplianceActivityVoter::class);
        $authToken = new UsernamePasswordToken($ia, 'api', $ia->getRoles());
        self::assertSame(
            ComplianceActivityVoter::ACCESS_GRANTED,
            $voter->vote($authToken, $assignedToApprove, [ComplianceActivityVoter::REVIEW])
        );
        self::assertSame(
            ComplianceActivityVoter::ACCESS_DENIED,
            $voter->vote($authToken, $sameCycleUnassigned, [ComplianceActivityVoter::REVIEW])
        );
        self::assertSame(
            ComplianceActivityVoter::ACCESS_DENIED,
            $voter->vote($authToken, $otherCycleUnassigned, [ComplianceActivityVoter::REVIEW])
        );

        $token = $this->login($ia->getEmail());

        // Assigned area: approve transition -> 200 (approved)
        $this->requestJson('PATCH', '/api/compliance_activities/' . $assignedToApprove->getId(), $token, [
            'transition' => 'approve',
        ]);
        self::assertResponseStatusCodeSame(200);
        $approvedData = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(ComplianceActivity::STATE_APPROVED, $approvedData['state']);

        // Assigned area: return (request_revision) transition -> 200 (needs_revision)
        $this->requestJson('PATCH', '/api/compliance_activities/' . $assignedToReturn->getId(), $token, [
            'transition' => 'request_revision',
        ]);
        self::assertResponseStatusCodeSame(200);
        $returnedData = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(ComplianceActivity::STATE_NEEDS_REVISION, $returnedData['state']);

        // Unassigned area in SAME cycle -> 403
        $this->requestJson('PATCH', '/api/compliance_activities/' . $sameCycleUnassigned->getId(), $token, [
            'transition' => 'approve',
        ]);
        self::assertResponseStatusCodeSame(403);

        $this->requestJson('PATCH', '/api/compliance_activities/' . $sameCycleUnassigned->getId(), $token, [
            'transition' => 'request_revision',
        ]);
        self::assertResponseStatusCodeSame(403);

        // Another cycle -> 403
        $this->requestJson('PATCH', '/api/compliance_activities/' . $otherCycleUnassigned->getId(), $token, [
            'transition' => 'approve',
        ]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testUnauthenticatedAndDeactivatedUsersRejectedOnWriteEndpoints(): void
    {
        $draft = $this->createActivity($this->area1A, 'Auth Guard Activity', ComplianceActivity::STATE_DRAFT);
        $ph = $this->createUser('ROLE_PROGRAM_HEAD', $this->collegeOne, $this->programOne);
        $this->em->flush();

        // Capture a valid JWT before deactivation to verify UserChecker rejects active tokens too
        $activeJwt = $this->login($ph->getEmail());

        // 1) Unauthenticated requests -> 401
        $this->requestJson('POST', '/api/compliance_activities', null, [
            'areaAssignment' => '/api/area_assignments/' . $this->area1A->getId(),
            'title' => 'Anon create',
            'startDate' => '2026-02-10',
            'endDate' => '2026-02-20',
        ]);
        self::assertResponseStatusCodeSame(401);

        $this->requestJson('PATCH', '/api/compliance_activities/' . $draft->getId(), null, ['title' => 'Anon edit']);
        self::assertResponseStatusCodeSame(401);

        $this->client->request('DELETE', '/api/compliance_activities/' . $draft->getId());
        self::assertResponseStatusCodeSame(401);

        $this->requestJson('PATCH', '/api/area-assignments/' . $this->area1A->getId() . '/ia-review', null, ['iaStatus' => 'approved']);
        self::assertResponseStatusCodeSame(401);

        $this->client->request('POST', '/api/evidence/upload');
        self::assertResponseStatusCodeSame(401);

        // 2) Deactivate user via active container's EM -> login blocked (401) and existing JWT rejected on writes (401)
        /** @var EntityManagerInterface $activeEm */
        $activeEm = $this->client->getContainer()->get(EntityManagerInterface::class);
        $reloadedPh = $activeEm->find(User::class, $ph->getId());
        self::assertInstanceOf(User::class, $reloadedPh);
        $reloadedPh->setIsActive(false);
        $activeEm->flush();
        self::assertSame(0, (int) $activeEm->getConnection()->fetchOne('SELECT is_active FROM users WHERE id = ?', [$ph->getId()]));

        $this->client->request(
            'POST',
            '/api/auth/login',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['email' => $ph->getEmail(), 'password' => 'TestPassword123!'], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(401);

        $this->requestJson('POST', '/api/compliance_activities', $activeJwt, [
            'areaAssignment' => '/api/area_assignments/' . $this->area1A->getId(),
            'title' => 'Deactivated create',
            'startDate' => '2026-02-10',
            'endDate' => '2026-02-20',
        ]);
        self::assertResponseStatusCodeSame(401);

        $this->requestJson('PATCH', '/api/compliance_activities/' . $draft->getId(), $activeJwt, ['title' => 'Deactivated edit']);
        self::assertResponseStatusCodeSame(401);

        $this->requestWithToken('DELETE', '/api/compliance_activities/' . $draft->getId(), $activeJwt);
        self::assertResponseStatusCodeSame(401);

        $this->requestJson('PATCH', '/api/area-assignments/' . $this->area1A->getId() . '/ia-review', $activeJwt, ['iaStatus' => 'approved']);
        self::assertResponseStatusCodeSame(401);

        $this->client->request('POST', '/api/evidence/upload', server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $activeJwt,
        ]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testIaAssignmentReadDoesNotExposeEmailAndUsersEndpointIsAdminOnly(): void
    {
        $admin = $this->createUser('ROLE_QUAMC_ADMIN');
        $ia = $this->createUser('ROLE_INTERNAL_ACCREDITOR');
        $otherIa = $this->createUser('ROLE_INTERNAL_ACCREDITOR');
        $ph = $this->createUser('ROLE_PROGRAM_HEAD', $this->collegeOne, $this->programOne);

        $otherLink = (new InternalAccreditorAssignment())
            ->setInternalAccreditor($otherIa)
            ->setProgram($this->programOne)
            ->setAreaAssignment($this->area1A);
        $ownLink = (new InternalAccreditorAssignment())
            ->setInternalAccreditor($ia)
            ->setProgram($this->programOne)
            ->setAreaAssignment($this->area1B);
        $this->em->persist($otherLink);
        $this->em->persist($ownLink);
        $this->em->flush();

        // IA reading /api/internal_accreditor_assignments must never receive emails
        $iaToken = $this->login($ia->getEmail());
        $this->requestWithToken('GET', '/api/internal_accreditor_assignments', $iaToken);
        self::assertResponseStatusCodeSame(200);
        $iaContent = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString($otherIa->getEmail(), $iaContent);
        self::assertStringNotContainsString($ia->getEmail(), $iaContent);
        $iaMembers = $this->decodeHydraMembers();
        self::assertCount(2, $iaMembers);
        self::assertIsString($iaMembers[0]['internalAccreditor']);

        $this->requestWithToken('GET', '/api/internal_accreditor_assignments/' . $otherLink->getId(), $iaToken);
        self::assertResponseStatusCodeSame(200);
        self::assertStringNotContainsString($otherIa->getEmail(), (string) $this->client->getResponse()->getContent());

        // Non-admins cannot read /api/users (which holds user:read email)
        foreach ([$iaToken, $this->login($ph->getEmail())] as $nonAdminToken) {
            $this->requestWithToken('GET', '/api/users', $nonAdminToken);
            self::assertResponseStatusCodeSame(403);
        }

        // Only admin sees /api/users emails; ia_assignment:read itself never serializes user emails
        $adminToken = $this->login($admin->getEmail());
        $this->requestWithToken('GET', '/api/internal_accreditor_assignments', $adminToken);
        self::assertResponseStatusCodeSame(200);
        self::assertStringNotContainsString($otherIa->getEmail(), (string) $this->client->getResponse()->getContent());

        $this->requestWithToken('GET', '/api/users', $adminToken);
        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString($otherIa->getEmail(), (string) $this->client->getResponse()->getContent());
    }

    public function testWorkflowStateGuardsAndEndToEndRevisionApprovalFlow(): void
    {
        $ph = $this->createUser('ROLE_PROGRAM_HEAD', $this->collegeOne, $this->programOne);
        $ac = $this->createUser('ROLE_AREA_COORDINATOR', null, null);
        $ia = $this->createUser('ROLE_INTERNAL_ACCREDITOR', null, null);
        $admin = $this->createUser('ROLE_QUAMC_ADMIN');

        $this->em->persist((new AreaCoordinatorAssignment())->setAreaCoordinator($ac)->setAreaAssignment($this->area1A));
        $this->em->persist(
            (new InternalAccreditorAssignment())
                ->setInternalAccreditor($ia)
                ->setProgram($this->programOne)
                ->setAreaAssignment($this->area1A)
        );

        $draft = $this->createActivity($this->area1A, 'Guard Draft Activity', ComplianceActivity::STATE_DRAFT);
        $approved = $this->createActivity($this->area1A, 'Guard Approved Activity', ComplianceActivity::STATE_APPROVED);
        $this->em->flush();

        $phToken = $this->login($ph->getEmail());
        $acToken = $this->login($ac->getEmail());
        $iaToken = $this->login($ia->getEmail());
        $adminToken = $this->login($admin->getEmail());

        // 1) Approve from draft is rejected (422 workflow for IA/Admin, 403 for PH)
        $this->requestJson('PATCH', '/api/compliance_activities/' . $draft->getId(), $iaToken, ['transition' => 'approve']);
        self::assertResponseStatusCodeSame(422);
        $this->requestJson('PATCH', '/api/compliance_activities/' . $draft->getId(), $adminToken, ['transition' => 'approve']);
        self::assertResponseStatusCodeSame(422);
        $this->requestJson('PATCH', '/api/compliance_activities/' . $draft->getId(), $phToken, ['transition' => 'approve']);
        self::assertResponseStatusCodeSame(403);

        // 2) Submit from approved is rejected (403 for PH/AC, 422 workflow for Admin)
        $this->requestJson('PATCH', '/api/compliance_activities/' . $approved->getId(), $phToken, ['transition' => 'submit']);
        self::assertResponseStatusCodeSame(403);
        $this->requestJson('PATCH', '/api/compliance_activities/' . $approved->getId(), $acToken, ['transition' => 'submit']);
        self::assertResponseStatusCodeSame(403);
        $this->requestJson('PATCH', '/api/compliance_activities/' . $approved->getId(), $adminToken, ['transition' => 'submit']);
        self::assertResponseStatusCodeSame(422);

        // 3) Editing an approved activity is rejected for PH and AC
        $this->requestJson('PATCH', '/api/compliance_activities/' . $approved->getId(), $phToken, ['title' => 'Edited Approved PH']);
        self::assertResponseStatusCodeSame(403);
        $this->requestJson('PATCH', '/api/compliance_activities/' . $approved->getId(), $acToken, ['title' => 'Edited Approved AC']);
        self::assertResponseStatusCodeSame(403);

        // 4) Allowed path: draft -> submit -> start_review -> request_revision -> edit -> submit -> start_review -> approve
        $this->requestJson('PATCH', '/api/compliance_activities/' . $draft->getId(), $phToken, ['transition' => 'submit']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(ComplianceActivity::STATE_SUBMITTED, $this->decodeJson()['state']);

        $this->requestJson('PATCH', '/api/compliance_activities/' . $draft->getId(), $iaToken, ['transition' => 'start_review']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(ComplianceActivity::STATE_UNDER_REVIEW, $this->decodeJson()['state']);

        $this->requestJson('PATCH', '/api/compliance_activities/' . $draft->getId(), $iaToken, [
            'transition' => 'request_revision',
            'iaComments' => 'Include signed attendance sheet.',
        ]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(ComplianceActivity::STATE_NEEDS_REVISION, $this->decodeJson()['state']);

        $this->requestJson('PATCH', '/api/compliance_activities/' . $draft->getId(), $acToken, [
            'title' => 'Guard Draft Activity (Revised)',
        ]);
        self::assertResponseStatusCodeSame(200);
        $edited = $this->decodeJson();
        self::assertSame('Guard Draft Activity (Revised)', $edited['title']);
        self::assertSame(ComplianceActivity::STATE_NEEDS_REVISION, $edited['state']);

        $this->requestJson('PATCH', '/api/compliance_activities/' . $draft->getId(), $acToken, ['transition' => 'submit']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(ComplianceActivity::STATE_SUBMITTED, $this->decodeJson()['state']);

        $this->requestJson('PATCH', '/api/compliance_activities/' . $draft->getId(), $iaToken, ['transition' => 'start_review']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(ComplianceActivity::STATE_UNDER_REVIEW, $this->decodeJson()['state']);

        $this->requestJson('PATCH', '/api/compliance_activities/' . $draft->getId(), $iaToken, ['transition' => 'approve']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(ComplianceActivity::STATE_APPROVED, $this->decodeJson()['state']);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function createActivity(AreaAssignment $aa, string $title, string $state): ComplianceActivity
    {
        $activity = (new ComplianceActivity())
            ->setAreaAssignment($aa)
            ->setTitle($title)
            ->setDescription('Write test activity')
            ->setStartDate(new \DateTimeImmutable('2026-02-01'))
            ->setEndDate(new \DateTimeImmutable('2026-03-01'))
            ->setState($state);
        $this->em->persist($activity);

        return $activity;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function requestJson(string $method, string $uri, ?string $token, array $payload): void
    {
        $contentType = $method === 'PATCH' ? 'application/merge-patch+json' : 'application/ld+json';
        $server = [
            'CONTENT_TYPE' => $contentType,
            'HTTP_ACCEPT' => 'application/ld+json',
        ];
        if ($token !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        }

        $this->client->request(
            $method,
            $uri,
            server: $server,
            content: json_encode($payload, JSON_THROW_ON_ERROR),
        );
    }
}
