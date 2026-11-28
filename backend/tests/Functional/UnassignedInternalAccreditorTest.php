<?php

namespace App\Tests\Functional;

use App\Entity\AaccupArea;
use App\Entity\AccreditationCycle;
use App\Entity\AreaAssignment;
use App\Entity\College;
use App\Entity\Evidence;
use App\Entity\Program;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

class UnassignedInternalAccreditorTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private int $cycleId;
    private int $evidenceId;
    private string $token;
    private Evidence $evidence;
    private AreaAssignment $assignment;
    private AccreditationCycle $cycle;
    private AaccupArea $area;
    private Program $program;
    private College $college;
    private User $ia;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = $this->client->getContainer()->get(EntityManagerInterface::class);
        $this->entityManager->beginTransaction();

        $college = new College();
        $college->setName('Test College');
        $college->setCode('TEST');

        $program = new Program();
        $program->setName('Test Graduate Program');
        $program->setCode('TESTGRAD');
        $program->setCollege($college);
        $program->setAccreditationLevel('Level III');
        $program->setProgramType(Program::PROGRAM_TYPE_GRADUATE);

        $ia = new User();
        $ia->setEmail('unassigned-ia-' . bin2hex(random_bytes(4)) . '@test.local');
        $ia->setFirstName('Unassigned');
        $ia->setLastName('Accreditor');
        $ia->setRole('ROLE_INTERNAL_ACCREDITOR');
        $ia->setIsActive(true);
        $ia->setPassword(
            $this->client->getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($ia, 'TestPassword123!')
        );

        $cycle = new AccreditationCycle();
        $cycle->setProgram($program);
        $cycle->setAcademicYear('2026-2027');
        $cycle->setSarReceivedDate(new \DateTimeImmutable('2026-01-01'));
        $cycle->setAccreditationLevel('Level III');
        $cycle->setProgramType(Program::PROGRAM_TYPE_GRADUATE);
        $cycle->setAccreditationPhase(AccreditationCycle::PHASE_2);

        $area = new AaccupArea();
        $area->setAreaNumber('III');
        $area->setName('Instruction');
        $area->setFramework(AaccupArea::FRAMEWORK_STANDARD_10);
        $area->setCode('STANDARD_III');
        $area->setSortOrder(3);

        $assignment = new AreaAssignment();
        $assignment->setCycle($cycle);
        $assignment->setArea($area);

        $evidence = new Evidence();
        $evidence->setAreaAssignment($assignment);
        $evidence->setOriginalName('test.pdf');
        $evidence->setFileName('test.pdf');
        $evidence->setFileSize(10);
        $evidence->setMimeType('application/pdf');
        $evidence->setUploadedAt(new \DateTimeImmutable());
        $evidence->setUploadedBy($ia);

        $this->entityManager->persist($college);
        $this->entityManager->persist($program);
        $this->entityManager->persist($ia);
        $this->entityManager->persist($area);
        $this->entityManager->persist($cycle);
        $this->entityManager->persist($assignment);
        $this->entityManager->persist($evidence);
        $this->entityManager->flush();
        $this->entityManager->commit();

        $this->evidence = $evidence;
        $this->assignment = $assignment;
        $this->cycle = $cycle;
        $this->area = $area;
        $this->program = $program;
        $this->college = $college;
        $this->ia = $ia;

        $this->cycleId = (int) $cycle->getId();
        $this->evidenceId = (int) $evidence->getId();
        $this->token = $this->login($ia->getEmail(), 'TestPassword123!');
    }

    protected function tearDown(): void
    {
        $this->entityManager->clear();
        $evidence = $this->entityManager->find(Evidence::class, $this->evidenceId);
        $assignment = $this->entityManager->find(AreaAssignment::class, $this->assignment->getId());
        $cycle = $this->entityManager->find(AccreditationCycle::class, $this->cycleId);
        $ia = $this->entityManager->find(User::class, $this->ia->getId());
        $area = $this->entityManager->find(AaccupArea::class, $this->area->getId());
        $program = $this->entityManager->find(Program::class, $this->program->getId());
        $college = $this->entityManager->find(College::class, $this->college->getId());
        foreach ([$evidence, $assignment, $cycle, $ia, $area, $program, $college] as $entity) {
            if ($entity !== null) {
                $this->entityManager->remove($entity);
            }
        }
        $this->entityManager->flush();
        parent::tearDown();
    }

    public function testGanttDeniesUnassignedInternalAccreditor(): void
    {
        $this->client->request(
            'GET',
            '/api/gantt/' . $this->cycleId,
            server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->token]
        );

        self::assertResponseStatusCodeSame(403);
    }

    public function testReportDeniesUnassignedInternalAccreditor(): void
    {
        $this->client->request(
            'GET',
            '/api/report/' . $this->cycleId,
            server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->token]
        );

        self::assertResponseStatusCodeSame(403);
    }

    public function testEvidenceDownloadDeniesUnassignedInternalAccreditor(): void
    {
        $this->client->request(
            'GET',
            '/api/evidence/' . $this->evidenceId . '/download',
            server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->token]
        );

        self::assertResponseStatusCodeSame(403);
    }

    private function login(string $email, string $password): string
    {
        $this->client->request(
            'POST',
            '/api/auth/login',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['email' => $email, 'password' => $password], JSON_THROW_ON_ERROR)
        );

        self::assertResponseIsSuccessful();
        $data = json_decode($this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('token', $data);
        return $data['token'];
    }
}
