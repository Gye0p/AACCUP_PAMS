<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\AreaAssignment;
use App\Entity\AuditLog;
use App\Entity\ComplianceActivity;
use App\Entity\InternalAccreditorAssignment;
use App\Entity\Notification;
use Doctrine\ORM\EntityManagerInterface;

/**
 * HTTP tests for the "reopen" workflow transition.
 *
 * Requirements:
 *  - Reopen without reopenReason or with empty string -> 422 "A reason is required to reopen an activity."
 *  - Reopen with valid reason -> 200, state=needs_revision, reopenReason persisted and returned
 *  - After reopen: AuditLog entry with actor, action='reopen', reason, reopenedAt, and state transition
 *  - After reopen: Notification for activity creator (including auto-tracked createdBy on POST) and assigned IA
 *  - Non-admin roles cannot apply reopen -> 403
 */
class ReopenTransitionTest extends ApiWebTestCase
{
    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function patchActivity(string $token, int $id, array $body): array
    {
        $this->client->request(
            'PATCH',
            '/api/compliance_activities/' . $id,
            server: [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
                'CONTENT_TYPE'       => 'application/merge-patch+json',
                'HTTP_ACCEPT'        => 'application/ld+json',
            ],
            content: json_encode($body, JSON_THROW_ON_ERROR),
        );

        $content = (string) $this->client->getResponse()->getContent();
        if ($content === '') {
            return [];
        }

        return json_decode($content, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getCollection(string $uri, string $token): array
    {
        $this->client->request('GET', $uri, server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            'HTTP_ACCEPT'        => 'application/ld+json',
        ]);
        self::assertResponseIsSuccessful();

        return $this->decodeHydraMembers();
    }

    private function makeApprovedActivity(AreaAssignment $area, string $title): ComplianceActivity
    {
        $act = (new ComplianceActivity())
            ->setAreaAssignment($area)
            ->setTitle($title)
            ->setDescription('Reopen test activity')
            ->setStartDate(new \DateTimeImmutable('2026-02-01'))
            ->setEndDate(new \DateTimeImmutable('2026-03-01'))
            ->setState(ComplianceActivity::STATE_APPROVED);
        $this->em->persist($act);

        return $act;
    }

    public function testReopenWithoutReasonReturns422(): void
    {
        $f     = $this->createBaseCycleFixture();
        $ph    = $this->createUser('ROLE_PROGRAM_HEAD', $f['college'], $f['program']);
        $admin = $this->createUser('ROLE_QUAMC_ADMIN');
        $act   = $this->makeApprovedActivity($f['assignmentA'], 'No-reason reopen');
        $act->setCreatedBy($ph);
        $this->em->flush();

        $adminToken = $this->login($admin->getEmail());

        $resp = $this->patchActivity($adminToken, (int) $act->getId(), ['transition' => 'reopen']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('A reason is required to reopen an activity.', $resp['detail'] ?? null);

        $resp = $this->patchActivity($adminToken, (int) $act->getId(), ['transition' => 'reopen', 'reopenReason' => '   ']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('A reason is required to reopen an activity.', $resp['detail'] ?? null);
    }

    public function testReopenWithValidReasonTransitionsStateAndPersistsReason(): void
    {
        $f     = $this->createBaseCycleFixture();
        $admin = $this->createUser('ROLE_QUAMC_ADMIN');
        $ph    = $this->createUser('ROLE_PROGRAM_HEAD', $f['college'], $f['program']);
        $act   = $this->makeApprovedActivity($f['assignmentA'], 'Valid reopen');
        $act->setCreatedBy($ph);
        $this->em->flush();

        $adminToken = $this->login($admin->getEmail());
        $resp = $this->patchActivity($adminToken, (int) $act->getId(), [
            'transition'   => 'reopen',
            'reopenReason' => 'Missing evidence for Criterion 3.',
        ]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(ComplianceActivity::STATE_NEEDS_REVISION, $resp['state'] ?? null);
        self::assertSame('Missing evidence for Criterion 3.', $resp['reopenReason'] ?? null);
    }

    public function testReopenCreatesAuditLogEntryAccessibleViaDbAndHttp(): void
    {
        $f     = $this->createBaseCycleFixture();
        $admin = $this->createUser('ROLE_QUAMC_ADMIN');
        $ph    = $this->createUser('ROLE_PROGRAM_HEAD', $f['college'], $f['program']);
        $act   = $this->makeApprovedActivity($f['assignmentA'], 'Audit reopen');
        $act->setCreatedBy($ph);
        $this->em->flush();
        $actId = (int) $act->getId();

        $adminToken = $this->login($admin->getEmail());
        $this->patchActivity($adminToken, $actId, [
            'transition'   => 'reopen',
            'reopenReason' => 'Needs updated references.',
        ]);
        self::assertResponseStatusCodeSame(200);

        /** @var EntityManagerInterface $activeEm */
        $activeEm = $this->client->getContainer()->get(EntityManagerInterface::class);
        $entries = $activeEm->getRepository(AuditLog::class)->findBy([
            'entityType' => ComplianceActivity::class,
            'entityId'   => (string) $actId,
            'action'     => 'reopen',
        ]);

        self::assertCount(1, $entries, 'Exactly one reopen audit log entry expected.');
        self::assertSame($admin->getId(), $entries[0]->getActor()?->getId());
        $changes = $entries[0]->getChanges();
        self::assertSame('Needs updated references.', $changes['reason'] ?? null);
        self::assertSame([ComplianceActivity::STATE_APPROVED, ComplianceActivity::STATE_NEEDS_REVISION], $changes['state'] ?? null);
        self::assertNotEmpty($changes['reopenedAt'] ?? null);

        $auditMembers = $this->getCollection('/api/audit_logs', $adminToken);
        $httpReopenLogs = array_values(array_filter(
            $auditMembers,
            static fn(array $log): bool => ($log['action'] ?? '') === 'reopen' && ($log['entityId'] ?? '') === (string) $actId
        ));
        self::assertCount(1, $httpReopenLogs);
        self::assertSame('Needs updated references.', $httpReopenLogs[0]['changes']['reason'] ?? null);
    }

    public function testPostSubmitApproveReopenEndToEndNotifiesCreatorAndAssignedIa(): void
    {
        $f     = $this->createBaseCycleFixture();
        $admin = $this->createUser('ROLE_QUAMC_ADMIN');
        $ph    = $this->createUser('ROLE_PROGRAM_HEAD', $f['college'], $f['program']);
        $ia    = $this->createUser('ROLE_INTERNAL_ACCREDITOR');
        $otherIa = $this->createUser('ROLE_INTERNAL_ACCREDITOR');
        $this->em->persist(
            (new InternalAccreditorAssignment())
                ->setInternalAccreditor($ia)
                ->setProgram($f['program'])
                ->setAreaAssignment($f['assignmentA'])
        );
        $this->em->persist(
            (new InternalAccreditorAssignment())
                ->setInternalAccreditor($otherIa)
                ->setProgram($f['program'])
                ->setAreaAssignment($f['assignmentB'])
        );
        $this->em->flush();

        // 1. Creator (PH) creates activity via POST -> createdBy is recorded automatically
        $phToken = $this->login($ph->getEmail());
        $this->client->request(
            'POST',
            '/api/compliance_activities',
            server: [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $phToken,
                'CONTENT_TYPE'       => 'application/ld+json',
                'HTTP_ACCEPT'        => 'application/ld+json',
            ],
            content: json_encode([
                'areaAssignment' => '/api/area_assignments/' . $f['assignmentA']->getId(),
                'title'          => 'End-to-end reopen activity',
                'description'    => 'Created by PH',
                'startDate'      => '2026-02-05',
                'endDate'        => '2026-02-20',
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(201);
        $created = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $actId = (int) $created['id'];
        self::assertSame($ph->getId(), $created['createdBy']['id'] ?? null);

        // 2. PH submits; IA starts review and approves
        $this->patchActivity($phToken, $actId, ['transition' => 'submit']);
        self::assertResponseStatusCodeSame(200);

        $iaToken = $this->login($ia->getEmail());
        $this->patchActivity($iaToken, $actId, ['transition' => 'start_review']);
        self::assertResponseStatusCodeSame(200);

        $this->patchActivity($iaToken, $actId, ['transition' => 'approve', 'iaComments' => 'Approved initially.']);
        self::assertResponseStatusCodeSame(200);

        // 3. Admin reopens with reason
        $adminToken = $this->login($admin->getEmail());
        $reopened = $this->patchActivity($adminToken, $actId, [
            'transition'   => 'reopen',
            'reopenReason' => 'Policy change requires revision.',
        ]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('Policy change requires revision.', $reopened['reopenReason'] ?? null);

        // 3b. Subsequent non-reopen PATCH by PH cannot spoof or wipe reopenReason
        $afterEdit = $this->patchActivity($phToken, $actId, [
            'title'        => 'End-to-end reopen activity (revised)',
            'reopenReason' => 'PH trying to erase reason',
        ]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('Policy change requires revision.', $afterEdit['reopenReason'] ?? null);

        // 3c. Re-submitting and trying to reopen a second time without passing a new reason still returns 422
        $this->patchActivity($phToken, $actId, ['transition' => 'submit']);
        self::assertResponseStatusCodeSame(200);
        $secondAttempt = $this->patchActivity($adminToken, $actId, ['transition' => 'reopen']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('A reason is required to reopen an activity.', $secondAttempt['detail'] ?? null);

        // 4. Creator (PH) and assigned IA receive activity_reopened notification; unassigned otherIa does not
        $phNotifs = array_values(array_filter(
            $this->getCollection('/api/notifications', $phToken),
            static fn(array $n): bool => ($n['type'] ?? '') === Notification::TYPE_ACTIVITY_REOPENED
        ));
        self::assertCount(1, $phNotifs, 'Creator (PH) must receive a reopen notification.');
        self::assertStringContainsString('Policy change requires revision.', $phNotifs[0]['message'] ?? '');

        $iaNotifs = array_values(array_filter(
            $this->getCollection('/api/notifications', $iaToken),
            static fn(array $n): bool => ($n['type'] ?? '') === Notification::TYPE_ACTIVITY_REOPENED
        ));
        self::assertCount(1, $iaNotifs, 'Assigned IA must receive a reopen notification.');
        self::assertStringContainsString('Policy change requires revision.', $iaNotifs[0]['message'] ?? '');

        $otherIaToken = $this->login($otherIa->getEmail());
        $otherIaNotifs = array_filter(
            $this->getCollection('/api/notifications', $otherIaToken),
            static fn(array $n): bool => ($n['type'] ?? '') === Notification::TYPE_ACTIVITY_REOPENED
        );
        self::assertCount(0, $otherIaNotifs, 'Unassigned IA must not receive reopen notification.');
    }

    public function testNonAdminRolesCannotApplyReopenTransition(): void
    {
        $f    = $this->createBaseCycleFixture();
        $ph   = $this->createUser('ROLE_PROGRAM_HEAD', $f['college'], $f['program']);
        $ac   = $this->createUser('ROLE_AREA_COORDINATOR');
        $ia   = $this->createUser('ROLE_INTERNAL_ACCREDITOR');
        $dean = $this->createUser('ROLE_DEAN', $f['college']);
        $pres = $this->createUser('ROLE_PRESIDENT');
        $this->em->persist((new InternalAccreditorAssignment())
            ->setInternalAccreditor($ia)
            ->setProgram($f['program'])
            ->setAreaAssignment($f['assignmentA'])
        );

        $act = $this->makeApprovedActivity($f['assignmentA'], 'Non-admin reopen');
        $this->em->flush();

        foreach ([$ph, $ac, $ia, $dean, $pres] as $user) {
            $token = $this->login($user->getEmail());
            $this->patchActivity($token, (int) $act->getId(), [
                'transition'   => 'reopen',
                'reopenReason' => 'Should be denied.',
            ]);
            self::assertResponseStatusCodeSame(
                403,
                sprintf('%s must not be allowed to reopen an activity.', $user->getRole())
            );
        }
    }

    public function testReopenWithNullCreatedBySucceedsAndSkipsNullCreatorNotification(): void
    {
        $f     = $this->createBaseCycleFixture();
        $admin = $this->createUser('ROLE_QUAMC_ADMIN');
        $ia    = $this->createUser('ROLE_INTERNAL_ACCREDITOR');
        $this->em->persist(
            (new InternalAccreditorAssignment())
                ->setInternalAccreditor($ia)
                ->setProgram($f['program'])
                ->setAreaAssignment($f['assignmentA'])
        );

        // Legacy or fixture activity with createdBy === null
        $actWithIa   = $this->makeApprovedActivity($f['assignmentA'], 'Legacy null-creator activity (with IA)');
        $actNoIa     = $this->makeApprovedActivity($f['assignmentB'], 'Legacy null-creator activity (no IA)');
        self::assertNull($actWithIa->getCreatedBy());
        self::assertNull($actNoIa->getCreatedBy());
        $this->em->flush();

        $adminToken = $this->login($admin->getEmail());

        // Case 1: createdBy is null, area has an assigned IA -> 200, IA notified, no null-creator error
        $respWithIa = $this->patchActivity($adminToken, (int) $actWithIa->getId(), [
            'transition'   => 'reopen',
            'reopenReason' => 'Reopening legacy activity with null creator.',
        ]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(ComplianceActivity::STATE_NEEDS_REVISION, $respWithIa['state'] ?? null);
        self::assertNull($respWithIa['createdBy'] ?? null);
        self::assertSame('Reopening legacy activity with null creator.', $respWithIa['reopenReason'] ?? null);

        $iaToken  = $this->login($ia->getEmail());
        $iaNotifs = array_values(array_filter(
            $this->getCollection('/api/notifications', $iaToken),
            static fn(array $n): bool => ($n['type'] ?? '') === Notification::TYPE_ACTIVITY_REOPENED
        ));
        self::assertCount(1, $iaNotifs, 'Assigned IA must still receive reopen notification when createdBy is null.');
        self::assertStringContainsString('Reopening legacy activity with null creator.', $iaNotifs[0]['message'] ?? '');

        // Case 2: createdBy is null AND area has no assigned IA -> 200, 0 notifications created, no failure
        $respNoIa = $this->patchActivity($adminToken, (int) $actNoIa->getId(), [
            'transition'   => 'reopen',
            'reopenReason' => 'Reopening legacy activity with no recipients.',
        ]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(ComplianceActivity::STATE_NEEDS_REVISION, $respNoIa['state'] ?? null);

        /** @var EntityManagerInterface $activeEm */
        $activeEm = $this->client->getContainer()->get(EntityManagerInterface::class);
        $totalReopenNotifs = $activeEm->getRepository(Notification::class)->findBy([
            'type' => Notification::TYPE_ACTIVITY_REOPENED,
        ]);
        self::assertCount(1, $totalReopenNotifs, 'Only the assigned IA from Case 1 should have received a reopen notification.');
    }
}
