<?php

declare(strict_types=1);

namespace Simp\Pindrop\Modules\api_auth\src\Auth;

use Simp\Pindrop\Database\DatabaseService;
use Simp\Pindrop\Entity\User\CurrentUser;
use Simp\Pindrop\Entity\User\User;
use Simp\Pindrop\Logger\LoggerInterface;

/**
 * The "current user" for a request authenticated by an API token.
 *
 * CurrentUser::isLoggedIn() relies on a user_session row id that API requests do not
 * have, so this subclass reports itself as logged in directly. It is never persisted:
 * create() is disabled so no user_session row can be written for an API request.
 */
final class ApiTokenUser extends CurrentUser
{
    public function __construct(
        DatabaseService $db,
        LoggerInterface $logger,
        private readonly User $apiUser,
        private readonly int $tokenId
    ) {
        parent::__construct($db, $logger);
        $this->setUserId((int) $apiUser->getId());
        $this->setUser($apiUser);
        $this->setUserData($apiUser->toArray());
    }

    public function isLoggedIn(): bool
    {
        return true;
    }

    public function getUser(): ?User
    {
        return $this->apiUser;
    }

    public function getUserId(): ?int
    {
        return (int) $this->apiUser->getId();
    }

    public function isExpired(): bool
    {
        return false;
    }

    /** API requests never create a session row. */
    public function create(): bool
    {
        return false;
    }

    public function getTokenId(): int
    {
        return $this->tokenId;
    }
}
