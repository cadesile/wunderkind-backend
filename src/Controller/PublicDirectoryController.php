<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\PublicDirectory\PublicDirectoryService;
use App\Service\PublicDirectory\ShareImageService;
use App\Service\Share\ShareRewardService;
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
 * Phase 2: a page opened from a link shared in the app carries `?s={code}`. The page's script
 * reports the visit to POST /share/visit, which pays the owner (ShareRewardService). The code
 * survives the slug redirect, and the canonical URL never carries it.
 */
class PublicDirectoryController extends AbstractController
{
    private const PER_PAGE = 24;

    public function __construct(
        private readonly PublicDirectoryService $directory,
        private readonly ShareRewardService $shares,
        private readonly ShareImageService $images,
    ) {}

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
    public function owner(Request $request, string $id, string $slug): Response
    {
        $uuid  = PublicDirectoryExtension::longId($id) ?? throw new NotFoundHttpException();
        $owner = $this->directory->getOwner($uuid) ?? throw new NotFoundHttpException();

        $canonical = PublicDirectoryExtension::slug($owner['name']);
        if ($slug !== $canonical) {
            return $this->redirectToRoute('public_owner', ['id' => $id, 'slug' => $canonical] + $this->shareParam($request), Response::HTTP_MOVED_PERMANENTLY);
        }

        return $this->render('landing/directory/owner.html.twig', [
            'owner'          => $owner,
            'owner_short_id' => $id,
            'image_version'  => $this->images->version(ShareImageService::OWNER, $owner),
            'share_code'     => $this->shareCode($request),
        ]);
    }

    /** The owner profile's link-preview picture. See clubImage() for `v`. */
    #[Route('/owners/{id}/share.png', name: 'public_owner_image', methods: ['GET'], requirements: ['id' => '[1-9A-HJ-NP-Za-km-z]{20,24}'])]
    public function ownerImage(string $id): Response
    {
        $uuid  = PublicDirectoryExtension::longId($id) ?? throw new NotFoundHttpException();
        $owner = $this->directory->getOwner($uuid) ?? throw new NotFoundHttpException();

        return $this->imageResponse($this->images->png(ShareImageService::OWNER, $owner));
    }

    #[Route('/clubs/{id}/{slug}', name: 'public_club', methods: ['GET'], requirements: ['id' => '[1-9A-HJ-NP-Za-km-z]{20,24}', 'slug' => '[a-z0-9-]*'], defaults: ['slug' => ''])]
    public function club(Request $request, string $id, string $slug): Response
    {
        $uuid = PublicDirectoryExtension::longId($id) ?? throw new NotFoundHttpException();
        $club = $this->directory->getClub($uuid) ?? throw new NotFoundHttpException();

        $canonical = PublicDirectoryExtension::slug($club['name']);
        if ($slug !== $canonical) {
            return $this->redirectToRoute('public_club', ['id' => $id, 'slug' => $canonical] + $this->shareParam($request), Response::HTTP_MOVED_PERMANENTLY);
        }

        return $this->render('landing/directory/club.html.twig', [
            'club'          => $club,
            'club_short_id' => $id,
            'image_version' => $this->images->version(ShareImageService::CLUB, $club),
            'share_code'    => $this->shareCode($request),
        ]);
    }

    /**
     * The club's link-preview picture (og:image). `v` only makes the address change with the
     * picture, so social sites that keep a copy per address fetch the new one; it never picks
     * what is drawn.
     */
    #[Route('/clubs/{id}/share.png', name: 'public_club_image', methods: ['GET'], requirements: ['id' => '[1-9A-HJ-NP-Za-km-z]{20,24}'])]
    public function clubImage(string $id): Response
    {
        $uuid = PublicDirectoryExtension::longId($id) ?? throw new NotFoundHttpException();
        $club = $this->directory->getClub($uuid) ?? throw new NotFoundHttpException();

        return $this->imageResponse($this->images->png(ShareImageService::CLUB, $club));
    }

    /**
     * A visit to a shared page, sent by directory.js once the page has been open a moment.
     * Always 204 with no body: whether it was paid is none of the visitor's business.
     */
    #[Route('/share/visit', name: 'public_share_visit', methods: ['POST'])]
    public function shareVisit(Request $request): Response
    {
        $code = (string) $request->request->get('code', '');
        if (ShareRewardService::isValidCode($code)) {
            $this->shares->recordVisit($code, (string) $request->getClientIp(), (string) $request->headers->get('User-Agent', ''));
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /** The picture, or the game's crest when it could not be drawn. */
    private function imageResponse(?string $png): Response
    {
        if ($png === null) {
            $response = $this->redirect('/logo-512.png');
            $response->headers->set('Cache-Control', 'no-store');

            return $response;
        }

        $response = new Response($png, Response::HTTP_OK, ['Content-Type' => 'image/png']);
        $response->setPublic();
        $response->setMaxAge(PublicDirectoryService::TTL);

        return $response;
    }

    private function shareCode(Request $request): ?string
    {
        $code = (string) $request->query->get('s', '');

        return ShareRewardService::isValidCode($code) ? $code : null;
    }

    /** @return array<string, string> */
    private function shareParam(Request $request): array
    {
        $code = $this->shareCode($request);

        return $code !== null ? ['s' => $code] : [];
    }
}
