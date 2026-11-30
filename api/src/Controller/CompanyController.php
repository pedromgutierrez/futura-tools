<?php

namespace App\Controller;

use App\Pricing\Config\CompanySettings;
use App\Security\CurrentCompany;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Usuário logado e configuração de precificação da empresa (spec v2 §2). */
class CompanyController extends ApiController
{
    public function __construct(CurrentCompany $scope, private readonly EntityManagerInterface $em)
    {
        parent::__construct($scope);
    }

    /** Quem sou, em que empresa, com que papel na hierarquia — a tela monta menus e rótulos daqui. */
    #[Route('/api/me', name: 'me', methods: ['GET'])]
    public function me(Request $request): JsonResponse
    {
        $u = $this->scope->user();
        $company = $this->company($request);
        $cfg = $company->settings();
        $level = $cfg->roleLevel($u->getCommercialRole());
        return new JsonResponse([
            'email' => $u->getEmail(),
            'name' => $u->getName(),
            'roles' => $u->getRoles(),
            'company' => ['id' => $company->getId(), 'name' => $company->getName(), 'slug' => $company->getSlug()],
            'commercialRole' => ['code' => $u->getCommercialRole(), 'name' => $cfg->roleName($u->getCommercialRole()), 'level' => $level],
            // decide exceções quem tem alguém abaixo na cadeia (ou é admin do hub)
            'decidesExceptions' => $level > 0 || $this->isGranted('ROLE_ADMIN'),
            'seesCost' => $this->scope->seesCost(),
            'settings' => $cfg->toArray(),
        ]);
    }

    #[Route('/api/company/settings', name: 'company_settings', methods: ['GET'])]
    public function settings(Request $request): JsonResponse
    {
        return new JsonResponse($this->company($request)->settings()->toArray() + ['defaults' => CompanySettings::DEFAULTS]);
    }

    /** Alteração parcial; valida antes de gravar. Body: qualquer subconjunto das chaves de DEFAULTS. */
    #[Route('/api/company/settings', name: 'company_settings_update', methods: ['PUT'])]
    #[IsGranted('ROLE_PRICING')]
    public function update(Request $request): JsonResponse
    {
        $company = $this->company($request);
        $new = $company->settings()->with($this->body($request));
        if ($problems = $new->problems()) {
            return new JsonResponse(['erro' => implode(' ', $problems)], 422);
        }
        $company->setSettings($new);
        $this->em->flush();
        return new JsonResponse($new->toArray());
    }
}
