<?php

namespace App\Controller;

use App\Entity\AccreditationCycle;
use App\Entity\AreaAssignment;
use App\Entity\Evidence;
use App\Entity\User;
use App\Security\CycleAccessResolver;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/evidence/{id}/download', methods: ['GET'])]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
class EvidenceDownloadController extends AbstractController
{
    public function __construct(private CycleAccessResolver $cycleAccessResolver) {}

    public function __invoke(Evidence $evidence): BinaryFileResponse
    {
        $user = $this->getUser();
        $areaAssignment = $evidence->getAreaAssignment()
            ?? $evidence->getActivity()?->getAreaAssignment();
        $cycle = $areaAssignment?->getCycle();
        if (!$user instanceof User
            || !$cycle instanceof AccreditationCycle
            || !$areaAssignment instanceof AreaAssignment
            || !$this->cycleAccessResolver->canViewAreaAssignment($user, $areaAssignment)) {
            throw new AccessDeniedHttpException('You are not allowed to download this evidence.');
        }

        $fileName = $evidence->getFileName();
        $path = $this->getParameter('kernel.project_dir') . '/var/uploads/evidence/' . basename((string) $fileName);
        if (!$fileName || !is_file($path)) {
            throw new NotFoundHttpException('Evidence file not found.');
        }

        $response = new BinaryFileResponse($path);
        $response->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $evidence->getOriginalName() ?: $fileName
        );
        return $response;
    }
}
