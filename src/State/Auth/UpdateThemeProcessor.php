<?php

declare(strict_types=1);

namespace App\State\Auth;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\Auth\Me;
use App\ApiResource\Auth\ThemeSettings;
use App\Auth\AuthError;
use App\Auth\AuthException;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;

/** @implements ProcessorInterface<ThemeSettings, Me> */
final readonly class UpdateThemeProcessor implements ProcessorInterface
{
    public function __construct(
        private Security $security,
        private EntityManagerInterface $em,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Me
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new AuthException(AuthError::TokenInvalid);
        }

        $user->changeTheme(
            $data->mode ?? throw new \LogicException('Validated: mode is not null.'),
            $data->palette ?? throw new \LogicException('Validated: palette is not null.'),
        );
        $this->em->flush();

        return Me::fromUser($user);
    }
}
