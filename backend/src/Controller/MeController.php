<?php

namespace App\Controller;

use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/me', name: 'api_me', methods: ['GET'])]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
class MeController extends AbstractController
{
    public function __invoke(): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException('Authenticated user not found.');
        }

        $college = $user->getCollege();
        $program = $user->getProgram();

        return $this->json([
            'id' => $user->getId(),
            'email' => $user->getEmail(),
            'firstName' => $user->getFirstName(),
            'lastName' => $user->getLastName(),
            'fullName' => $user->getFullName(),
            'role' => $user->getRole(),
            'roles' => $user->getRoles(),
            'college' => $college ? [
                'id' => $college->getId(),
                'code' => $college->getCode(),
                'name' => $college->getName(),
            ] : null,
            'program' => $program ? [
                'id' => $program->getId(),
                'code' => $program->getCode(),
                'name' => $program->getName(),
            ] : null,
        ]);
    }
}
