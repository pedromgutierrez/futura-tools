<?php

namespace App\Controller;

use App\Security\CurrentCompany;
use App\Entity\Company;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Base dos controllers da API: corpo JSON, empresa do escopo e checagem de posse. */
abstract class ApiController extends AbstractController
{
    public function __construct(protected readonly CurrentCompany $scope)
    {
    }

    /** @return array<string, mixed> */
    protected function body(Request $request): array
    {
        return json_decode($request->getContent() ?: '{}', true) ?: [];
    }

    protected function company(Request $request): Company
    {
        return $this->scope->get($request->headers->get('X-Zeus-Company'));
    }

    /** Garante que a entidade pertence à empresa do escopo (senão 404 — não vaza existência). */
    protected function owned(?object $entity, Company $company): object
    {
        if (!$entity || !method_exists($entity, 'getCompany') || $entity->getCompany()?->getId() !== $company->getId()) {
            throw new NotFoundHttpException('Não encontrado.');
        }
        return $entity;
    }

    protected static function d(?\DateTimeInterface $d): ?string
    {
        return $d?->format('Y-m-d');
    }
}
