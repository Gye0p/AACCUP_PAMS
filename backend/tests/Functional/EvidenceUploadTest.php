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
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Functional HTTP tests for POST /api/evidence/upload role scoping,
 * area-level vs activity-level linking, and file validation.
 */
class EvidenceUploadTest extends ApiWebTestCase
{
    private College $collegeOne;
    private Program $programOne;
    private Program $programTwo;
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
        $this->area1A = $fixture['assignmentA'];
        $this->area1B = $fixture['assignmentB'];

        $this->programTwo = (new Program())
            ->setName('Other Test Program')
            ->setCode('OTP2')
            ->setCollege($this->collegeOne)
            ->setAccreditationLevel('Level III')
            ->setProgramType(Program::PROGRAM_TYPE_UNDERGRADUATE);
        $cycleTwo = (new AccreditationCycle())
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
        $this->area2A = (new AreaAssignment())->setCycle($cycleTwo)->setArea($areaTwo);

        foreach ([$this->programTwo, $cycleTwo, $areaTwo, $this->area2A] as $entity) {
            $this->em->persist($entity);
        }

        $this->activity1A = $this->createApprovedActivity($this->area1A, 'Upload Activity 1A');
        $this->activity1B = $this->createApprovedActivity($this->area1B, 'Upload Activity 1B');
        $this->activity2A = $this->createApprovedActivity($this->area2A, 'Upload Activity 2A');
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
