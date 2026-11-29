<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\AaccupArea;
use App\Entity\AccreditationCycle;
use App\Entity\AreaAssignment;
use App\Entity\AreaCoordinatorAssignment;
use App\Entity\AuditLog;
use App\Entity\College;
use App\Entity\InternalAccreditorAssignment;
use App\Entity\Program;
use Doctrine\ORM\EntityManagerInterface;

/**
 * HTTP functional tests for Level III optional-area selection:
 *  - Launch cycle without optional areas (unlocked, 2 mandatory areas generated, programType derived from Program)
 *  - Program Head own program selects 2 allowed optional areas -> locked, 4 areas total, audit log recorded
 *  - Program Head own program rejected once locked (422), and rejected for invalid counts or mandatory overlap (422)
 *  - Program Head other program -> 403
 *  - Dean can GET the cycle and selection (read-only), PATCH -> 403
 *  - Area Coordinator, Internal Accreditor, President, Campus Director, VPAA -> PATCH 403
 *  - QUAMC Admin before and after lock -> requires non-empty reason (422 without reason, 200 with reason),
 *    syncs AreaAssignments, and records actor, time, and reason in AuditLog.
 */
class LevelThreeOptionalAreaSelectionTest extends ApiWebTestCase
{
    private College $college;
    private Program $undergradProgram;
    private Program $gradProgram;

    /** @var array<string, AaccupArea> */
    private array $areas = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->college = (new College())
            ->setName('College of Engineering and Sciences')
            ->setCode('CES');

        $this->undergradProgram = (new Program())
            ->setName('BS Information Technology')
            ->setCode('BSIT')
            ->setCollege($this->college)
            ->setAccreditationLevel('Level III')
            ->setProgramType(Program::PROGRAM_TYPE_UNDERGRADUATE);

        $this->gradProgram = (new Program())
            ->setName('MS Information Technology')
            ->setCode('MSIT')
            ->setCollege($this->college)
            ->setAccreditationLevel('Level III')
            ->setProgramType(Program::PROGRAM_TYPE_GRADUATE);

        $this->em->persist($this->college);
        $this->em->persist($this->undergradProgram);
        $this->em->persist($this->gradProgram);

        $areaDefs = [
            ['II', 'Faculty', AaccupArea::FRAMEWORK_STANDARD_10, 'STANDARD_II', 2],
            ['III', 'Curriculum and Instruction', AaccupArea::FRAMEWORK_STANDARD_10, 'STANDARD_III', 3],
            ['V', 'Research', AaccupArea::FRAMEWORK_STANDARD_10, 'STANDARD_V', 5],
            ['VI', 'Extension and Community Involvement', AaccupArea::FRAMEWORK_STANDARD_10, 'STANDARD_VI', 6],
            ['VII', 'Library', AaccupArea::FRAMEWORK_STANDARD_10, 'STANDARD_VII', 7],
            ['LICENSURE', 'Licensure Examination', AaccupArea::FRAMEWORK_LEVEL_III_PHASE2, 'LEVEL3_LICENSURE_EXAMINATION', 9],
            ['CONSORTIA', 'Consortia and Linkages', AaccupArea::FRAMEWORK_LEVEL_III_PHASE2, 'LEVEL3_CONSORTIA_LINKAGES', 10],
        ];

        foreach ($areaDefs as [$num, $name, $fw, $code, $sort]) {
            $area = (new AaccupArea())
                ->setAreaNumber($num)
                ->setName($name)
                ->setFramework($fw)
                ->setCode($code)
                ->setSortOrder($sort);
            $this->em->persist($area);
            $this->areas[$code] = $area;
        }

        $this->em->flush();
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function postCycle(string $token, array $body): array
    {
        $this->client->request(
            'POST',
            '/api/accreditation_cycles',
            server: [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
                'CONTENT_TYPE'       => 'application/ld+json',
                'HTTP_ACCEPT'        => 'application/ld+json',
            ],
            content: json_encode($body, JSON_THROW_ON_ERROR),
        );

        $content = (string) $this->client->getResponse()->getContent();
        return $content !== '' ? json_decode($content, true, 512, JSON_THROW_ON_ERROR) : [];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function patchCycle(string $token, int $cycleId, array $body): array
    {
        $this->client->request(
            'PATCH',
            '/api/accreditation_cycles/' . $cycleId,
            server: [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
                'CONTENT_TYPE'       => 'application/merge-patch+json',
                'HTTP_ACCEPT'        => 'application/ld+json',
            ],
            content: json_encode($body, JSON_THROW_ON_ERROR),
        );

        $content = (string) $this->client->getResponse()->getContent();
        return $content !== '' ? json_decode($content, true, 512, JSON_THROW_ON_ERROR) : [];
    }

    public function testLaunchLevelThreeWithoutOptionalAreasStartsUnlockedAndProgramHeadSelectsAndLocks(): void
    {
        $admin = $this->createUser('ROLE_QUAMC_ADMIN');
        $phOwn = $this->createUser('ROLE_PROGRAM_HEAD', $this->college, $this->undergradProgram);
        $dean = $this->createUser('ROLE_DEAN', $this->college, null);
        $this->em->flush();

        // 1. Admin launches Level III cycle without optionalAreaIds or programType
        $adminToken = $this->login($admin->getEmail());
        $launched = $this->postCycle($adminToken, [
            'program'         => '/api/programs/' . $this->undergradProgram->getId(),
            'academicYear'    => '2026-2027',
            'sarReceivedDate' => '2026-01-15',
            'accreditationLevel' => 'Level III',
        ]);
        self::assertResponseStatusCodeSame(201);
        $cycleId = (int) $launched['id'];
        self::assertSame('Level III', $launched['accreditationLevel']);
        self::assertSame(Program::PROGRAM_TYPE_UNDERGRADUATE, $launched['programType']);
        self::assertFalse($launched['optionalAreasLocked']);
        self::assertNull($launched['optionalAreaIds'] ?? null);
        self::assertNull($launched['optionalAreasSelectedBy'] ?? null);
        self::assertNull($launched['optionalAreasSelectedAt'] ?? null);
        // Only the 2 mandatory undergraduate areas (Area III and Area VI) are generated initially
        self::assertCount(2, $launched['areaAssignments']);

        // 2. Program Head of own program validation: 1 area or mandatory overlap rejected with 422
        $phOwnToken = $this->login($phOwn->getEmail());
        $this->patchCycle($phOwnToken, $cycleId, [
            'optionalAreaIds' => [(int) $this->areas['STANDARD_V']->getId()],
        ]);
        self::assertResponseStatusCodeSame(422);

        // Mandatory overlap for undergraduate (STANDARD_VI is mandatory for undergraduate) -> 422
        $this->patchCycle($phOwnToken, $cycleId, [
            'optionalAreaIds' => [
                (int) $this->areas['STANDARD_VI']->getId(),
                (int) $this->areas['STANDARD_VII']->getId(),
            ],
        ]);
        self::assertResponseStatusCodeSame(422);

        // 3. Program Head of own program selects 2 allowed optional areas -> 200, locked, 4 areas, audited
        $optIds = [
            (int) $this->areas['STANDARD_V']->getId(),
            (int) $this->areas['STANDARD_VII']->getId(),
        ];
        $selected = $this->patchCycle($phOwnToken, $cycleId, [
            'optionalAreaIds' => $optIds,
        ]);
        self::assertResponseStatusCodeSame(200);
        self::assertTrue($selected['optionalAreasLocked']);
        self::assertSame($optIds, $selected['optionalAreaIds']);
        self::assertSame($phOwn->getId(), $selected['optionalAreasSelectedBy']['id'] ?? null);
        self::assertNotEmpty($selected['optionalAreasSelectedAt'] ?? null);
        self::assertCount(4, $selected['areaAssignments']);

        // Audit log records actor, time, and optionalAreaIds transition
        /** @var EntityManagerInterface $activeEm */
        $activeEm = $this->client->getContainer()->get(EntityManagerInterface::class);
        $auditLogs = $activeEm->getRepository(AuditLog::class)->findBy([
            'entityType' => AccreditationCycle::class,
            'entityId'   => (string) $cycleId,
            'action'     => 'optional_areas',
        ]);
        self::assertCount(1, $auditLogs);
        self::assertSame($phOwn->getId(), $auditLogs[0]->getActor()?->getId());
        self::assertSame([null, $optIds], $auditLogs[0]->getChanges()['optionalAreaIds'] ?? null);
        self::assertNotEmpty($auditLogs[0]->getChanges()['selectedAt'] ?? null);

        // 4. Once locked, Program Head cannot change the selection (422)
        $this->patchCycle($phOwnToken, $cycleId, [
            'optionalAreaIds' => [
                (int) $this->areas['STANDARD_II']->getId(),
                (int) $this->areas['LEVEL3_LICENSURE_EXAMINATION']->getId(),
            ],
        ]);
        self::assertResponseStatusCodeSame(422);

        // 5. Dean can GET the cycle and see the selection (read-only), but PATCH returns 403
        $deanToken = $this->login($dean->getEmail());
        $this->requestWithToken('GET', '/api/accreditation_cycles/' . $cycleId, $deanToken);
        self::assertResponseStatusCodeSame(200);
        $deanView = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($optIds, $deanView['optionalAreaIds'] ?? null);
        self::assertTrue($deanView['optionalAreasLocked'] ?? false);

        $this->patchCycle($deanToken, $cycleId, [
            'optionalAreaIds' => [
                (int) $this->areas['STANDARD_II']->getId(),
                (int) $this->areas['STANDARD_V']->getId(),
            ],
        ]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testOtherProgramHeadDeanCoordinatorAccreditorAndExecutivesCannotChangeOptionalAreas(): void
    {
        $admin = $this->createUser('ROLE_QUAMC_ADMIN');
        $phOther = $this->createUser('ROLE_PROGRAM_HEAD', $this->college, $this->gradProgram);
        $dean = $this->createUser('ROLE_DEAN', $this->college, null);
        $ac = $this->createUser('ROLE_AREA_COORDINATOR', $this->college, null);
        $ia = $this->createUser('ROLE_INTERNAL_ACCREDITOR', null, null);
        $president = $this->createUser('ROLE_PRESIDENT', null, null);
        $campusDirector = $this->createUser('ROLE_CAMPUS_DIRECTOR', null, null);
        $vpaa = $this->createUser('ROLE_VPAA', null, null);
        $this->em->flush();

        // Admin launches an unlocked Level III cycle for undergradProgram
        $adminToken = $this->login($admin->getEmail());
        $launched = $this->postCycle($adminToken, [
            'program'            => '/api/programs/' . $this->undergradProgram->getId(),
            'academicYear'       => '2026-2027',
            'sarReceivedDate'    => '2026-01-15',
            'accreditationLevel' => 'Level III',
        ]);
        self::assertResponseStatusCodeSame(201);
        $cycleId = (int) $launched['id'];

        // Assign AC and IA to the mandatory area assignment of the cycle
        /** @var EntityManagerInterface $activeEm */
        $activeEm = $this->client->getContainer()->get(EntityManagerInterface::class);
        $managedCycle = $activeEm->find(AccreditationCycle::class, $cycleId);
        self::assertInstanceOf(AccreditationCycle::class, $managedCycle);
        $firstAreaAssignment = $managedCycle->getAreaAssignments()->first();
        self::assertInstanceOf(AreaAssignment::class, $firstAreaAssignment);
        $managedAc = $activeEm->find(\App\Entity\User::class, $ac->getId());
        $managedIa = $activeEm->find(\App\Entity\User::class, $ia->getId());
        $managedProg = $activeEm->find(Program::class, $this->undergradProgram->getId());
        $activeEm->persist((new AreaCoordinatorAssignment())->setAreaCoordinator($managedAc)->setAreaAssignment($firstAreaAssignment));
        $activeEm->persist((new InternalAccreditorAssignment())->setInternalAccreditor($managedIa)->setProgram($managedProg)->setAreaAssignment($firstAreaAssignment));
        $activeEm->flush();

        $validIds = [
            (int) $this->areas['STANDARD_V']->getId(),
            (int) $this->areas['STANDARD_VII']->getId(),
        ];

        // Program Head of another program, Dean, AC, IA, and executives all get 403 even while unlocked
        foreach ([$phOther, $dean, $ac, $ia, $president, $campusDirector, $vpaa] as $user) {
            $token = $this->login($user->getEmail());
            $this->patchCycle($token, $cycleId, [
                'optionalAreaIds' => $validIds,
            ]);
            self::assertResponseStatusCodeSame(
                403,
                sprintf('Expected 403 when %s attempts to select optional areas.', $user->getRole())
            );
        }
    }

    public function testAdminSelectionBeforeAndAfterLockRequiresReasonAndRecordsAuditLog(): void
    {
        $admin = $this->createUser('ROLE_QUAMC_ADMIN');
        $this->em->flush();

        $adminToken = $this->login($admin->getEmail());

        // 1. Launching graduate Level III cycle without optional areas -> unlocked
        $launched = $this->postCycle($adminToken, [
            'program'            => '/api/programs/' . $this->gradProgram->getId(),
            'academicYear'       => '2026-2027',
            'sarReceivedDate'    => '2026-02-01',
            'accreditationLevel' => 'Level III',
        ]);
        self::assertResponseStatusCodeSame(201);
        $cycleId = (int) $launched['id'];
        self::assertSame(Program::PROGRAM_TYPE_GRADUATE, $launched['programType']);
        self::assertFalse($launched['optionalAreasLocked']);
        self::assertCount(2, $launched['areaAssignments']);

        $initialIds = [
            (int) $this->areas['STANDARD_II']->getId(),
            (int) $this->areas['STANDARD_VI']->getId(),
        ];

        // 2. Admin before lock WITHOUT reason -> 422
        $noReason = $this->patchCycle($adminToken, $cycleId, [
            'optionalAreaIds' => $initialIds,
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('reason is required', $noReason['detail'] ?? '');

        // 3. Admin before lock WITH reason -> 200, locked, 4 areas, audit log entry created
        $adminSelected = $this->patchCycle($adminToken, $cycleId, [
            'optionalAreaIds'           => $initialIds,
            'optionalAreasChangeReason' => 'Recorded per Program Head memo dated 2026-02-02.',
        ]);
        self::assertResponseStatusCodeSame(200);
        self::assertTrue($adminSelected['optionalAreasLocked']);
        self::assertSame($initialIds, $adminSelected['optionalAreaIds']);
        self::assertSame($admin->getId(), $adminSelected['optionalAreasSelectedBy']['id'] ?? null);
        self::assertCount(4, $adminSelected['areaAssignments']);

        // 4. Admin AFTER lock without reason -> 422
        $updatedIds = [
            (int) $this->areas['STANDARD_VII']->getId(),
            (int) $this->areas['LEVEL3_CONSORTIA_LINKAGES']->getId(),
        ];
        $this->patchCycle($adminToken, $cycleId, [
            'optionalAreaIds'           => $updatedIds,
            'optionalAreasChangeReason' => '   ',
        ]);
        self::assertResponseStatusCodeSame(422);

        // 5. Admin AFTER lock with reason -> 200, updates optionalAreaIds and AreaAssignments, records 2nd audit log
        $adminUpdated = $this->patchCycle($adminToken, $cycleId, [
            'optionalAreaIds'           => $updatedIds,
            'optionalAreasChangeReason' => 'Approved curriculum change replacing Faculty and Extension with Library and Consortia.',
        ]);
        self::assertResponseStatusCodeSame(200);
        self::assertTrue($adminUpdated['optionalAreasLocked']);
        self::assertSame($updatedIds, $adminUpdated['optionalAreaIds']);
        self::assertCount(4, $adminUpdated['areaAssignments']);

        $assignedCodes = array_map(
            static fn (array $aa): string => (string) ($aa['area']['code'] ?? ''),
            $adminUpdated['areaAssignments']
        );
        sort($assignedCodes);
        self::assertSame(
            ['LEVEL3_CONSORTIA_LINKAGES', 'STANDARD_III', 'STANDARD_V', 'STANDARD_VII'],
            $assignedCodes
        );

        /** @var EntityManagerInterface $activeEm */
        $activeEm = $this->client->getContainer()->get(EntityManagerInterface::class);
        $auditLogs = $activeEm->getRepository(AuditLog::class)->findBy(
            [
                'entityType' => AccreditationCycle::class,
                'entityId'   => (string) $cycleId,
                'action'     => 'optional_areas',
            ],
            ['id' => 'ASC']
        );
        self::assertCount(2, $auditLogs);
        self::assertSame('Recorded per Program Head memo dated 2026-02-02.', $auditLogs[0]->getChanges()['reason'] ?? null);
        self::assertSame([null, $initialIds], $auditLogs[0]->getChanges()['optionalAreaIds'] ?? null);
        self::assertSame(
            'Approved curriculum change replacing Faculty and Extension with Library and Consortia.',
            $auditLogs[1]->getChanges()['reason'] ?? null
        );
        self::assertSame([$initialIds, $updatedIds], $auditLogs[1]->getChanges()['optionalAreaIds'] ?? null);
    }
}
