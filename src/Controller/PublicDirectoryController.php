<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\PublicDirectory\PublicDirectoryService;
use App\Twig\PublicDirectoryExtension;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The public owners directory (Courtney, 2026-12-18, thread "Build owner profiles and club
 * sharing"): the Owners hub, owner profiles and club pages. Server-rendered on the landing
 * shell, so the pages work without JavaScript and carry their own link previews.
 *
 * Phase 1 is read only. Share links and share rewards come in phase 2.
 */
class PublicDirectoryController extends AbstractController
{
    private const PER_PAGE = 24;

    public function __construct(private readonly PublicDirectoryService $directory) {}

    #[Route('/owners', name: 'public_owners', methods: ['GET'])]
    public function owners(Request $request): Response
    {
        $sort = (string) $request->query->get('sort', 'drawn');
        if (!array_key_exists($sort, PublicDirectoryService::SORTS)) {
            $sort = 'drawn';
        }
        $country = strtoupper(trim((string) $request->query->get('country', '')));
        $country = preg_match('/^[A-Z]{2,3}(-[A-Z]{2,3})?$/', $country) ? $country : null;
        $query   = mb_substr(trim((string) $request->query->get('q', '')), 0, 60);

        $result = $this->directory->search(
            $query !== '' ? $query : null,
            $country,
            $sort,
            max(1, $request->query->getInt('page', 1)),
            self::PER_PAGE,
        );

        return $this->render('landing/directory/owners.html.twig', [
            'result'  => $result,
            'sorts'   => PublicDirectoryService::SORTS,
            'sort'    => $sort,
            'country' => $country,
            'query'   => $query,
        ]);
    }

    #[Route('/owners/{id}/{slug}', name: 'public_owner', methods: ['GET'], requirements: ['id' => '[1-9A-HJ-NP-Za-km-z]{20,24}', 'slug' => '[a-z0-9-]*'], defaults: ['slug' => ''])]
    public function owner(string $id, string $slug): Response
    {
        $uuid  = PublicDirectoryExtension::longId($id) ?? throw new NotFoundHttpException();
        $owner = $this->directory->getOwner($uuid) ?? throw new NotFoundHttpException();

        $canonical = PublicDirectoryExtension::slug($owner['name']);
        if ($slug !== $canonical) {
            return $this->redirectToRoute('public_owner', ['id' => $id, 'slug' => $canonical], Response::HTTP_MOVED_PERMANENTLY);
        }

        return $this->render('landing/directory/owner.html.twig', ['owner' => $owner]);
    }

    #[Route('/clubs/{id}/{slug}', name: 'public_club', methods: ['GET'], requirements: ['id' => '[1-9A-HJ-NP-Za-km-z]{20,24}', 'slug' => '[a-z0-9-]*'], defaults: ['slug' => ''])]
    public function club(string $id, string $slug): Response
    {
        $uuid = PublicDirectoryExtension::longId($id) ?? throw new NotFoundHttpException();
        $club = $this->directory->getClub($uuid) ?? throw new NotFoundHttpException();

        $canonical = PublicDirectoryExtension::slug($club['name']);
        if ($slug !== $canonical) {
            return $this->redirectToRoute('public_club', ['id' => $id, 'slug' => $canonical], Response::HTTP_MOVED_PERMANENTLY);
        }

        return $this->render('landing/directory/club.html.twig', ['club' => $club]);
    }
}
