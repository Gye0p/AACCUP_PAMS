<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use ApiPlatform\Metadata\Delete;
use App\Entity\AccreditationCycle;
use App\Entity\AreaAssignment;
use App\Entity\AreaCoordinatorAssignment;
use App\Entity\ComplianceActivity;
use App\Entity\Evidence;
use App\Entity\InternalAccreditorAssignment;
use App\Entity\User;
use App\Security\EvidenceUploadGuard;
use App\State\EvidenceRemoveProcessor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * HTTP tests for DELETE /api/evidence/{id} (and verification that PATCH /api/evidence/{id} is not exposed).
 *
 * Rules:
 *  - Activity-linked evidence in draft / needs_revision: 204 for PH (own program), assigned AC, Admin.
 *  - Activity-linked evidence in submitted / under_review / approved / completed: 422 for PH, AC, Admin.
 *  - Area-level evidence (no activity): 204 while cycle is active; 422 when cycle is inactive.
 *  - Wrong scope (other-program PH, unassigned AC same cycle / other cycle): denied (404 via DataScope, 403 in processor).
 *  - Disallowed roles (Dean, IA, President, Campus Director, VPAA): 403 across draft and locked states.
 *  - PATCH /api/evidence/{id}: 405 Method Not Allowed (no replace/patch operation exists on Evidence).
 */
class EvidenceDeleteTest extends ApiWebTestCase
{
    private function deleteEvidence(string $token, int $evidenceId): void
    {
        $this->client->request('DELETE', '/api/evidence/' . $evidenceId, server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            'HTTP_ACCEPT' => 'application/ld+json',
        ]);
    }

    private function createAndFlushActivityEvidence(ComplianceActivity $activity): Evidence
    {
        /** @var EntityManagerInterface $activeEm */
        $activeEm = $this->client->getContainer()->get(EntityManagerInterface::class);
        $managedActivity = $activeEm->find(ComplianceActivity::class, $activity->getId());
        self::assertInstanceOf(ComplianceActivity::class, $managedActivity);

        $ev = $this->buildEvidenceEntity()->setActivity($managedActivity);
        $activeEm->persist($ev);
        $activeEm->flush();

        return $ev;
    }

    private function createAndFlushAreaEvidence(AreaAssignment $area): Evidence
    {
        /** @var EntityManagerInterface $activeEm */
        $activeEm = $this->client->getContainer()->get(EntityManagerInterface::class);
        $managedArea = $activeEm->find(AreaAssignment::class, $area->getId());
        self::assertInstanceOf(AreaAssignment::class, $managedArea);

        $ev = $this->buildEvidenceEntity()->setAreaAssignment($managedArea);
        $activeEm->persist($ev);
        $activeEm->flush();

        return $ev;
    }

    private function buildEvidenceEntity(): Evidence
    {
        $uploadDir = (string) $this->client->getContainer()->getParameter('app.evidence_upload_dir');
        if (!str_ends_with(str_replace('\\', '/', $uploadDir), '/var/uploads/evidence_test')) {
            throw new \RuntimeException(sprintf('Refusing to write test evidence outside evidence_test: "%s".', $uploadDir));
        }
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0777, true);
        }

        $fileName = 'del-test-' . bin2hex(random_bytes(6)) . '.pdf';
        file_put_contents($uploadDir . '/' . $fileName, "%PDF-1.4\n");
        $this->trackUploadedEvidenceFile($fileName);

        return (new Evidence())
            ->setOriginalName('test.pdf')
            ->setFileName($fileName)
            ->setFileSize(10)
            ->setMimeType('application/pdf')
            ->setUploadedAt(new \DateTimeImmutable());
    }

    private function makeActivity(AreaAssignment $area, string $title, string $state): ComplianceActivity
    {
        $act = (new ComplianceActivity())
            ->setAreaAssignment($area)
            ->setTitle($title)
            ->setDescription('Evidence delete test activity')
            ->setStartDate(new \DateTimeImmutable('2026-02-01'))
            ->setEndDate(new \DateTimeImmutable('2026-03-01'))
            ->setState($state);
        $this->em->persist($act);

        return $act;
    }

    public function testDeleteAllowedForScopedRolesOnDraftAndNeedsRevisionActivity(): void
    {
        $f = $this->createBaseCycleFixture();
        $ph = $this->createUser('ROLE_PROGRAM_HEAD', $f['college'], $f['program']);
        $ac = $this->createUser('ROLE_AREA_COORDINATOR');
        $admin = $this->createUser('ROLE_QUAMC_ADMIN');
        $this->em->persist((new AreaCoordinatorAssignment())->setAreaCoordinator($ac)->setAreaAssignment($f['assignmentA']));

        $draftAct = $this->makeActivity($f['assignmentA'], 'Draft del act', ComplianceActivity::STATE_DRAFT);
        $revAct = $this->makeActivity($f['assignmentA'], 'Revision del act', ComplianceActivity::STATE_NEEDS_REVISION);
        $this->em->flush();

        $tokens = [
            'PH' => $this->login($ph->getEmail()),
            'AC' => $this->login($ac->getEmail()),
            'Admin' => $this->login($admin->getEmail()),
        ];

        foreach ([
            ComplianceActivity::STATE_DRAFT => $draftAct,
            ComplianceActivity::STATE_NEEDS_REVISION => $revAct,
        ] as $state => $act) {
            foreach ($tokens as $label => $token) {
                $ev = $this->createAndFlushActivityEvidence($act);
                $this->deleteEvidence($token, (int) $ev->getId());
                self::assertResponseStatusCodeSame(204, "{$label} should delete evidence in {$state} activity.");
            }
        }
    }

    public function testDeleteRejectedWith422ForAllRolesOnLockedActivityStates(): void
    {
        $f = $this->createBaseCycleFixture();
        $ph = $this->createUser('ROLE_PROGRAM_HEAD', $f['college'], $f['program']);
        $ac = $this->createUser('ROLE_AREA_COORDINATOR');
        $admin = $this->createUser('ROLE_QUAMC_ADMIN');
        $this->em->persist((new AreaCoordinatorAssignment())->setAreaCoordinator($ac)->setAreaAssignment($f['assignmentA']));

        $lockedActivities = [];
        foreach ([
            ComplianceActivity::STATE_SUBMITTED,
            ComplianceActivity::STATE_UNDER_REVIEW,
            ComplianceActivity::STATE_APPROVED,
            ComplianceActivity::STATE_COMPLETED,
        ] as $state) {
            $lockedActivities[$state] = $this->makeActivity($f['assignmentA'], "Locked {$state} act", $state);
        }
        $this->em->flush();

        $tokens = [
            'PH' => $this->login($ph->getEmail()),
            'AC' => $this->login($ac->getEmail()),
            'Admin' => $this->login($admin->getEmail()),
        ];

        foreach ($lockedActivities as $state => $act) {
            $ev = $this->createAndFlushActivityEvidence($act);
            foreach ($tokens as $label => $token) {
                $this->deleteEvidence($token, (int) $ev->getId());
                self::assertResponseStatusCodeSame(422, "{$label} must get 422 on {$state} evidence delete.");
                $body = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                self::assertSame(EvidenceUploadGuard::LOCKED_ACTIVITY_MESSAGE, $body['detail'] ?? null);
            }

            /** @var EntityManagerInterface $activeEm */
            $activeEm = $this->client->getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(
                Evidence::class,
                $activeEm->find(Evidence::class, $ev->getId()),
                "Evidence on {$state} activity must remain intact after rejected delete."
            );
        }
    }

    public function testDeleteAreaLevelEvidenceAllowedWhileCycleActiveAndRejectedWhenInactive(): void
    {
        $f = $this->createBaseCycleFixture();
        $ph = $this->createUser('ROLE_PROGRAM_HEAD', $f['college'], $f['program']);
        $ac = $this->createUser('ROLE_AREA_COORDINATOR');
        $admin = $this->createUser('ROLE_QUAMC_ADMIN');
        $this->em->persist((new AreaCoordinatorAssignment())->setAreaCoordinator($ac)->setAreaAssignment($f['assignmentA']));
        $this->em->flush();

        $tokens = [
            'PH' => $this->login($ph->getEmail()),
            'AC' => $this->login($ac->getEmail()),
            'Admin' => $this->login($admin->getEmail()),
        ];

        foreach ($tokens as $label => $token) {
            $ev = $this->createAndFlushAreaEvidence($f['assignmentA']);
            $this->deleteEvidence($token, (int) $ev->getId());
            self::assertResponseStatusCodeSame(204, "{$label} should delete area-level evidence on active cycle.");
        }

        // Complete the cycle; area-level evidence deletion must now return 422
        $evInactive = $this->createAndFlushAreaEvidence($f['assignmentA']);
        /** @var EntityManagerInterface $activeEm */
        $activeEm = $this->client->getContainer()->get(EntityManagerInterface::class);
        $managedCycle = $activeEm->find(AccreditationCycle::class, $f['cycle']->getId());
        self::assertInstanceOf(AccreditationCycle::class, $managedCycle);
        $managedCycle->setStatus(AccreditationCycle::STATUS_COMPLETED);
        $activeEm->flush();

        foreach ($tokens as $label => $token) {
            $this->deleteEvidence($token, (int) $evInactive->getId());
            self::assertResponseStatusCodeSame(422, "{$label} must get 422 deleting area evidence on inactive cycle.");
            $body = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(EvidenceUploadGuard::INACTIVE_CYCLE_AREA_MESSAGE, $body['detail'] ?? null);
        }
    }

    public function testDeleteDeniedForWrongScopeDisallowedRolesAndDirectRemoveProcessor(): void
    {
        $f1 = $this->createBaseCycleFixture('2026-2027');
        $f2 = $this->createBaseCycleFixture('2027-2028');
        $ph2 = $this->createUser('ROLE_PROGRAM_HEAD', $f2['college'], $f2['program']);
        $ac = $this->createUser('ROLE_AREA_COORDINATOR');
        $dean = $this->createUser('ROLE_DEAN', $f1['college']);
        $ia = $this->createUser('ROLE_INTERNAL_ACCREDITOR');
        $pres = $this->createUser('ROLE_PRESIDENT');
        $cd = $this->createUser('ROLE_CAMPUS_DIRECTOR');
        $vpaa = $this->createUser('ROLE_VPAA');
        $admin = $this->createUser('ROLE_QUAMC_ADMIN');

        // AC assigned ONLY to f1['assignmentA'] (unassigned to f1['assignmentB'] in the same cycle, and f2)
        $this->em->persist((new AreaCoordinatorAssignment())->setAreaCoordinator($ac)->setAreaAssignment($f1['assignmentA']));
        $this->em->persist(
            (new InternalAccreditorAssignment())
                ->setInternalAccreditor($ia)
                ->setProgram($f1['program'])
                ->setAreaAssignment($f1['assignmentA'])
        );

        $draftAct1A = $this->makeActivity($f1['assignmentA'], 'Draft 1A', ComplianceActivity::STATE_DRAFT);
        $approvedAct1A = $this->makeActivity($f1['assignmentA'], 'Approved 1A', ComplianceActivity::STATE_APPROVED);
        $draftAct1B = $this->makeActivity($f1['assignmentB'], 'Draft 1B', ComplianceActivity::STATE_DRAFT);
        $draftAct2A = $this->makeActivity($f2['assignmentA'], 'Draft 2A', ComplianceActivity::STATE_DRAFT);
        $this->em->flush();

        $evDraft1A = $this->createAndFlushActivityEvidence($draftAct1A);
        $evApproved1A = $this->createAndFlushActivityEvidence($approvedAct1A);
        $evDraft1B = $this->createAndFlushActivityEvidence($draftAct1B);
        $evDraft2A = $this->createAndFlushActivityEvidence($draftAct2A);

        // Program Head from another program cannot delete evDraft1A or evApproved1A (404 hidden by DataScope)
        $ph2Token = $this->login($ph2->getEmail());
        foreach ([$evDraft1A, $evApproved1A] as $ev) {
            $this->deleteEvidence($ph2Token, (int) $ev->getId());
            self::assertContains($this->client->getResponse()->getStatusCode(), [403, 404]);
        }

        // AC unassigned in same cycle (assignmentB) and another cycle (f2) -> 403 or 404
        $acToken = $this->login($ac->getEmail());
        foreach ([$evDraft1B, $evDraft2A] as $ev) {
            $this->deleteEvidence($acToken, (int) $ev->getId());
            self::assertContains($this->client->getResponse()->getStatusCode(), [403, 404]);
        }

        // In-scope Dean, assigned IA, President, Campus Director, VPAA -> 403 Forbidden on both draft and approved
        foreach ([$dean, $ia, $pres, $cd, $vpaa] as $user) {
            $token = $this->login($user->getEmail());
            foreach ([$evDraft1A, $evApproved1A] as $ev) {
                $this->deleteEvidence($token, (int) $ev->getId());
                self::assertResponseStatusCodeSame(
                    403,
                    sprintf('%s must get 403 on evidence delete.', $user->getRole())
                );
            }
        }

        // Defense-in-depth check directly through EvidenceRemoveProcessor (bypassing DataScopeExtension 404)
        /** @var EntityManagerInterface $activeEm */
        $activeEm = $this->client->getContainer()->get(EntityManagerInterface::class);
        /** @var EvidenceRemoveProcessor $removeProcessor */
        $removeProcessor = $this->client->getContainer()->get(EvidenceRemoveProcessor::class);
        /** @var TokenStorageInterface $tokenStorage */
        $tokenStorage = $this->client->getContainer()->get(TokenStorageInterface::class);

        $activePh2 = $activeEm->find(User::class, $ph2->getId());
        $activeAc = $activeEm->find(User::class, $ac->getId());
        $activeDean = $activeEm->find(User::class, $dean->getId());
        $activeAdmin = $activeEm->find(User::class, $admin->getId());
        $activeEvDraft1A = $activeEm->find(Evidence::class, $evDraft1A->getId());
        $activeEvDraft1B = $activeEm->find(Evidence::class, $evDraft1B->getId());
        $activeEvApproved1A = $activeEm->find(Evidence::class, $evApproved1A->getId());
        self::assertInstanceOf(User::class, $activePh2);
        self::assertInstanceOf(User::class, $activeAc);
        self::assertInstanceOf(User::class, $activeDean);
        self::assertInstanceOf(User::class, $activeAdmin);
        self::assertInstanceOf(Evidence::class, $activeEvDraft1A);
        self::assertInstanceOf(Evidence::class, $activeEvDraft1B);
        self::assertInstanceOf(Evidence::class, $activeEvApproved1A);

        foreach ([
            [$activePh2, $activeEvDraft1A],
            [$activeAc, $activeEvDraft1B],
            [$activeDean, $activeEvDraft1A],
        ] as [$actor, $targetEv]) {
            $tokenStorage->setToken(new UsernamePasswordToken($actor, 'api', $actor->getRoles()));
            try {
                $removeProcessor->process($targetEv, new Delete());
                self::fail('Expected EvidenceRemoveProcessor to deny unauthorized delete.');
            } catch (AccessDeniedHttpException) {
                // expected 403
            }
        }

        $tokenStorage->setToken(new UsernamePasswordToken($activeAdmin, 'api', $activeAdmin->getRoles()));
        try {
            $removeProcessor->process($activeEvApproved1A, new Delete());
            self::fail('Expected EvidenceRemoveProcessor to reject locked activity delete even for Admin.');
        } catch (UnprocessableEntityHttpException $e) {
            self::assertSame(EvidenceUploadGuard::LOCKED_ACTIVITY_MESSAGE, $e->getMessage());
        }
    }

    public function testEvidencePatchEndpointIsNotExposed(): void
    {
        $f = $this->createBaseCycleFixture();
        $admin = $this->createUser('ROLE_QUAMC_ADMIN');
        $draftAct = $this->makeActivity($f['assignmentA'], 'Patch probe', ComplianceActivity::STATE_DRAFT);
        $this->em->flush();

        $ev = $this->createAndFlushActivityEvidence($draftAct);
        $adminToken = $this->login($admin->getEmail());

        $this->client->request(
            'PATCH',
            '/api/evidence/' . $ev->getId(),
            server: [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $adminToken,
                'CONTENT_TYPE' => 'application/merge-patch+json',
                'HTTP_ACCEPT' => 'application/ld+json',
            ],
            content: json_encode(['originalName' => 'tampered.pdf'], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(405);
    }
}
