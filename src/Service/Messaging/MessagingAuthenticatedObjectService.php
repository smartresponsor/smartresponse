<?php

declare(strict_types=1);

namespace App\Service\Messaging;

use App\Accessing\Entity\Access\AccessEntity;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Uid\MaxUuid;
use Symfony\Component\Uid\NilUuid;
use Symfony\Component\Uid\Uuid;

/**
 * Resolves the authenticated Host account's Object identity.
 *
 * This is not a Messaging membership or tenant authorization decision.
 */
final readonly class MessagingAuthenticatedObjectService
{
    public function __construct(private Security $security)
    {
    }

    public function resolve(): ?string
    {
        $user = $this->security->getUser();
        if (!$user instanceof AccessEntity || null === $user->getId() || 0 >= $user->getId()
            || !$this->security->isGranted('IS_AUTHENTICATED_FULLY')
            || $this->security->isGranted('IS_IMPERSONATOR')) {
            return null;
        }

        try {
            $encoded = $user->getObjectUuid();
            $uuid = Uuid::fromString($encoded);
        } catch (\InvalidArgumentException) {
            return null;
        }

        if ($uuid->toBase32() !== $encoded || $uuid instanceof NilUuid || $uuid instanceof MaxUuid) {
            return null;
        }

        return $uuid->toRfc4122();
    }
}
