<?php

namespace App\Security\Voter;

use App\Entity\AreaAssignment;
use App\Entity\ComplianceActivity;
use App\Entity\User;
use App\Repository\AreaCoordinatorAssignmentRepository;
use App\Repository\InternalAccreditorAssignmentRepository;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

class ComplianceActivityVoter extends Voter
{
    public const EDIT = 'EDIT_ACTIVITY';
    public const SUBMIT = 'SUBMIT_ACTIVITY';
    public const REVIEW = 'REVIEW_ACTIVITY';
    public const WRITE = 'ACTIVITY_WRITE';
    public const PATCH = 'ACTIVITY_PATCH';

    public function __construct(
        private AreaCoordinatorAssignmentRepository $acAssignmentRepository,
        private InternalAccreditorAssignmentRepository $iaAssignmentRepository,
    ) {}

    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, [self::EDIT, self::SUBMIT, self::REVIEW, self::WRITE, self::PATCH], true)
            && $subject instanceof ComplianceActivity;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        /** @var ComplianceActivity $activity */
        $activity = $subject;

        // QUAMC Admin can do anything
        if (in_array('ROLE_QUAMC_ADMIN', $user->getRoles(), true)) {
            return true;
        }

        $assignment = $activity->getAreaAssignment();
        if (!$assignment instanceof AreaAssignment) {
            return false;
        }

        switch ($attribute) {
            case self::WRITE:
                return $this->canModifyInArea($user, $assignment);

            case self::PATCH:
                if ($this->canModifyInArea($user, $assignment)) {
                    return true;
                }

                if (in_array('ROLE_INTERNAL_ACCREDITOR', $user->getRoles(), true)) {
                    return $this->iaAssignmentRepository->findOneBy([
                        'internalAccreditor' => $user,
                        'areaAssignment' => $assignment,
                    ]) !== null;
                }

                return false;

            case self::EDIT:
                // Program Heads (same program) or assigned Area Coordinators can edit draft/needs_revision
                if ($this->canModifyInArea($user, $assignment)) {
                    return in_array($activity->getState(), [ComplianceActivity::STATE_DRAFT, ComplianceActivity::STATE_NEEDS_REVISION], true);
                }
                break;

            case self::SUBMIT:
                return $this->canModifyInArea($user, $assignment);

            case self::REVIEW:
                if (in_array('ROLE_INTERNAL_ACCREDITOR', $user->getRoles(), true)) {
                    return $this->iaAssignmentRepository->findOneBy([
                        'internalAccreditor' => $user,
                        'areaAssignment' => $assignment,
                    ]) !== null;
                }
                break;
        }

        return false;
    }

    private function canModifyInArea(User $user, AreaAssignment $assignment): bool
    {
        $roles = $user->getRoles();
        if (in_array('ROLE_PROGRAM_HEAD', $roles, true) && $user->getProgram() !== null) {
            return $assignment->getCycle()?->getProgram() === $user->getProgram();
        }

        if (in_array('ROLE_AREA_COORDINATOR', $roles, true)) {
            return $this->acAssignmentRepository->findOneBy([
                'areaCoordinator' => $user,
                'areaAssignment' => $assignment,
            ]) !== null;
        }

        return false;
    }
}
