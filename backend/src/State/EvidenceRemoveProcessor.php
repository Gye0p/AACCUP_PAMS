<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Evidence;
use App\Entity\User;
use App\Security\EvidenceUploadGuard;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Decorates the ORM remove processor to enforce role scope and activity/cycle
 * state locks on DELETE /api/evidence/{id}.
 */
#[AsDecorator('api_platform.doctrine.orm.state.remove_processor', priority: 10)]
class EvidenceRemoveProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly ProcessorInterface $innerProcessor,
        private readonly Security $security,
        private readonly EvidenceUploadGuard $evidenceUploadGuard,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if ($data instanceof Evidence) {
            $user = $this->security->getUser();
            if (!$user instanceof User) {
                throw new AccessDeniedHttpException('A valid authenticated user is required.');
            }

            $this->evidenceUploadGuard->assertCanModify($user, $data->getActivity(), $data->getAreaAssignment());
        }

        return $this->innerProcessor->process($data, $operation, $uriVariables, $context);
    }
}
