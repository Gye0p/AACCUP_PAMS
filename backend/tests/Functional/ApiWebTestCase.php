<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\AaccupArea;
use App\Entity\AccreditationCycle;
use App\Entity\AreaAssignment;
use App\Entity\College;
use App\Entity\ComplianceActivity;
use App\Entity\Evidence;
use App\Entity\Program;
use App\Entity\User;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Shared base class for HTTP functional tests.
 *
 * Ensures the *_test database exists and builds a fresh schema directly from
 * Doctrine ORM metadata once per PHPUnit process, without copying dev data.
 */
abstract class ApiWebTestCase extends WebTestCase
{
    protected KernelBrowser $client;
    protected EntityManagerInterface $em;

    /** @var list<string> */
    private array $tempUploadFiles = [];

    private static bool $schemaInitialized = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = static::createClient();
        $this->em = $this->client->getContainer()->get(EntityManagerInterface::class);

        $this->ensureFreshTestSchema();
        $this->wipeTestTables();
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->em)) {
                $this->wipeTestTables();
                $this->em->clear();
            }
        } finally {
            foreach ($this->tempUploadFiles as $filePath) {
                if (is_file($filePath)) {
                    @unlink($filePath);
                }
            }
            $this->tempUploadFiles = [];

            parent::tearDown();
        }
    }

    protected function createUser(
        string $role,
        ?College $college = null,
        ?Program $program = null,
        string $password = 'TestPassword123!'
    ): User {
        $hasher = $this->client->getContainer()->get(UserPasswordHasherInterface::class);
        $suffix = bin2hex(random_bytes(4));

        $user = (new User())
            ->setEmail(strtolower(str_replace('ROLE_', '', $role)) . '-' . $suffix . '@test.local')
            ->setFirstName('Test')
            ->setLastName('User')
            ->setRole($role)
            ->setCollege($college)
            ->setProgram($program)
            ->setIsActive(true);
        $user->setPassword($hasher->hashPassword($user, $password));

        $this->em->persist($user);

        return $user;
    }

    protected function trackUploadedEvidenceFile(string $fileName): void
    {
        $uploadDir = (string) $this->client->getContainer()->getParameter('app.evidence_upload_dir');
        if (!str_ends_with(str_replace('\\', '/', $uploadDir), '/var/uploads/evidence_test')) {
            throw new \RuntimeException(sprintf('Refusing to track test evidence outside evidence_test: "%s".', $uploadDir));
        }

        $this->tempUploadFiles[] = $uploadDir . '/' . $fileName;
    }

    protected function createEvidenceWithFile(
        AreaAssignment $areaAssignment,
        User $uploadedBy,
        string $prefix = 'evidence'
    ): Evidence {
        $uploadDir = (string) $this->client->getContainer()->getParameter('app.evidence_upload_dir');
        if (!str_ends_with(str_replace('\\', '/', $uploadDir), '/var/uploads/evidence_test')) {
            throw new \RuntimeException(sprintf('Refusing to write test evidence into non-test directory "%s".', $uploadDir));
        }
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0777, true);
        }

        $fileName = $prefix . '-' . bin2hex(random_bytes(6)) . '.pdf';
        $fullPath = $uploadDir . '/' . $fileName;
        file_put_contents($fullPath, "%PDF-1.4\n% Test evidence file\n");
        $this->tempUploadFiles[] = $fullPath;

        $evidence = (new Evidence())
            ->setAreaAssignment($areaAssignment)
            ->setOriginalName($prefix . '.pdf')
            ->setFileName($fileName)
            ->setFileSize(filesize($fullPath) ?: 28)
            ->setMimeType('application/pdf')
            ->setUploadedAt(new \DateTimeImmutable())
            ->setUploadedBy($uploadedBy);

        $this->em->persist($evidence);

        return $evidence;
    }

    protected function createApprovedActivity(AreaAssignment $areaAssignment, string $title): ComplianceActivity
    {
        $activity = (new ComplianceActivity())
            ->setAreaAssignment($areaAssignment)
            ->setTitle($title)
            ->setDescription('Functional test activity')
            ->setStartDate(new \DateTimeImmutable('2026-02-01'))
            ->setEndDate(new \DateTimeImmutable('2026-03-01'))
            ->setState(ComplianceActivity::STATE_APPROVED);

        $this->em->persist($activity);

        return $activity;
    }

    protected function createBaseCycleFixture(string $academicYear = '2026-2027'): array
    {
        $suffix = bin2hex(random_bytes(4));

        $college = (new College())
            ->setName('Test College ' . $suffix)
            ->setCode('TC' . $suffix);

        $program = (new Program())
            ->setName('Test Graduate Program ' . $suffix)
            ->setCode('TP' . $suffix)
            ->setCollege($college)
            ->setAccreditationLevel('Level III')
            ->setProgramType(Program::PROGRAM_TYPE_GRADUATE);

        $cycle = (new AccreditationCycle())
            ->setProgram($program)
            ->setAcademicYear($academicYear)
            ->setSarReceivedDate(new \DateTimeImmutable('2026-01-01'))
            ->setAccreditationLevel('Level III')
            ->setProgramType(Program::PROGRAM_TYPE_GRADUATE)
            ->setAccreditationPhase(AccreditationCycle::PHASE_2);

        $areaA = (new AaccupArea())
            ->setAreaNumber('III')
            ->setName('Instruction')
            ->setFramework(AaccupArea::FRAMEWORK_STANDARD_10)
            ->setCode('STANDARD_III_' . $suffix)
            ->setSortOrder(3);

        $areaB = (new AaccupArea())
            ->setAreaNumber('V')
            ->setName('Research')
            ->setFramework(AaccupArea::FRAMEWORK_STANDARD_10)
            ->setCode('STANDARD_V_' . $suffix)
            ->setSortOrder(5);

        $assignmentA = (new AreaAssignment())->setCycle($cycle)->setArea($areaA);
        $assignmentB = (new AreaAssignment())->setCycle($cycle)->setArea($areaB);

        foreach ([$college, $program, $cycle, $areaA, $areaB, $assignmentA, $assignmentB] as $entity) {
            $this->em->persist($entity);
        }

        return [
            'college' => $college,
            'program' => $program,
            'cycle' => $cycle,
            'areaA' => $areaA,
            'areaB' => $areaB,
            'assignmentA' => $assignmentA,
            'assignmentB' => $assignmentB,
        ];
    }

    protected function login(string $email, string $password = 'TestPassword123!'): string
    {
        $this->client->request(
            'POST',
            '/api/auth/login',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['email' => $email, 'password' => $password], JSON_THROW_ON_ERROR),
        );

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('token', $data);

        return $data['token'];
    }

    protected function requestWithToken(string $method, string $uri, string $token): void
    {
        $this->client->request($method, $uri, server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            'HTTP_ACCEPT' => 'application/ld+json',
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function decodeHydraMembers(): array
    {
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $payload['hydra:member'] ?? $payload['member'] ?? [];
    }

    private function ensureFreshTestSchema(): void
    {
        if (self::$schemaInitialized) {
            return;
        }

        $connection = $this->em->getConnection();
        $params = $connection->getParams();
        $dbName = $this->assertTestDatabaseName($params['dbname'] ?? null);

        $adminParams = $params;
        unset($adminParams['dbname'], $adminParams['path'], $adminParams['url']);

        $adminConnection = DriverManager::getConnection($adminParams, $connection->getConfiguration());
        try {
            $schemaManager = $adminConnection->createSchemaManager();
            if (!in_array($dbName, $schemaManager->listDatabases(), true)) {
                $schemaManager->createDatabase($dbName);
            }
        } finally {
            $adminConnection->close();
        }

        $metadatas = $this->em->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->em);
        $schemaTool->dropDatabase();
        $schemaTool->createSchema($metadatas);

        self::$schemaInitialized = true;
    }

    private function wipeTestTables(): void
    {
        $connection = $this->em->getConnection();
        $params = $connection->getParams();
        $this->assertTestDatabaseName($params['dbname'] ?? null);

        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($connection->createSchemaManager()->listTableNames() as $tableName) {
                $connection->executeStatement(sprintf('DELETE FROM `%s`', str_replace('`', '``', $tableName)));
            }
        } finally {
            $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    private function assertTestDatabaseName(?string $dbName): string
    {
        if (!is_string($dbName) || !str_ends_with($dbName, '_test')) {
            throw new \RuntimeException(sprintf(
                'Refusing to initialize or wipe non-test database "%s".',
                (string) $dbName
            ));
        }

        return $dbName;
    }
}
