<?php

namespace App\Controller;

use App\Entity\Client;
use App\Entity\Negotiation;
use App\Entity\PriceList;
use App\Entity\PriceListItem;
use App\Futura\FichaCliente;
use App\Futura\FuturaData;
use App\Pricing\Futura\EntryKits;
use App\Security\CurrentCompany;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Módulos da Futura Tintas vindos do artifact "Novos clientes":
 *  - kits de entrada (1º pedido de loja nova) → linhas do simulador;
 *  - mapa de mercado: painel (UFs, regiões imediatas, municípios, GeoJSON), lojas do CNPJ por
 *    município, rede (raiz do CNPJ) e clientes Futura no mapa;
 *  - prospect: cadastrar uma loja do CNPJ como cliente, para negociar o kit.
 */
class FuturaController extends ApiController
{
    public function __construct(
        CurrentCompany $scope,
        private readonly EntityManagerInterface $em,
        private readonly FuturaData $data,
    ) {
        parent::__construct($scope);
    }

    /**
     * Kit de entrada para um cliente (perfil do cadastro) ou para um perfil informado
     * (?tipo=T|M&porte=1..3&uf=SP). Com ?priceListId, cada opção traz as linhas prontas para a VT.
     */
    #[Route('/api/futura/kits', name: 'futura_kits', methods: ['GET'])]
    public function kits(Request $request): JsonResponse
    {
        $company = $this->company($request);
        $cfg = $company->settings();
        $q = $request->query;
        $client = $q->get('clientId') ? $this->owned($this->em->find(Client::class, (int) $q->get('clientId')), $company) : null;
        $tipo = $q->get('tipo') ?: $client?->getStoreType();
        $porte = $q->get('porte') ? (int) $q->get('porte') : $client?->getPorte();
        $uf = $q->get('uf') ?: $client?->getState();
        $kit = EntryKits::forProfile($this->data->json('kits.json'), $tipo, $porte, $cfg->regionOf($uf));
        if (!$kit) {
            return new JsonResponse(['kit' => null, 'motivo' => $uf ? 'Sem kit para esse perfil.' : 'Cliente sem UF: informe o estado.']);
        }
        $codes = [];
        if ($q->get('priceListId')) {
            /** @var PriceList $list */
            $list = $this->owned($this->em->find(PriceList::class, (int) $q->get('priceListId')), $company);
            foreach ($list->getItems() as $i) {
                /** @var PriceListItem $i */
                $codes[$i->getProduct()->getCode()] = $i->getProduct()->getId();
            }
        }
        $free = array_keys((array) $cfg->toArray()['freeDiscountProducts']);
        foreach ($kit['options'] as &$o) {
            $o['lines'] = $codes ? EntryKits::toLines($o, $codes, $free) : null;
            if (!$this->scope->seesCost()) {
                foreach ($o['items'] as &$it) {
                    unset($it['unitPrice']); // preço do kit vem do simulador, com o índice do cliente
                }
                unset($it);
            }
        }
        unset($o);
        return new JsonResponse(['kit' => $kit, 'profile' => ['tipo' => $tipo, 'porte' => $porte, 'uf' => $uf, 'icmsFactor' => $cfg->icmsFactor($uf)]]);
    }

    /**
     * Ficha do cliente: cadastro + compras (planilha) + negociações + loja no CNPJ.
     * Comercial só vê clientes da própria carteira.
     */
    #[Route('/api/futura/clientes/{id}/ficha', name: 'futura_ficha', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function ficha(int $id, Request $request): JsonResponse
    {
        $company = $this->company($request);
        /** @var Client $c */
        $c = $this->owned($this->em->find(Client::class, $id), $company);
        if (!$this->scope->seesCost() && $c->getOwner()?->getId() !== $this->scope->user()->getId()) {
            throw new NotFoundHttpException('Cliente fora da sua carteira.');
        }
        $compras = $meses = $base = null;
        if ($this->data->available('compras.json') && $c->getErpCode()) {
            $todas = $this->data->json('compras.json');
            $meses = $todas['meses'];
            $base = $todas['source']['to'] ?? null; // recompra medida no fim da base, não "hoje"
            $compras = $todas['clientes'][$c->getErpCode()] ?? null;
        }
        $negs = $this->em->getRepository(Negotiation::class)->findBy(['client' => $c, 'valid' => true], ['id' => 'DESC'], 50);
        $cfg = $company->settings();
        $cliente = [
            'id' => $c->getId(), 'name' => $c->getName(), 'erpCode' => $c->getErpCode(), 'document' => $c->getDocument(),
            'segment' => $c->getSegment(), 'segmentSource' => $c->getSegmentSource(), 'channel' => $c->getChannel(),
            'state' => $c->getState(), 'city' => $c->getCity(), 'cityCode' => $c->getCityCode(), 'regional' => $c->getRegional(),
            'region' => $cfg->regionOf($c->getState()), 'storeType' => $c->getStoreType(), 'porte' => $c->getPorte(),
            'purchaseStatus' => $c->getPurchaseStatus(), 'negotiatorCode' => $c->getNegotiatorCode(),
            'owner' => $c->getOwner()?->getName(), 'volume12m' => $c->getVolume12m(),
            'icmsFactor' => $cfg->icmsFactor($c->getState()),
        ];
        $resumo = array_map(static function (Negotiation $n) {
            $r = $n->getResult() ?? [];
            return [
                'id' => $n->getId(), 'season' => $n->getSeason(), 'kind' => $n->kind(), 'offer' => $n->getOffer()?->getName(),
                'payment' => $n->getPayment(), 'currency' => $n->getCurrency(), 'status' => $n->getStatus(),
                'negotiatedTotal' => $r['totals']['negotiated'] ?? null, 'marginStatus' => $r['orderMargin']['status'] ?? null,
                'createdBy' => $n->getCreatedBy()?->getName(), 'createdAt' => $n->getDateOfCreation()?->format(\DateTimeInterface::ATOM),
            ];
        }, $negs);
        $lojas = $c->getCityCode() ? $this->data->storesOf($c->getCityCode()) : [];
        $ficha = FichaCliente::montar($cliente, $compras, $meses ?? [], $resumo, $lojas, new \DateTimeImmutable($base ?? 'today'));
        $ficha['comprasDisponiveis'] = $this->data->available('compras.json');
        $ficha['baseAte'] = $base;
        return new JsonResponse($ficha);
    }

    /** Volume vendido por produto na base de vendas (seed.json): {código: {gal, skus}} e o período. */
    #[Route('/api/futura/produtos/vendas', name: 'futura_produtos_vendas', methods: ['GET'])]
    public function vendasPorProduto(Request $request): JsonResponse
    {
        $this->company($request);
        if (!$this->data->available('seed.json')) {
            return new JsonResponse(['periodo' => null, 'produtos' => (object) []]);
        }
        $seed = $this->data->json('seed.json');
        $out = [];
        foreach ($seed['products'] ?? [] as $p) {
            $out[$p['code']] = ['gal' => $p['volumeGal'] ?? 0, 'skus' => $p['skus'] ?? null];
        }
        return new JsonResponse(['periodo' => $seed['source'] ?? null, 'produtos' => (object) $out]);
    }

    /** Painel do mapa (artifact): resumo, UFs, regiões imediatas, municípios e GeoJSON — em mil litros. */
    #[Route('/api/futura/mercado/painel', name: 'futura_painel', methods: ['GET'])]
    public function painel(Request $request): Response
    {
        $this->company($request);
        return new Response($this->data->raw('mercado/painel.json'), 200, ['Content-Type' => 'application/json', 'Cache-Control' => 'private, max-age=3600']);
    }

    /** Clientes Futura com município, para o mapa (comercial: só a própria carteira). */
    #[Route('/api/futura/mercado/clientes', name: 'futura_mapa_clientes', methods: ['GET'])]
    public function clientesMapa(Request $request): JsonResponse
    {
        $company = $this->company($request);
        $qb = $this->em->getRepository(Client::class)->createQueryBuilder('c')
            ->where('c.company = :co AND c.valid = true AND c.cityCode IS NOT NULL')->setParameter('co', $company);
        if (!$this->scope->seesCost()) {
            $qb->andWhere('c.owner = :u')->setParameter('u', $this->scope->user());
        }
        return new JsonResponse(array_map(static fn (Client $c) => [
            'id' => $c->getId(), 'name' => $c->getName(), 'cityCode' => $c->getCityCode(), 'segment' => $c->getSegment(),
            'status' => $c->getPurchaseStatus(), 'volume12m' => $c->getVolume12m(), 'negotiator' => $c->getNegotiatorCode(),
            'storeType' => $c->getStoreType(), 'porte' => $c->getPorte(),
        ], $qb->getQuery()->getResult()));
    }

    /** Lojas do CNPJ num município (?tipo=T|M|X filtra o grupo: tintas, material, outros). */
    #[Route('/api/futura/mercado/lojas/{cityCode}', name: 'futura_lojas', methods: ['GET'], requirements: ['cityCode' => '\d{7}'])]
    public function lojas(int $cityCode, Request $request): JsonResponse
    {
        $this->company($request);
        $tipo = $request->query->get('tipo');
        $grupo = ['T' => 'T', 'M' => 'M', 'AT' => 'X', 'AM' => 'X', 'S' => 'X', 'F' => 'X'];
        $lojas = $this->data->storesOf($cityCode);
        if ($tipo) {
            $lojas = array_values(array_filter($lojas, static fn ($l) => ($grupo[$l['tipo']] ?? 'X') === $tipo));
        }
        return new JsonResponse($lojas);
    }

    /** Todas as lojas da mesma empresa (raiz do CNPJ), em qualquer município. */
    #[Route('/api/futura/mercado/rede/{raiz}', name: 'futura_rede', methods: ['GET'], requirements: ['raiz' => '\d{8}'])]
    public function rede(string $raiz, Request $request): JsonResponse
    {
        $this->company($request);
        $redes = $this->data->json('mercado/redes.json');
        return new JsonResponse(array_map(static fn ($r) => ['cityCode' => $r[0], 'nome' => $r[1], 'endereco' => $r[2], 'tipo' => $r[3]], $redes[$raiz] ?? []));
    }

    /**
     * Cadastra uma loja do CNPJ como cliente PROSPECT (para negociar o kit de entrada).
     * Body: {cityCode, uf, nome, cnpj?, tipo (T|M), porte (1..3)}. Sem volume: segmento mais baixo.
     */
    #[Route('/api/futura/prospects', name: 'futura_prospect', methods: ['POST'])]
    public function prospect(Request $request): JsonResponse
    {
        $company = $this->company($request);
        $b = $this->body($request);
        foreach (['cityCode', 'uf', 'nome'] as $k) {
            if (empty($b[$k])) {
                throw new BadRequestHttpException("Campo obrigatório: {$k}.");
            }
        }
        $repo = $this->em->getRepository(Client::class);
        if (!empty($b['cnpj']) && ($ja = $repo->findOneBy(['company' => $company, 'document' => $b['cnpj'], 'cityCode' => (int) $b['cityCode']]))) {
            return new JsonResponse(['id' => $ja->getId(), 'name' => $ja->getName(), 'existing' => true]);
        }
        $cfg = $company->settings();
        $bands = $cfg->segmentBands();
        usort($bands, static fn ($a, $b) => $a['min'] <=> $b['min']);
        $user = $this->scope->user();
        $c = (new Client())->setCompany($company)->setName(mb_substr((string) $b['nome'], 0, 160))->setDocument($b['cnpj'] ?? null)
            ->setCityCode((int) $b['cityCode'])->setState(mb_strtoupper((string) $b['uf']))->setCity($b['municipio'] ?? null)
            ->setStoreType(\in_array($b['tipo'] ?? null, ['T', 'M'], true) ? $b['tipo'] : null)
            ->setPorte(isset($b['porte']) ? max(1, min(3, (int) $b['porte'])) : null)
            ->setChannel($cfg->channelCodes()[0] ?? null)->setPurchaseStatus('Novo')
            ->setSegment($bands[0]['segment'] ?? null, Client::SEGMENT_SOURCE_MANUAL)
            ->setOwner($user->getCommercialRole() ? $user : null);
        $this->em->persist($c);
        $this->em->flush();
        return new JsonResponse(['id' => $c->getId(), 'name' => $c->getName(), 'existing' => false], 201);
    }
}
