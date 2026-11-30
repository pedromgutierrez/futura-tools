<?php

namespace App\Security;

use App\Entity\User;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Barra o login de conta desativada (`valid = false`).
 *
 * O provider casa só pelo e-mail, então sem isto um usuário desativado — seja um XAgro que saiu
 * da hierarquia na plataforma, seja uma conta local recolhida pela reconciliação — continuaria
 * entrando normalmente. Vale para os dois firewalls: formulário do backoffice e JWT da API.
 */
final class UserChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user): void
    {
        if ($user instanceof User && !$user->isValid()) {
            throw new CustomUserMessageAccountStatusException('Conta desativada.');
        }
    }

    public function checkPostAuth(UserInterface $user): void
    {
        // nada a checar depois da autenticação
    }
}
