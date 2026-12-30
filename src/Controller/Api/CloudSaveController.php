<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Dto\CloudSaveClaimRequest;
use App\Dto\CloudSavePushRequest;
use App\Entity\Club;
use App\Entity\User;
use App\Service\CloudSave\CloudSaveException;
use App\Service\CloudSave\CloudSaveService;
use App\Service\ClubResolver;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

/** Push a club to the cloud, pull it onto another phone. See docs/api/cloud-saves.md. */
#[Route('/api/cloud-saves')]
class CloudSaveController extends AbstractController
{
    public function __construct(
        private readonly CloudSaveService $cloudSaves,
        private readonly ClubResolver     $clubResolver,
    ) {}

    #[Route('', name: 'api_cloud_saves', methods: ['GET'])]
    public function overview(): JsonResponse
    {
        return $this->json($this->cloudSaves->overview($this->account()));
    }

    #[Route('/{clubId}/uploads', name: 'api_cloud_save_push', methods: ['POST'])]
    public function begin(string $clubId, #[MapRequestPayload] CloudSavePushRequest $push): JsonResponse
    {
        return $this->answer(fn (): array => $this->cloudSaves->beginPush(
            $this->account(), $this->club($clubId),
            $push->deviceId, $push->deviceName, $push->baseRevision, $push->takeOver,
            $push->sizeBytes, $push->md5, $push->dbVersion, $push->appVersion, $push->meta,
        ));
    }

    #[Route('/{clubId}/uploads/{uploadId}/complete', name: 'api_cloud_save_push_complete', methods: ['POST'])]
    public function complete(string $clubId, string $uploadId): JsonResponse
    {
        return $this->answer(fn (): array => [
            'save' => $this->cloudSaves->completePush($this->account(), $this->club($clubId), $uploadId),
        ]);
    }

    #[Route('/{clubId}/download', name: 'api_cloud_save_pull', methods: ['GET'])]
    public function pull(string $clubId): JsonResponse
    {
        return $this->answer(fn (): array => $this->cloudSaves->pull($this->club($clubId)));
    }

    #[Route('/{clubId}/claim', name: 'api_cloud_save_claim', methods: ['POST'])]
    public function claim(string $clubId, #[MapRequestPayload] CloudSaveClaimRequest $claim): JsonResponse
    {
        return $this->answer(fn (): array => [
            'save' => $this->cloudSaves->claim($this->club($clubId), $claim->deviceId, $claim->deviceName, $claim->revision),
        ]);
    }

    #[Route('/{clubId}', name: 'api_cloud_save_delete', methods: ['DELETE'])]
    public function delete(string $clubId): JsonResponse
    {
        return $this->answer(function () use ($clubId): array {
            $this->cloudSaves->delete($this->club($clubId));

            return ['deleted' => true];
        });
    }

    private function account(): User
    {
        /** @var User $user the ^/api access rule requires a signed-in account */
        $user = $this->getUser();

        return $user;
    }

    private function club(string $clubId): Club
    {
        /** @var Club $club never null when an id is named: an unknown one throws */
        $club = $this->clubResolver->resolve($this->account(), $clubId);

        return $club;
    }

    /** @param callable(): array<string, mixed> $do */
    private function answer(callable $do): JsonResponse
    {
        try {
            return $this->json($do());
        } catch (CloudSaveException $e) {
            return $this->json([
                'error' => $e->slug,
                ...($e->save !== null ? ['save' => $this->cloudSaves->describe($e->save)] : []),
            ], $e->status);
        }
    }
}
