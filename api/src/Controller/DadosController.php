<?php

namespace App\Controller;

use App\Entity\ClientProductMatrixEntry;
use App\Entity\CollectiveAdjustmentRequest;
use App\Entity\FinancialTerm;
use App\Entity\Negotiation;
use App\Entity\Offer;
use App\Entity\PriceList;
use App\Entity\Product;
use App\Entity\User;
use App\Entity\Client;
use App\Futura\FuturaData;
use App\Security\CurrentCompany;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Aba DADOS: de onde vem cada informação do sistema.
 *  - ERP (conexão futura; hoje: não conectado);
 *  - carga inicial (planilha de vendas + artifact "Novos clientes"), até o ERP substituir;
 *  - valores provisórios, que a Futura precisa confirmar (com "marcar como confirmado");
 *  - o que é criado no próprio sistema.
 */
#[IsGranted('ROLE_PRICING')]
class DadosController extends ApiController
{
    /** Itens provisórios: chave => [título, onde editar (rota), aba]. */
    private const PROVISORIOS = [
        'matriz_tetos' => ['Descontos máximos da Matriz', 'matriz', null],
        'matriz_alcadas' => ['Alçada de cada nível (quanto dá sem pedir exceção)', 'matriz', null],
        'excecao_limites' => ['Limite de exceção que cada nível aprova', 'configuracao', 'equipe'],
        'segmentos_faixas' => ['Faixas de volume dos segmentos', 'configuracao', 'clientes'],
        'juros_prazo' => ['Juros por atraso de prazo e dias sem juros', null, null],
        'desconto_avista' => ['Desconto por pagamento à vista', 'configuracao', 'pagamento'],
        'classes_produto' => ['Classe de cada produto', 'produtos', null],
        'produtos_sem_preco' => ['Produtos sem preço na tabela', 'produtos', null],
    ];

    public function __construct(CurrentCompany $scope, private readonly EntityManagerInterface $em, private readonly FuturaData $data)
    {
        parent::__construct($scope);
    }

    #[Route('/api/dados', name: 'dados', methods: ['GET'])]
    public function fontes(Request $request): JsonResponse
    {
        $company = $this->company($request);
        $cfg = $company->settings();
        $conf = (array) ($cfg->toArray()['confirmations'] ?? []);
        $count = function (string $dql, array $p = []) use ($company): int {
            $q = $this->em->createQuery($dql)->setParameter('c', $company);
            foreach ($p as $k => $v) {
                $q->setParameter($k, $v);
            }
            return (int) $q->getSingleScalarResult();
        };

        // ── carga inicial (arquivos em data/futura)
        $seed = $this->data->available('seed.json') ? $this->data->json('seed.json') : null;
        $pol = $this->data->available('politica.json') ? $this->data->json('politica.json') : null;
        $mtime = fn (string $f) => $this->data->available($f) ? date(\DATE_ATOM, (int) filemtime($this->data->path($f))) : null;
        $carga = [
            [
                'key' => 'planilha', 'nome' => 'Planilha de vendas', 'arquivo' => $seed['source']['file'] ?? null,
                'periodo' => $seed ? ['de' => $seed['source']['from'], 'ate' => $seed['source']['to']] : null,
                'numeros' => $seed ? [
                    ['Linhas de pedido', $seed['source']['rows']], ['Clientes', $seed['totals']['clients']],
                    ['Produtos', $seed['totals']['products']], ['Pedidos', $seed['totals']['orders']],
                ] : [],
                'alimenta' => ['Clientes e segmentos', 'Ficha do cliente (compras, oportunidades)', 'Volume vendido por produto'],
                'erp' => 'Pedidos e notas fiscais, com itens',
                'geradoEm' => $seed['generatedAt'] ?? null, 'disponivel' => (bool) $seed,
                'compras' => $mtime('compras.json'),
            ],
            [
                'key' => 'artifact', 'nome' => 'Artifact "Novos clientes"', 'arquivo' => 'Futura_Tintas___Novos_clientes.html',
                'periodo' => $pol['source']['period'] ?? null ? ['texto' => $pol['source']['period'] . '/2026'] : null,
                'numeros' => array_values(array_filter([
                    $this->data->available('catalogo.json') ? ['Produtos com preço e custo', count($this->data->json('catalogo.json'))] : null,
                    $this->data->available('carteira.json') ? ['Clientes na carteira', count($this->data->json('carteira.json'))] : null,
                    $this->data->available('kits.json') ? ['Perfis de loja com kit de entrada', count($this->data->json('kits.json'))] : null,
                ])),
                'alimenta' => ['Preço de referência e custo', 'Margem mínima, PIS/COFINS, ICMS, índice por perfil', 'Situação de recompra da carteira', 'Kits de entrada', 'Mapa: mercado por cidade e lojas do CNPJ'],
                'erp' => 'Tabela de preço, custos e cadastro de clientes (o mercado e as lojas do CNPJ continuam vindo de fora)',
                'geradoEm' => $mtime('catalogo.json'), 'disponivel' => $this->data->available('catalogo.json'),
            ],
        ];

        // ── valores provisórios
        $season = $this->em->getRepository(PriceList::class)->findOneBy(['company' => $company, 'valid' => true], ['id' => 'DESC'])?->getSeason() ?? '';
        $matriz = $this->em->getRepository(ClientProductMatrixEntry::class)->vigentes($company, $season, new \DateTimeImmutable('today'));
        $tetos = array_map(static fn (ClientProductMatrixEntry $e) => (float) $e->toEngine()['maxAdjustmentPct'], $matriz);
        $alcadaTipica = [];
        foreach ($matriz as $e) {
            $k = json_encode($e->toEngine()['roleAutonomyPct']);
            $alcadaTipica[$k] = ($alcadaTipica[$k] ?? 0) + 1;
        }
        arsort($alcadaTipica);
        $alcada = $alcadaTipica ? json_decode((string) array_key_first($alcadaTipica), true) : [];
        $alteradasPeloSistema = count(array_filter($matriz, static fn (ClientProductMatrixEntry $e) => $e->getCreatedBy() !== null));
        $roles = $cfg->toArray()['roles'];
        $nome = static fn (string $code) => (array_values(array_filter($roles, static fn ($r) => $r['code'] === $code))[0]['name'] ?? $code);
        $term = $this->em->getRepository(FinancialTerm::class)->findOneBy(['company' => $company], ['id' => 'DESC']);
        $produtos = $count('SELECT COUNT(p) FROM App\Entity\Product p WHERE p.company = :c AND p.valid = true');
        $classeAConfirmar = $count("SELECT COUNT(p) FROM App\Entity\Product p WHERE p.company = :c AND p.valid = true AND p.subsegment = 'CLASSE A CONFIRMAR'");
        $lista = $this->em->getRepository(PriceList::class)->findOneBy(['company' => $company, 'valid' => true, 'kind' => PriceList::KIND_PADRAO], ['id' => 'DESC']);
        $semPreco = $produtos - ($lista ? $lista->getItems()->count() : 0);
        $cash = $cfg->toArray()['cashBenefit'];
        $valor = [
            'matriz_tetos' => $tetos ? sprintf('%d células, de %s%% a %s%%%s', count($tetos), self::n(min($tetos)), self::n(max($tetos)), $alteradasPeloSistema ? " · {$alteradasPeloSistema} já alteradas no sistema" : '') : 'sem células',
            'matriz_alcadas' => $alcada ? implode(' · ', array_map(static fn ($k, $v) => $nome($k) . ' ' . self::n($v) . '%', array_keys($alcada), $alcada)) . ($cfg->autonomyMode() === 'CASCATA' ? ' (somando)' : '') : '—',
            'excecao_limites' => implode(' · ', array_map(static fn ($r) => $r['name'] . ' ' . self::n($r['exceptionCapPct'] ?? 0) . '%', $roles)),
            'segmentos_faixas' => implode(' · ', array_map(static fn ($s) => $s['name'] . (($s['minIndex'] ?? null) === null ? ' (manual)' : ' ≥ ' . number_format((float) $s['minIndex'], 0, ',', '.')), $cfg->toArray()['clientSegments'])) . ' gal/ano',
            'juros_prazo' => $term ? sprintf('%s%% ao mês%s', self::n($term->getMonthlyInterestPct()), $term->getInterestStartDate() ? ' a partir de ' . $term->getInterestStartDate()->format('d/m/Y') : '') : '—',
            'desconto_avista' => match ($cash['mode']) {
                'DESLIGADO' => 'sem desconto',
                'POR_CELULA' => 'definido na Matriz',
                default => implode(' · ', array_map(static fn ($k, $v) => "{$k}: " . self::n($v) . '%', array_keys((array) $cash['pctBySeason']), (array) $cash['pctBySeason'])) ?: 'nenhum período',
            },
            'classes_produto' => $classeAConfirmar ? "{$classeAConfirmar} de {$produtos} produtos com classe deduzida pelo nome" : "todas as {$produtos} classes deduzidas pelo nome da linha",
            'produtos_sem_preco' => "{$semPreco} de {$produtos} produtos",
        ];
        $provisorios = [];
        foreach (self::PROVISORIOS as $key => [$titulo, $rota, $aba]) {
            $provisorios[] = ['key' => $key, 'titulo' => $titulo, 'valor' => $valor[$key], 'rota' => $rota, 'aba' => $aba,
                'confirmado' => $conf[$key] ?? null];
        }

        // ── criado no sistema
        $porStatus = fn (string $entity) => array_column($this->em->createQuery("SELECT x.status s, COUNT(x) n FROM {$entity} x WHERE x.company = :c AND x.valid = true GROUP BY x.status")
            ->setParameter('c', $company)->getArrayResult(), 'n', 's');
        $sistema = [
            'negociacoes' => $porStatus(Negotiation::class),
            'campanhas' => $porStatus(Offer::class),
            'excecoesPendentes' => $count('SELECT COUNT(r) FROM App\Entity\CollectiveAdjustmentRequest r JOIN r.negotiation n WHERE n.company = :c AND r.status = :s', ['s' => CollectiveAdjustmentRequest::STATUS_PENDENTE]),
            'excecoesDecididas' => $count('SELECT COUNT(r) FROM App\Entity\CollectiveAdjustmentRequest r JOIN r.negotiation n WHERE n.company = :c AND r.status <> :s', ['s' => CollectiveAdjustmentRequest::STATUS_PENDENTE]),
            'usuarios' => $count('SELECT COUNT(u) FROM App\Entity\User u WHERE u.company = :c AND u.valid = true'),
            'prospects' => $count("SELECT COUNT(x) FROM App\Entity\Client x WHERE x.company = :c AND x.valid = true AND x.purchaseStatus = 'Novo'"),
            'matrizAlteracoes' => $count('SELECT COUNT(m) FROM App\Entity\ClientProductMatrixEntry m WHERE m.company = :c AND m.createdBy IS NOT NULL'),
        ];

        return new JsonResponse([
            'erp' => ['conectado' => false],
            'carga' => $carga,
            'provisorios' => $provisorios,
            'sistema' => $sistema,
        ]);
    }

    /** Marca (ou desmarca) um item provisório como confirmado pela Futura. Body: {key, confirmado: bool}. */
    #[Route('/api/dados/confirmar', name: 'dados_confirmar', methods: ['POST'])]
    public function confirmar(Request $request): JsonResponse
    {
        $company = $this->company($request);
        $b = $this->body($request);
        $key = (string) ($b['key'] ?? '');
        if (!isset(self::PROVISORIOS[$key])) {
            throw new BadRequestHttpException('Item desconhecido.');
        }
        $conf = (array) ($company->settings()->toArray()['confirmations'] ?? []);
        if (!empty($b['confirmado'])) {
            $u = $this->scope->user();
            $conf[$key] = ['by' => $u->getName() ?: $u->getEmail(), 'at' => (new \DateTimeImmutable())->format(\DATE_ATOM)];
        } else {
            unset($conf[$key]);
        }
        $company->setSettings($company->settings()->with(['confirmations' => $conf]));
        $this->em->flush();
        return new JsonResponse(['key' => $key, 'confirmado' => $conf[$key] ?? null]);
    }

    private static function n(float|int|null $v): string
    {
        return rtrim(rtrim(number_format((float) $v, 2, ',', '.'), '0'), ',');
    }
}
