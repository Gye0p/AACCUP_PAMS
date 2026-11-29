<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use ApiPlatform\Metadata\Post;
use App\Entity\AaccupArea;
use App\Entity\AccreditationCycle;
use App\Entity\AreaAssignment;
use App\Entity\AreaCoordinatorAssignment;
use App\Entity\College;
use App\Entity\ComplianceActivity;
use App\Entity\Evidence;
use App\Entity\InternalAccreditorAssignment;
use App\Entity\Program;
use App\Entity\User;
use App\Security\EvidenceUploadGuard;
use App\State\EvidenceProcessor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Functional HTTP tests for POST /api/evidence/upload role scoping,
 * area-level vs activity-level linking, and file validation.
 */
class EvidenceUploadTest extends ApiWebTestCase
{
    private College $collegeOne;
    private Program $programOne;
    private Program $programTwo;
    private AccreditationCycle $cycleOne;
    private AccreditationCycle $cycleTwo;
    private AreaAssignment $area1A;
    private AreaAssignment $area1B;
    private AreaAssignment $area2A;
    private ComplianceActivity $activity1A;
    private ComplianceActivity $activity1B;
    private ComplianceActivity $activity2A;

    /** @var list<string> */
    private array $localTempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $fixture = $this->createBaseCycleFixture('2026-2027');
        $this->collegeOne = $fixture['college'];
        $this->programOne = $fixture['program'];
        $this->cycleOne = $fixture['cycle'];
        $this->area1A = $fixture['assignmentA'];
        $this->area1B = $fixture['assignmentB'];

        $this->programTwo = (new Program())
            ->setName('Other Test Program')
            ->setCode('OTP2')
            ->setCollege($this->collegeOne)
            ->setAccreditationLevel('Level III')
            ->setProgramType(Program::PROGRAM_TYPE_UNDERGRADUATE);
        $this->cycleTwo = (new AccreditationCycle())
            ->setProgram($this->programTwo)
            ->setAcademicYear('2026-2027')
            ->setSarReceivedDate(new \DateTimeImmutable('2026-02-01'))
            ->setAccreditationLevel('Level III')
            ->setProgramType(Program::PROGRAM_TYPE_UNDERGRADUATE)
            ->setAccreditationPhase(AccreditationCycle::PHASE_2);
        $areaTwo = (new AaccupArea())
            ->setAreaNumber('IV')
            ->setName('Support to Students')
            ->setFramework(AaccupArea::FRAMEWORK_STANDARD_10)
            ->setCode('STANDARD_IV_UPLOAD')
            ->setSortOrder(4);
        $this->area2A = (new AreaAssignment())->setCycle($this->cycleTwo)->setArea($areaTwo);

        foreach ([$this->programTwo, $this->cycleTwo, $areaTwo, $this->area2A] as $entity) {
            $this->em->persist($entity);
        }

        $this->activity1A = $this->createActivity($this->area1A, 'Upload Activity 1A', ComplianceActivity::STATE_DRAFT);
        $this->activity1B = $this->createActivity($this->area1B, 'Upload Activity 1B', ComplianceActivity::STATE_DRAFT);
        $this->activity2A = $this->createActivity($this->area2A, 'Upload Activity 2A', ComplianceActivity::STATE_DRAFT);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        foreach ($this->localTempFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->localTempFiles = [];

        parent::tearDown();
    }

    public function testUploadAllowedForScopedProgramHeadAssignedCoordinatorAndAdminAtBothActivityAndAreaLevels(): void
    {
        $ph = $this->createUser('ROLE_PROGRAM_HEAD', $this->collegeOne, $this->programOne);
        $ac = $this->createUser('ROLE_AREA_COORDINATOR', null, null);
        $admin = $this->createUser('ROLE_QUAMC_ADMIN');
        $this->em->persist((new AreaCoordinatorAssignment())->setAreaCoordinator($ac)->setAreaAssignment($this->area1A));
        $this->em->flush();

        // Program Head: activity-level upload in own program -> 201
        $phToken = $this->login($ph->getEmail());
        $phUpload = $this->postUpload($phToken, $this->makeTempPdf('ph-act.pdf'), [
            'activityId' => (string) $this->activity1A->getId(),
            'originalName' => 'ph-activity-evidence.pdf',
        ]);
        self::assertResponseStatusCodeSame(201);
        $this->trackUploadedEvidenceFile($phUpload['fileName']);
        self::assertSame('ph-activity-evidence.pdf', $phUpload['originalName']);
        self::assertSame('application/pdf', $phUpload['mimeType']);
        self::assertNotEmpty($phUpload['uploadedAt']);

        $phEvidence = $this->em->find(Evidence::class, $phUpload['id']);
        self::assertInstanceOf(Evidence::class, $phEvidence);
        self::assertSame($this->activity1A->getId(), $phEvidence->getActivity()?->getId());
        self::assertNull($phEvidence->getAreaAssignment());

        // Area Coordinator: area-level upload in assigned area -> 201
        $acToken = $this->login($ac->getEmail());
        $acUpload = $this->postUpload($acToken, $this->makeTempPdf('ac-area.pdf'), [
            'areaAssignmentId' => (string) $this->area1A->getId(),
            'originalName' => 'ac-area-evidence.pdf',
        ]);
        self::assertResponseStatusCodeSame(201);
        $this->trackUploadedEvidenceFile($acUpload['fileName']);

        $acEvidence = $this->em->find(Evidence::class, $acUpload['id']);
        self::assertInstanceOf(Evidence::class, $acEvidence);
        self::assertNull($acEvidence->getActivity());
        self::assertSame($this->area1A->getId(), $acEvidence->getAreaAssignment()?->getId());

        // Admin: allowed on any program/area -> 201
        $adminToken = $this->login($admin->getEmail());
        $adminUpload = $this->postUpload($adminToken, $this->makeTempPdf('admin-act.pdf'), [
            'activityId' => (string) $this->activity2A->getId(),
        ]);
        self::assertResponseStatusCodeSame(201);
        $this->trackUploadedEvidenceFile($adminUpload['fileName']);
    }

    public function testUploadDeniedWith403ForWrongScopeDeanInternalAccreditorAndExecutives(): void
    {
        $ph = $this->createUser('ROLE_PROGRAM_HEAD', $this->collegeOne, $this->programOne);
        $ac = $this->createUser('ROLE_AREA_COORDINATOR', null, null);
        $dean = $this->createUser('ROLE_DEAN', $this->collegeOne, null);
        $ia = $this->createUser('ROLE_INTERNAL_ACCREDITOR', null, null);
        $president = $this->createUser('ROLE_PRESIDENT', null, null);
        $campusDirector = $this->createUser('ROLE_CAMPUS_DIRECTOR', null, null);
        $vpaa = $this->createUser('ROLE_VPAA', null, null);

        $this->em->persist((new AreaCoordinatorAssignment())->setAreaCoordinator($ac)->setAreaAssignment($this->area1A));
        $this->em->persist(
            (new InternalAccreditorAssignment())
                ->setInternalAccreditor($ia)
                ->setProgram($this->programOne)
                ->setAreaAssignment($this->area1A)
        );
        $this->em->flush();

        // Program Head on another program (activity and area level) -> 403
        $phToken = $this->login($ph->getEmail());
        $this->postUpload($phToken, $this->makeTempPdf('ph-denied-act.pdf'), [
            'activityId' => (string) $this->activity2A->getId(),
        ]);
        self::assertResponseStatusCodeSame(403);
        $this->postUpload($phToken, $this->makeTempPdf('ph-denied-area.pdf'), [
            'areaAssignmentId' => (string) $this->area2A->getId(),
        ]);
        self::assertResponseStatusCodeSame(403);

        // Area Coordinator on unassigned area (same cycle) -> 403
        $acToken = $this->login($ac->getEmail());
        $this->postUpload($acToken, $this->makeTempPdf('ac-denied-act.pdf'), [
            'activityId' => (string) $this->activity1B->getId(),
        ]);
        self::assertResponseStatusCodeSame(403);
        $this->postUpload($acToken, $this->makeTempPdf('ac-denied-area.pdf'), [
            'areaAssignmentId' => (string) $this->area1B->getId(),
        ]);
        self::assertResponseStatusCodeSame(403);

        // Dean, Internal Accreditor (even when assigned), and executive roles -> 403
        foreach ([$dean, $ia, $president, $campusDirector, $vpaa] as $user) {
            $token = $this->login($user->getEmail());
            $this->postUpload($token, $this->makeTempPdf('role-denied.pdf'), [
                'activityId' => (string) $this->activity1A->getId(),
            ]);
            self::assertResponseStatusCodeSame(
                403,
                sprintf('Expected 403 upload denial for %s.', $user->getRole())
            );
        }
    }

    public function testUploadRejectsDisallowedFileTypeAndFilesOver20Mb(): void
    {
        $ph = $this->createUser('ROLE_PROGRAM_HEAD', $this->collegeOne, $this->programOne);
        $this->em->flush();

        $token = $this->login($ph->getEmail());

        // Disallowed MIME type (text/plain) -> 400
        $txtPath = $this->tempPath('bad_ev', 'txt');
        file_put_contents($txtPath, "plain text is disallowed\n");
        $this->localTempFiles[] = $txtPath;
        $badTypeResponse = $this->postUpload($token, new UploadedFile($txtPath, 'notes.txt', 'text/plain', null, true), [
            'activityId' => (string) $this->activity1A->getId(),
        ]);
        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString('Only PDF, JPEG, PNG', (string) ($badTypeResponse['detail'] ?? ''));

        // File > 20 MB -> 400
        $largePath = $this->tempPath('big_ev', 'pdf');
        $fh = fopen($largePath, 'wb');
        self::assertNotFalse($fh);
        fwrite($fh, "%PDF-1.4\n");
        ftruncate($fh, (20 * 1024 * 1024) + 1024);
        fclose($fh);
        $this->localTempFiles[] = $largePath;

        $largeResponse = $this->postUpload($token, new UploadedFile($largePath, 'oversized.pdf', 'application/pdf', null, true), [
            'activityId' => (string) $this->activity1A->getId(),
        ]);
        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString('20 MB limit', (string) ($largeResponse['detail'] ?? ''));
    }

    public function testUploadByActivityStateForAllRolesAndAdminReopenTransition(): void
    {
        $ph = $this->createUser('ROLE_PROGRAM_HEAD', $this->collegeOne, $this->programOne);
        $ac = $this->createUser('ROLE_AREA_COORDINATOR', null, null);
        $admin = $this->createUser('ROLE_QUAMC_ADMIN');
        $dean = $this->createUser('ROLE_DEAN', $this->collegeOne, null);
        $ia = $this->createUser('ROLE_INTERNAL_ACCREDITOR', null, null);
        $president = $this->createUser('ROLE_PRESIDENT', null, null);
        $campusDirector = $this->createUser('ROLE_CAMPUS_DIRECTOR', null, null);
        $vpaa = $this->createUser('ROLE_VPAA', null, null);

        $this->em->persist((new AreaCoordinatorAssignment())->setAreaCoordinator($ac)->setAreaAssignment($this->area1A));
        $this->em->persist(
            (new InternalAccreditorAssignment())
                ->setInternalAccreditor($ia)
                ->setProgram($this->programOne)
                ->setAreaAssignment($this->area1A)
        );

        $byState = [
            ComplianceActivity::STATE_DRAFT => $this->activity1A,
            ComplianceActivity::STATE_NEEDS_REVISION => $this->createActivity($this->area1A, 'Revision Activity', ComplianceActivity::STATE_NEEDS_REVISION),
            ComplianceActivity::STATE_SUBMITTED => $this->createActivity($this->area1A, 'Submitted Activity', ComplianceActivity::STATE_SUBMITTED),
            ComplianceActivity::STATE_UNDER_REVIEW => $this->createActivity($this->area1A, 'Review Activity', ComplianceActivity::STATE_UNDER_REVIEW),
            ComplianceActivity::STATE_APPROVED => $this->createActivity($this->area1A, 'Approved Activity', ComplianceActivity::STATE_APPROVED),
            ComplianceActivity::STATE_COMPLETED => $this->createActivity($this->area1A, 'Completed Activity', ComplianceActivity::STATE_COMPLETED),
        ];
        $this->em->flush();

        $allowedRoles = [
            $ph->getEmail() => $this->login($ph->getEmail()),
            $ac->getEmail() => $this->login($ac->getEmail()),
            $admin->getEmail() => $this->login($admin->getEmail()),
        ];

        // draft & needs_revision: 201 for PH, AC, Admin
        foreach ([ComplianceActivity::STATE_DRAFT, ComplianceActivity::STATE_NEEDS_REVISION] as $openState) {
            foreach ($allowedRoles as $label => $token) {
                $uploaded = $this->postUpload($token, $this->makeTempPdf("open-{$openState}.pdf"), [
                    'activityId' => (string) $byState[$openState]->getId(),
                ]);
                self::assertResponseStatusCodeSame(201, sprintf('%s should upload in %s state.', $label, $openState));
                $this->trackUploadedEvidenceFile($uploaded['fileName']);
            }
        }

        // submitted, under_review, approved, completed: 422 for PH, AC, AND Admin
        foreach ([
            ComplianceActivity::STATE_SUBMITTED,
            ComplianceActivity::STATE_UNDER_REVIEW,
            ComplianceActivity::STATE_APPROVED,
            ComplianceActivity::STATE_COMPLETED,
        ] as $lockedState) {
            foreach ($allowedRoles as $label => $token) {
                $err = $this->postUpload($token, $this->makeTempPdf("locked-{$lockedState}.pdf"), [
                    'activityId' => (string) $byState[$lockedState]->getId(),
                ]);
                self::assertResponseStatusCodeSame(422, sprintf('%s must get 422 in %s state.', $label, $lockedState));
                self::assertSame(EvidenceUploadGuard::LOCKED_ACTIVITY_MESSAGE, $err['detail'] ?? null);
            }
        }

        // Disallowed roles remain 403 even in open or locked states
        foreach ([$dean, $ia, $president, $campusDirector, $vpaa] as $deniedUser) {
            $token = $this->login($deniedUser->getEmail());
            foreach ([ComplianceActivity::STATE_DRAFT, ComplianceActivity::STATE_APPROVED] as $state) {
                $this->postUpload($token, $this->makeTempPdf("denied-{$state}.pdf"), [
                    'activityId' => (string) $byState[$state]->getId(),
                ]);
                self::assertResponseStatusCodeSame(403, sprintf('%s must get 403 in %s state.', $deniedUser->getRole(), $state));
            }
        }

        // Non-admin cannot apply reopen transition -> 403
        $approvedId = $byState[ComplianceActivity::STATE_APPROVED]->getId();
        foreach ([$ph, $ac, $ia] as $nonAdmin) {
            $this->client->request(
                'PATCH',
                '/api/compliance_activities/' . $approvedId,
                server: [
                    'HTTP_AUTHORIZATION' => 'Bearer ' . $this->login($nonAdmin->getEmail()),
                    'CONTENT_TYPE' => 'application/merge-patch+json',
                    'HTTP_ACCEPT' => 'application/ld+json',
                ],
                content: json_encode(['transition' => 'reopen'], JSON_THROW_ON_ERROR),
            );
            self::assertResponseStatusCodeSame(403);
        }

        // Admin can reopen approved activity -> needs_revision -> uploads now allowed again
        $adminToken = $allowedRoles[$admin->getEmail()];
        $this->client->request(
            'PATCH',
            '/api/compliance_activities/' . $approvedId,
            server: [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $adminToken,
                'CONTENT_TYPE' => 'application/merge-patch+json',
                'HTTP_ACCEPT' => 'application/ld+json',
            ],
            content: json_encode(['transition' => 'reopen', 'reopenReason' => 'Missing evidence; reopening for revision.'], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(200);
        $reopened = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(ComplianceActivity::STATE_NEEDS_REVISION, $reopened['state']);

        $afterReopen = $this->postUpload($allowedRoles[$ac->getEmail()], $this->makeTempPdf('after-reopen.pdf'), [
            'activityId' => (string) $approvedId,
        ]);
        self::assertResponseStatusCodeSame(201);
        $this->trackUploadedEvidenceFile($afterReopen['fileName']);
    }

    public function testAreaLevelUploadAllowedWhileCycleActiveAndRejectedWhenInactiveAndInEvidenceProcessor(): void
    {
        $ph = $this->createUser('ROLE_PROGRAM_HEAD', $this->collegeOne, $this->programOne);
        $ac = $this->createUser('ROLE_AREA_COORDINATOR', null, null);
        $admin = $this->createUser('ROLE_QUAMC_ADMIN');
        $this->em->persist((new AreaCoordinatorAssignment())->setAreaCoordinator($ac)->setAreaAssignment($this->area1A));

        $approvedAct = $this->createActivity($this->area1A, 'Approved Area Act', ComplianceActivity::STATE_APPROVED);
        $this->em->flush();

        $dean = $this->createUser('ROLE_DEAN', $this->collegeOne, null);
        $this->em->flush();

        // Area-level upload allowed while cycle is active (even if activities in area are approved)
        foreach ([$ph, $ac, $admin] as $user) {
            $token = $this->login($user->getEmail());
            $uploaded = $this->postUpload($token, $this->makeTempPdf('area-active.pdf'), [
                'areaAssignmentId' => (string) $this->area1A->getId(),
            ]);
            self::assertResponseStatusCodeSame(201);
            $this->trackUploadedEvidenceFile($uploaded['fileName']);
        }

        // Test EvidenceProcessor path directly using the active container after HTTP reboots
        /** @var EntityManagerInterface $activeEm */
        $activeEm = $this->client->getContainer()->get(EntityManagerInterface::class);
        /** @var EvidenceProcessor $processor */
        $processor = $this->client->getContainer()->get(EvidenceProcessor::class);
        /** @var TokenStorageInterface $tokenStorage */
        $tokenStorage = $this->client->getContainer()->get(TokenStorageInterface::class);

        $activeAdmin = $activeEm->find(User::class, $admin->getId());
        $activeDean = $activeEm->find(User::class, $dean->getId());
        $activeApprovedAct = $activeEm->find(ComplianceActivity::class, $approvedAct->getId());
        $activeDraftAct = $activeEm->find(ComplianceActivity::class, $this->activity1A->getId());
        $activeArea1A = $activeEm->find(AreaAssignment::class, $this->area1A->getId());
        $activeCycleOne = $activeEm->find(AccreditationCycle::class, $this->cycleOne->getId());
        self::assertInstanceOf(User::class, $activeAdmin);
        self::assertInstanceOf(User::class, $activeDean);
        self::assertInstanceOf(ComplianceActivity::class, $activeApprovedAct);
        self::assertInstanceOf(ComplianceActivity::class, $activeDraftAct);
        self::assertInstanceOf(AreaAssignment::class, $activeArea1A);
        self::assertInstanceOf(AccreditationCycle::class, $activeCycleOne);

        $tokenStorage->setToken(new UsernamePasswordToken($activeAdmin, 'api', $activeAdmin->getRoles()));

        $lockedEvidence = (new Evidence())->setActivity($activeApprovedAct);
        try {
            $processor->process($lockedEvidence, new Post());
            self::fail('Expected EvidenceProcessor to reject locked activity.');
        } catch (UnprocessableEntityHttpException $e) {
            self::assertSame(EvidenceUploadGuard::LOCKED_ACTIVITY_MESSAGE, $e->getMessage());
        }

        // Non-active cycle rejects area-level uploads in BOTH EvidenceUploadController and EvidenceProcessor
        $activeCycleOne->setStatus(AccreditationCycle::STATUS_COMPLETED);
        $activeEm->flush();

        $inactiveAreaEvidence = (new Evidence())->setAreaAssignment($activeArea1A);
        try {
            $processor->process($inactiveAreaEvidence, new Post());
            self::fail('Expected EvidenceProcessor to reject area upload for completed cycle.');
        } catch (UnprocessableEntityHttpException $e) {
            self::assertStringContainsString('cycle is active', $e->getMessage());
        }

        $tokenStorage->setToken(new UsernamePasswordToken($activeDean, 'api', $activeDean->getRoles()));
        try {
            $processor->process((new Evidence())->setActivity($activeDraftAct), new Post());
            self::fail('Expected EvidenceProcessor to deny Dean.');
        } catch (AccessDeniedHttpException) {
            // expected 403
        }

        foreach ([$ph, $ac, $admin] as $user) {
            $token = $this->login($user->getEmail());
            $this->postUpload($token, $this->makeTempPdf('area-inactive.pdf'), [
                'areaAssignmentId' => (string) $this->area1A->getId(),
            ]);
            self::assertResponseStatusCodeSame(422);
        }
    }

    private function createActivity(AreaAssignment $aa, string $title, string $state): ComplianceActivity
    {
        $activity = (new ComplianceActivity())
            ->setAreaAssignment($aa)
            ->setTitle($title)
            ->setDescription('Evidence test activity')
            ->setStartDate(new \DateTimeImmutable('2026-02-01'))
            ->setEndDate(new \DateTimeImmutable('2026-03-01'))
            ->setState($state);
        $this->em->persist($activity);

        return $activity;
    }

    private function makeTempPdf(string $originalName): UploadedFile
    {
        $path = $this->tempPath('ev_test', 'pdf');
        file_put_contents(
            $path,
            "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Count 0/Kids[]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n"
        );
        $this->localTempFiles[] = $path;

        return new UploadedFile($path, $originalName, 'application/pdf', null, true);
    }

    private function tempPath(string $prefix, string $ext): string
    {
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    }

    /**
     * @param array<string, string> $params
     * @return array<string, mixed>
     */
    private function postUpload(string $token, UploadedFile $file, array $params): array
    {
        $this->client->request(
            'POST',
            '/api/evidence/upload',
            parameters: $params,
            files: ['file' => $file],
            server: [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
                'HTTP_ACCEPT' => 'application/json',
            ],
        );

        $content = (string) $this->client->getResponse()->getContent();
        if ($content === '') {
            return [];
        }

        return json_decode($content, true, 512, JSON_THROW_ON_ERROR);
    }
}
