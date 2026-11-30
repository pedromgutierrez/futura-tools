<?php

namespace App\Pricing;

use App\Entity\Company;
use App\Entity\Offer;
use App\Entity\OfferItem;
use App\Entity\PriceList;
use App\Entity\Product;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Cadastro de ofertas (Odin: "Configuração da oferta (CRD)" + "Salvamento automático").
 *
 * - Rascunho aceita salvamentos parciais (o time de Pricing preenche aos poucos).
 * - Ativar exige: nome, cultura, safra, vigência, lista de preços, ≥ 1 regional, ≥ 1 modalidade
 *   e ≥ 1 item com produto; e valida que todo catalisador referenciado existe na oferta.
 * - Ativa não se edita (auditoria): copia-se para um novo rascunho.
 */
final class OfferService
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function serialize(Offer $o): array
    {
        return [
            'id' => $o->getId(),
            'name' => $o->getName(),
            'description' => $o->getDescription(),
            'season' => $o->getSeason(),
            'culture' => $o->getCulture(),
            'currency' => $o->getCurrency(),
            'validFrom' => $o->getValidFrom()?->format('Y-m-d'),
            'validTo' => $o->getValidTo()?->format('Y-m-d'),
            'status' => $o->getStatus(),
            'regionals' => $o->getRegionals(),
            'paymentModalities' => $o->getPaymentModalities(),
            'phases' => $o->getPhases(),
            'priceListId' => $o->getPriceList()?->getId(),
            'items' => array_map(static function (OfferItem $i) {
                $e = $i->toEngine();
                $e['productName'] = $i->getProduct()?->getName();
                $e['locomotive'] = $i->isLocomotive();
                return $e;
            }, $o->getItems()->toArray()),
        ];
    }

    /** Cria ou atualiza um RASCUNHO a partir do JSON da tela. */
    public function saveDraft(Company $company, array $p, ?Offer $offer = null): Offer
    {
        $offer ??= (new Offer())->setCompany($company);
        if (!$offer->isEditable()) {
            throw new \DomainException('Oferta ativa não pode ser editada — copie para um novo rascunho.');
        }
        foreach (['name' => 'setName', 'season' => 'setSeason', 'culture' => 'setCulture', 'currency' => 'setCurrency', 'description' => 'setDescription'] as $k => $set) {
            if (array_key_exists($k, $p)) {
                $offer->$set($p[$k]);
            }
        }
        foreach (['validFrom' => 'setValidFrom', 'validTo' => 'setValidTo'] as $k => $set) {
            if (array_key_exists($k, $p)) {
                $offer->$set($p[$k] ? new \DateTimeImmutable($p[$k]) : null);
            }
        }
        if (isset($p['regionals'])) { $offer->setRegionals($p['regionals']); }
        if (isset($p['paymentModalities'])) { $offer->setPaymentModalities($p['paymentModalities']); }
        if (isset($p['phases'])) { $offer->setPhases($p['phases']); }
        if (array_key_exists('priceListId', $p)) {
            $pl = $p['priceListId'] ? $this->em->find(PriceList::class, (int) $p['priceListId']) : null;
            if ($pl && $pl->getCompany()->getId() !== $company->getId()) {
                throw new \DomainException('Lista de preços de outra empresa.');
            }
            $offer->setPriceList($pl);
        }
        if (isset($p['items'])) {
            $offer->clearItems();
            $this->em->persist($offer);
            $this->em->flush(); // remove os itens antigos antes de recriar (unique offer+slot)
            foreach (array_values($p['items']) as $k => $it) {
                $item = (new OfferItem())->applyValues($it)->setSortOrder($k);
                if (!empty($it['productId'])) {
                    $prod = $this->em->find(Product::class, (int) $it['productId']);
                    if (!$prod || $prod->getCompany()->getId() !== $company->getId()) {
                        throw new \DomainException("Produto {$it['productId']} não encontrado.");
                    }
                    $item->setProduct($prod);
                }
                $offer->addItem($item);
            }
        }
        $this->em->persist($offer);
        $this->em->flush();
        return $offer;
    }

    /** @return list<string> problemas que impedem ativar */
    public function problemsToActivate(Offer $o): array
    {
        $p = [];
        if (!$o->getName() || !$o->getCulture() || !$o->getSeason()) { $p[] = 'Preencha nome, cultura e safra.'; }
        if (!$o->getValidFrom() || !$o->getValidTo()) { $p[] = 'Informe o período de vigência.'; }
        if (!$o->getPriceList()) { $p[] = 'Selecione a lista de preços.'; }
        if (!$o->getRegionals()) { $p[] = 'Selecione ao menos uma regional.'; }
        if (!$o->getPaymentModalities()) { $p[] = 'Selecione ao menos uma modalidade de pagamento.'; }
        $slots = [];
        $comProduto = 0;
        foreach ($o->getItems() as $i) {
            $slots[$i->getSlot()] = true;
            $comProduto += $i->getProduct() ? 1 : 0;
        }
        if ($comProduto === 0) { $p[] = 'A oferta precisa de ao menos um item com produto.'; }
        $phases = array_column($o->getPhases(), 'phase');
        foreach ($o->getItems() as $i) {
            foreach (array_keys($i->getCatalystFactors()) as $s) {
                if (!isset($slots[$s])) { $p[] = "{$i->getSlot()}: catalisador {$s} não existe na oferta."; }
            }
            foreach (array_keys($i->getPhaseTotalFactors()) as $ph) {
                if (!\in_array((int) $ph, array_map('intval', $phases), true)) { $p[] = "{$i->getSlot()}: fase {$ph} não existe na oferta."; }
            }
            if ($i->getProduct() && $o->getPriceList()) {
                $temPreco = false;
                foreach ($o->getPriceList()->getItems() as $pli) {
                    $temPreco = $temPreco || $pli->getProduct()->getId() === $i->getProduct()->getId();
                }
                if (!$temPreco) { $p[] = "{$i->getProduct()->getName()} sem preço na lista {$o->getPriceList()->getName()}."; }
            }
        }
        return $p;
    }

    public function activate(Offer $o): void
    {
        if ($o->getStatus() !== Offer::STATUS_RASCUNHO) {
            throw new \DomainException('Só um rascunho pode ser ativado.');
        }
        $problems = $this->problemsToActivate($o);
        if ($problems) {
            throw new \DomainException(implode(' ', $problems));
        }
        $o->setStatus(Offer::STATUS_ATIVA);
        $this->em->flush();
    }

    public function deactivate(Offer $o): void
    {
        $o->setStatus(Offer::STATUS_INATIVA);
        $this->em->flush();
    }

    public function copy(Offer $o): Offer
    {
        $data = $this->serialize($o);
        $data['name'] = $o->getName() . ' (cópia)';
        $data['items'] = array_map(static function ($i) {
            $i['catalystFactorsPct'] = (array) $i['catalystFactorsPct'];
            $i['phaseTotalFactorsPct'] = (array) $i['phaseTotalFactorsPct'];
            return $i;
        }, $data['items']);
        return $this->saveDraft($o->getCompany(), $data);
    }
}
