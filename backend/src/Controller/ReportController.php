<?php

namespace App\Controller;

use App\Entity\AccreditationCycle;
use App\Entity\MonitoringReport;
use App\Entity\User;
use App\Security\CycleAccessResolver;
use Doctrine\ORM\EntityManagerInterface;
use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/report/{id}', name: 'api_report', methods: ['GET'])]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
class ReportController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private CycleAccessResolver $cycleAccessResolver,
    ) {}

    public function __invoke(AccreditationCycle $cycle): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$this->cycleAccessResolver->canViewCycle($user, $cycle)) {
            throw new AccessDeniedHttpException('You are not allowed to view this cycle report.');
        }

        // 1. Log the report generation
        $report = new MonitoringReport();
        $report->setCycle($cycle);
        $report->setGeneratedBy($user);
        $report->setReportType('pdf');

        $this->entityManager->persist($report);
        $this->entityManager->flush();

        // 2. Render Twig template to HTML for the areas this user can view
        $areaAssignments = $this->cycleAccessResolver->visibleAreaAssignments($user, $cycle);
        usort($areaAssignments, static function ($left, $right): int {
            $leftArea = $left->getArea();
            $rightArea = $right->getArea();
            $frameworkComparison = strcmp(
                $leftArea?->getFramework() ?? '',
                $rightArea?->getFramework() ?? ''
            );
            if ($frameworkComparison !== 0) {
                return $frameworkComparison;
            }
            return ($leftArea?->getSortOrder() ?? 0) <=> ($rightArea?->getSortOrder() ?? 0);
        });
        $html = $this->renderView('report/cycle_report.html.twig', [
            'cycle' => $cycle,
            'areaAssignments' => $areaAssignments,
            'generatedAt' => clone $report->getGeneratedAt(),
            'generatedBy' => $user,
        ]);

        // 3. Generate PDF without an external binary dependency.
        $options = new Options();
        $options->setDefaultFont('DejaVu Sans');
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        $pdfContent = $dompdf->output();

        return new Response($pdfContent, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('attachment; filename="AACCUP_Report_%s.pdf"', $cycle->getProgram()->getCode()),
        ]);
    }
}
