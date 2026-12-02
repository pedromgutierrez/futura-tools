<?php

namespace App\Futura;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Arquivos extraídos do artifact "Novos clientes" (tools/futura/extract_artifact.py), em
 * data/futura/ — FORA do git: têm custo, política e contato de 170 mil lojas.
 *
 *   kits.json, politica.json, mercado/painel.json, mercado/lojas/<IBGE>.json, mercado/redes.json
 *
 * Leitura só sob demanda e por arquivo pequeno (lojas por município), para a API não carregar a
 * base inteira de lojas a cada requisição.
 */
final class FuturaData
{
    private string $dir;

    public function __construct(string $projectDir)
    {
        $this->dir = rtrim($projectDir, '/') . '/data/futura';
    }

    public function path(string $file): string
    {
        return $this->dir . '/' . $file;
    }

    public function available(string $file): bool
    {
        return is_file($this->dir . '/' . $file);
    }

    /** @return array<mixed> */
    public function json(string $file): array
    {
        $path = $this->dir . '/' . $file;
        if (!is_file($path)) {
            throw new NotFoundHttpException("Dados da Futura não carregados ({$file}). Rode tools/futura/extract_artifact.py no servidor.");
        }
        return json_decode((string) file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR);
    }

    /** Conteúdo cru (o painel do mapa vai direto para a tela, sem decodificar no PHP). */
    public function raw(string $file): string
    {
        $path = $this->dir . '/' . $file;
        if (!is_file($path)) {
            throw new NotFoundHttpException("Dados da Futura não carregados ({$file}). Rode tools/futura/extract_artifact.py no servidor.");
        }
        return (string) file_get_contents($path);
    }

    /**
     * Dados do artifact para o FuturaCompanyBuilder: catálogo, política, carteira e UF por município.
     * Nulo quando o extract_artifact.py ainda não rodou (o builder cai nos preços DEMO).
     *
     * @return array<string, mixed>|null
     */
    public function artifact(): ?array
    {
        if (!$this->available('catalogo.json')) {
            return null;
        }
        $art = ['catalogo' => $this->json('catalogo.json'), 'politica' => $this->json('politica.json'),
            'carteira' => $this->available('carteira.json') ? $this->json('carteira.json') : [], 'ufByCity' => []];
        if ($this->available('mercado/painel.json')) {
            $cid = $this->json('mercado/painel.json')['cid'];
            [$iCod, $iUf] = [array_search('cod', $cid['k'], true), array_search('uf', $cid['k'], true)];
            foreach ($cid['v'] as $r) {
                $art['ufByCity'][$r[$iCod]] = $r[$iUf];
            }
        }
        return $art;
    }

    /** @return list<array<string, mixed>> lojas do município (código IBGE) */
    public function storesOf(int $cityCode): array
    {
        return $this->available("mercado/lojas/{$cityCode}.json") ? $this->json("mercado/lojas/{$cityCode}.json") : [];
    }
}
