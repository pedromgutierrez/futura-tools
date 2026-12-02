<?php

namespace App\Controller;

use App\Entity\Client;
use App\Entity\PriceList;
use App\Entity\PriceListItem;
use App\Entity\Product;
use App\Security\CurrentCompany;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Cadastros de leitura: produtos, listas de preço e clientes da empresa. */
class CatalogController extends ApiController
{
    public function __construct(CurrentCompany $scope, private readonly EntityManagerInterface $em)
    {
        parent::__construct($scope);
    }

    /** Busca de produtos por nome OU princípio ativo (autocomplete da venda transacional). */
    #[Route('/api/products', name: 'products', methods: ['GET'])]
    public function products(Request $request): JsonResponse
    {
        $company = $this->company($request);
        $q = trim((string) $request->query->get('q', ''));
        $qb = $this->em->getRepository(Product::class)->createQueryBuilder('p')
            ->where('p.company = :c AND p.valid = true')->setParameter('c', $company)->orderBy('p.name')
            ->setMaxResults($request->query->getBoolean('todos') ? 5000 : 200);
        if ($q !== '') {
            $qb->andWhere('LOWER(p.name) LIKE :q OR LOWER(p.activeIngredient) LIKE :q OR LOWER(p.code) LIKE :q')
                ->setParameter('q', '%' . mb_strtolower($q) . '%');
        }
        return new JsonResponse(array_map(static fn (Product $p) => [
            'id' => $p->getId(), 'code' => $p->getCode(), 'name' => $p->getName(), 'unit' => $p->getUnit(),
            'productClass' => $p->getProductClass(), 'portfolioSegment' => $p->getPortfolioSegment(),
            'subsegment' => $p->getSubsegment(), 'activeIngredient' => $p->getActiveIngredient(),
            'packageMultiple' => $p->getPackageMultiple(),
        ], $qb->getQuery()->getResult()));
    }

    #[Route('/api/price-lists', name: 'price_lists', methods: ['GET'])]
    public function priceLists(Request $request): JsonResponse
    {
        $company = $this->company($request);
        return new JsonResponse(array_map(fn (PriceList $l) => $this->list($l, false),
            $this->em->getRepository(PriceList::class)->findBy(['company' => $company, 'valid' => true], ['id' => 'DESC'])));
    }

    #[Route('/api/price-lists/{id}', name: 'price_list', methods: ['GET'])]
    public function priceList(int $id, Request $request): JsonResponse
    {
        $company = $this->company($request);
        return new JsonResponse($this->list($this->owned($this->em->find(PriceList::class, $id), $company), true));
    }

    #[Route('/api/clients', name: 'clients', methods: ['GET'])]
    public function clients(Request $request): JsonResponse
    {
        $company = $this->company($request);
        $q = trim((string) $request->query->get('q', ''));
        // ?carteira=1 devolve a carteira inteira (até 5.000) ordenada por volume; senão, busca (100, por nome).
        $carteira = $request->query->getBoolean('carteira');
        $qb = $this->em->getRepository(Client::class)->createQueryBuilder('c')
            ->where('c.company = :co AND c.valid = true')->setParameter('co', $company)
            ->setMaxResults($carteira ? 5000 : 100);
        $carteira ? $qb->orderBy('c.volume12m', 'DESC')->addOrderBy('c.name') : $qb->orderBy('c.name');
        if ($q !== '') {
            $qb->andWhere('LOWER(c.name) LIKE :q OR c.document LIKE :q OR c.erpCode LIKE :q')->setParameter('q', '%' . mb_strtolower($q) . '%');
        }
        foreach (['status' => 'purchaseStatus', 'uf' => 'state', 'segmento' => 'segment', 'negociador' => 'negotiatorCode'] as $param => $field) {
            if (($v = $request->query->get($param)) !== null && $v !== '') {
                $qb->andWhere("c.{$field} = :{$param}")->setParameter($param, $v);
            }
        }
        // Comercial vê só a própria carteira (regra do Odin para a Home).
        if ($this->isGranted('ROLE_COMERCIAL') && !$this->scope->seesCost()) {
            $qb->andWhere('c.owner = :u')->setParameter('u', $this->scope->user());
        }
        return new JsonResponse(array_map(static fn (Client $c) => [
            'id' => $c->getId(), 'name' => $c->getName(), 'document' => $c->getDocument(), 'segment' => $c->getSegment(),
            'segmentSource' => $c->getSegmentSource(), 'regional' => $c->getRegional(), 'state' => $c->getState(),
            'owner' => $c->getOwner()?->getName(), 'erpCode' => $c->getErpCode(), 'city' => $c->getCity(), 'cityCode' => $c->getCityCode(),
            'volume12m' => $c->getVolume12m(), 'purchaseStatus' => $c->getPurchaseStatus(), 'negotiatorCode' => $c->getNegotiatorCode(),
            'storeType' => $c->getStoreType(), 'porte' => $c->getPorte(),
        ], $qb->getQuery()->getResult()));
    }

    private function list(PriceList $l, bool $withItems): array
    {
        $out = [
            'id' => $l->getId(), 'name' => $l->getName(), 'kind' => $l->getKind(), 'season' => $l->getSeason(),
            'currency' => $l->getCurrency(), 'baseDate' => self::d($l->getBaseDate()),
            'validFrom' => self::d($l->getValidFrom()), 'validTo' => self::d($l->getValidTo()),
            'paymentModalities' => $l->getPaymentModalities(), 'itemCount' => $l->getItems()->count(),
        ];
        if ($withItems) {
            $seesCost = $this->scope->seesCost();
            $out['items'] = array_map(static function (PriceListItem $i) use ($seesCost) {
                $e = $i->toEngine();
                $e['code'] = $i->getProduct()->getCode();
                if (!$seesCost) {
                    unset($e['managementCost']);
                }
                return $e;
            }, $l->getItems()->toArray());
        }
        return $out;
    }
}
