<?php

namespace App\State;

use App\Entity\Evidence;
use App\Entity\User;
use App\Security\EvidenceUploadGuard;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Bundle\SecurityBundle\Security;

#[AsDecorator('api_platform.doctrine.orm.state.persist_processor', priority: 40)]
class EvidenceProcessor implements ProcessorInterface
{
    public function __construct(
        private ProcessorInterface $innerProcessor,
        private Security $security,
        private EvidenceUploadGuard $evidenceUploadGuard,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if ($data instanceof Evidence) {
            $user = $this->security->getUser();
            if (!$user instanceof User) {
                throw new AccessDeniedHttpException('A valid authenticated user is required.');
            }

            $this->evidenceUploadGuard->assertCanUpload($user, $data->getActivity(), $data->getAreaAssignment());
        }

        return $this->innerProcessor->process($data, $operation, $uriVariables, $context);
    }
}
