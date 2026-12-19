<?php

namespace Simp\Pindrop\Modules\xvideos\src\Controller;

use Psr\Container\ContainerInterface;
use Simp\Pindrop\Controller\ControllerBase;
use Simp\Pindrop\Entity\User\User;
use Simp\Pindrop\Modules\xvideos\src\Service\XvideosApiService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

class XvideosApiController extends ControllerBase
{
    /**
     * Only these roles may use the API. AuthMiddleware lets admin and super_admin through any
     * permission-protected route, so the role is enforced here as well.
     */
    private const array ALLOWED_ROLES = ['developer'];

    public function __construct(private XvideosApiService $apiService)
    {
        parent::__construct();
    }

    public static function create(ContainerInterface $container): static
    {
        return new static($container->get('xvideos.api.service'));
    }

    public function index(Request $request, string $route_name, array $options): JsonResponse
    {
        if (($denied = $this->denyUnlessDeveloper()) !== null) {
            return $denied;
        }

        $pagination = $this->paginationParameters($request);
        if ($pagination === null) {
            return $this->invalidPaginationResponse();
        }

        return new JsonResponse($this->apiService->listVideos(...$pagination));
    }

    public function show(Request $request, string $route_name, array $options): JsonResponse
    {
        if (($denied = $this->denyUnlessDeveloper()) !== null) {
            return $denied;
        }

        $videoId = trim((string) ($request->query->all()['video_id'] ?? $options['video_id'] ?? ''));
        if ($videoId === '') {
            return new JsonResponse(['error' => 'A video ID is required.'], 400);
        }

        $video = $this->apiService->getVideo($videoId);
        if ($video === null) {
            return new JsonResponse(['error' => 'Video not found.'], 404);
        }

        return new JsonResponse(['data' => $video]);
    }

    /** Search by video title only. */
    public function search(Request $request, string $route_name, array $options): JsonResponse
    {
        if (($denied = $this->denyUnlessDeveloper()) !== null) {
            return $denied;
        }

        return $this->searchVideos($request, null);
    }

    public function searchTags(Request $request, string $route_name, array $options): JsonResponse
    {
        if (($denied = $this->denyUnlessDeveloper()) !== null) {
            return $denied;
        }

        return $this->searchVideos($request, 'tags');
    }

    public function searchPerformers(Request $request, string $route_name, array $options): JsonResponse
    {
        if (($denied = $this->denyUnlessDeveloper()) !== null) {
            return $denied;
        }

        return $this->searchVideos($request, 'performers');
    }

    public function searchCategories(Request $request, string $route_name, array $options): JsonResponse
    {
        if (($denied = $this->denyUnlessDeveloper()) !== null) {
            return $denied;
        }

        return $this->searchVideos($request, 'categories');
    }

    public function searchChannels(Request $request, string $route_name, array $options): JsonResponse
    {
        if (($denied = $this->denyUnlessDeveloper()) !== null) {
            return $denied;
        }

        return $this->searchVideos($request, 'channels');
    }

    public function tags(Request $request, string $route_name, array $options): JsonResponse
    {
        if (($denied = $this->denyUnlessDeveloper()) !== null) {
            return $denied;
        }

        return $this->taxonomyIndex($request, 'tags');
    }

    public function performers(Request $request, string $route_name, array $options): JsonResponse
    {
        if (($denied = $this->denyUnlessDeveloper()) !== null) {
            return $denied;
        }

        return $this->taxonomyIndex($request, 'performers');
    }

    public function categories(Request $request, string $route_name, array $options): JsonResponse
    {
        if (($denied = $this->denyUnlessDeveloper()) !== null) {
            return $denied;
        }

        return $this->taxonomyIndex($request, 'categories');
    }

    public function channels(Request $request, string $route_name, array $options): JsonResponse
    {
        if (($denied = $this->denyUnlessDeveloper()) !== null) {
            return $denied;
        }

        return $this->taxonomyIndex($request, 'channels');
    }

    public function videosByTag(Request $request, string $route_name, array $options): JsonResponse
    {
        if (($denied = $this->denyUnlessDeveloper()) !== null) {
            return $denied;
        }
        
        return $this->videosByTaxonomy($request, 'tags');
    }

    public function videosByPerformer(Request $request, string $route_name, array $options): JsonResponse
    {
        if (($denied = $this->denyUnlessDeveloper()) !== null) {
            return $denied;
        }

        return $this->videosByTaxonomy($request, 'performers');
    }

    public function videosByCategory(Request $request, string $route_name, array $options): JsonResponse
    {
        if (($denied = $this->denyUnlessDeveloper()) !== null) {
            return $denied;
        }

        return $this->videosByTaxonomy($request, 'categories');
    }

    public function videosByChannel(Request $request, string $route_name, array $options): JsonResponse
    {
        if (($denied = $this->denyUnlessDeveloper()) !== null) {
            return $denied;
        }

        return $this->videosByTaxonomy($request, 'channels');
    }

    /** Returns a 403 response unless the current user has an allowed role. */
    private function denyUnlessDeveloper(): ?JsonResponse
    {
        $user = \getAppContainer()->get('current_user')?->getUser();

        if (!$user instanceof User || !in_array($user->getRole(), self::ALLOWED_ROLES, true)) {
            return new JsonResponse(
                ['error' => 'forbidden', 'message' => 'The Xvideos API is available to developers only.'],
                403,
                ['Cache-Control' => 'no-store']
            );
        }

        return null;
    }

    /** Shared by the title search ($area = null) and the per-area searches. */
    private function searchVideos(Request $request, ?string $area): JsonResponse
    {
        // all() instead of get(): get() throws BadRequestException for ?q[]=x, all() lets us answer 400.
        $rawQuery = $request->query->all()['q'] ?? null;

        if ($area === null) {
            if (!is_string($rawQuery) || trim($rawQuery) === '') {
                return new JsonResponse(['error' => 'A non-empty q query parameter is required.'], 400);
            }
            if (mb_strlen(trim($rawQuery)) > XvideosApiService::MAX_QUERY_LENGTH) {
                return new JsonResponse([
                    'error' => sprintf('q cannot be longer than %d characters.', XvideosApiService::MAX_QUERY_LENGTH),
                ], 400);
            }
            $query = trim($rawQuery);
        } else {
            $values = [];
            if (is_string($rawQuery)) {
                $values = [$rawQuery];
            } elseif (is_array($rawQuery)) {
                $values = $rawQuery;
            }

            $values = array_values(array_filter(array_map(
                static fn(mixed $value): string => is_string($value) ? trim($value) : '',
                $values
            ), static fn(string $value): bool => $value !== ''));

            if ($values === []) {
                return new JsonResponse(['error' => 'A non-empty q query parameter is required.'], 400);
            }
            foreach ($values as $value) {
                if (mb_strlen($value) > XvideosApiService::MAX_QUERY_LENGTH) {
                    return new JsonResponse([
                        'error' => sprintf('q cannot be longer than %d characters.', XvideosApiService::MAX_QUERY_LENGTH),
                    ], 400);
                }
            }

            $query = count($values) === 1 ? $values[0] : $values;
        }

        $pagination = $this->paginationParameters($request);
        if ($pagination === null) {
            return $this->invalidPaginationResponse();
        }

        return new JsonResponse(
            $area === null
                ? $this->apiService->searchVideos($query, ...$pagination)
                : $this->apiService->searchVideosByArea($area, $query, ...$pagination)
        );
    }

    private function taxonomyIndex(Request $request, string $type): JsonResponse
    {
        $pagination = $this->paginationParameters($request);
        if ($pagination === null) {
            return $this->invalidPaginationResponse();
        }

        return new JsonResponse($this->apiService->listTaxonomy($type, ...$pagination));
    }

    private function videosByTaxonomy(Request $request, string $type): JsonResponse
    {
        $nameQuery = $request->query->all()['name'] ?? null;
        if (!is_string($nameQuery) || trim($nameQuery) === '') {
            return new JsonResponse(['error' => 'A taxonomy name is required.'], 400);
        }
        $name = trim($nameQuery);

        $pagination = $this->paginationParameters($request);
        if ($pagination === null) {
            return $this->invalidPaginationResponse();
        }

        return new JsonResponse($this->apiService->listVideosByTaxonomy($type, $name, ...$pagination));
    }

    private function paginationParameters(Request $request): ?array
    {
        $page = $this->positiveIntegerQuery($request, 'page', 1);
        $perPage = $this->positiveIntegerQuery($request, 'per_page', 25);

        if ($page === null || $perPage === null || $perPage > 100) {
            return null;
        }
        if ($page - 1 > intdiv(PHP_INT_MAX, $perPage)) {
            return null;
        }

        return [$page, $perPage];
    }

    private function invalidPaginationResponse(): JsonResponse
    {
        return new JsonResponse([
            'error' => 'page and per_page must be positive integers; per_page cannot exceed 100.',
        ], 400);
    }

    private function positiveIntegerQuery(Request $request, string $name, int $default): ?int
    {
        $value = $request->query->all()[$name] ?? $default;
        if (!is_string($value) && !is_int($value)) {
            return null;
        }

        $integer = filter_var($value, FILTER_VALIDATE_INT);
        return $integer !== false && $integer > 0 ? $integer : null;
    }
}
