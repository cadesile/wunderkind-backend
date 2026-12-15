<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Service\TournamentCard\TournamentCardImportExportService;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Export and import the tournament card catalogue (Courtney, 2026-12-15): card definitions,
 * pack bands and pack rewards in one JSON file. A card on System → Import / Export, like the
 * other domains. Import is POST-only, CSRF-guarded, dry run by default on the hub card, and
 * never deletes (see TournamentCardImportExportService).
 */
#[IsGranted('ROLE_ADMIN')]
class TournamentCardImportExportController extends AbstractController
{
    public function __construct(
        private readonly TournamentCardImportExportService $service,
        private readonly AdminUrlGenerator $adminUrlGenerator,
    ) {}

    /** The card's "Details" link: the Tournament cards list. */
    #[Route('/admin/tournament-cards/content', name: 'admin_tournament_cards_content', methods: ['GET'])]
    public function details(): Response
    {
        return $this->redirect($this->adminUrlGenerator
            ->setController(TournamentCardDefinitionCrudController::class)
            ->setAction(Action::INDEX)
            ->generateUrl());
    }

    #[Route('/admin/tournament-cards/export', name: 'admin_tournament_cards_export', methods: ['GET'])]
    public function export(): Response
    {
        $json = (string) json_encode($this->service->export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $response = new Response($json);
        $response->headers->set('Content-Type', 'application/json');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            'wunderkind-tournament-cards-' . date('Y-m-d') . '.json',
        ));

        return $response;
    }

    #[Route('/admin/tournament-cards/import', name: 'admin_tournament_cards_import', methods: ['POST'])]
    public function import(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('tournament_cards_import', $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');

            return $this->back();
        }
        $file = $request->files->get('tournament_cards_file');
        if ($file === null || !$file->isValid()) {
            $this->addFlash('danger', 'No valid file uploaded.');

            return $this->back();
        }
        $data = json_decode((string) file_get_contents($file->getPathname()), true);
        if (!\is_array($data)) {
            $this->addFlash('danger', 'Invalid JSON — could not parse the uploaded file.');

            return $this->back();
        }

        $dryRun = $request->request->getBoolean('dry_run');
        $result = $this->service->import($data, $dryRun, $request->request->getBoolean('deactivate_missing'));
        foreach ($result['errors'] as $error) {
            $this->addFlash('warning', $error);
        }
        $this->addFlash($dryRun ? 'info' : 'success', \sprintf(
            '%s %d added, %d updated, %d unchanged, %d switched off, %d skipped.',
            $dryRun ? 'Dry run —' : 'Imported:',
            $result['created'], $result['updated'], $result['unchanged'], $result['deactivated'], $result['skipped'],
        ));

        return $this->back();
    }

    private function back(): Response
    {
        return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_import_export']));
    }
}
