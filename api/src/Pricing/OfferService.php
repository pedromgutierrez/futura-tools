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
 *   e ≥ 1 item; todo item com produto e preço na lista; MS% coerentes (oferta ≤ objetivo ≤ máximo,
 *   gatilho < objetivo); grupos e combos apontando para itens/grupos que existem.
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
            'channels' => $o->getChannels(),
            'groups' => $o->getGroups(),
            'noExtraAutonomy' => $o->isNoExtraAutonomy(),
            'hidePrices' => $o->isHidePrices(),
            'roleAutonomyCapPct' => (object) $o->getRoleAutonomyCapPct(),
            'priceListId' => $o->getPriceList()?->getId(),
            'items' => array_map(static function (OfferItem $i) {
                $e = $i->toEngine();
                $e['productName'] = $i->getProduct()?->getName();
                $e['productClass'] = $i->getProduct()?->getProductClass();
                $e['unit'] = $i->getProduct()?->getUnit();
                return $e;
            }, $o->getItems()->toArray()),
        ];
    }

    /** Cria ou atualiza um RASCUNHO a partir do JSON da tela. */
    public function saveDraft(Company $company, array $p, ?Offer $offer = null): Offer
    {
        $isNew = $offer === null;
        $offer ??= (new Offer())->setCompany($company);
        if (!$offer->isEditable()) {
            throw new \DomainException('Oferta ativa não pode ser editada — copie para um novo rascunho.');
        }
        foreach (['name' => 'setName', 'season' => 'setSeason', 'culture' => 'setCulture', 'currency' => 'setCurrency', 'description' => 'setDescription'] as $k => $set) {
            if (array_key_exists($k, $p)) {
                $offer->$set(\in_array($k, ['season', 'culture'], true) ? (string) ($p[$k] ?? '') : $p[$k]);
            }
        }
        // Oferta nova: período = o da lista de preços vigente mais recente (ou o ano); sem cultura (tintas) = ''.
        // Sem isso a criação falhava no banco (safra/cultura obrigatórias).
        if ($isNew) {
            $cfg = $company->settings();
            if (!$offer->getSeason()) {
                $last = $this->em->getRepository(PriceList::class)->findOneBy(['company' => $company, 'valid' => true], ['id' => 'DESC']);
                $offer->setSeason($last?->getSeason() ?: (new \DateTimeImmutable())->format('Y'));
                if (!$offer->getPriceList() && $last) {
                    $offer->setPriceList($last);
                }
            }
            if ($offer->getCulture() === null) {
                $offer->setCulture(''); // agro: o time escolhe a cultura no rascunho; tintas: fica vazia
            }
            if (!$offer->getValidFrom()) {
                $offer->setValidFrom(new \DateTimeImmutable('today'));
            }
            if (!$offer->getValidTo()) {
                $offer->setValidTo(new \DateTimeImmutable('today +3 months'));
            }
            if (!$offer->getPaymentModalities()) {
                $offer->setPaymentModalities(['A_PRAZO', 'A_VISTA']);
            }
        }
        foreach (['validFrom' => 'setValidFrom', 'validTo' => 'setValidTo'] as $k => $set) {
            if (array_key_exists($k, $p)) {
                $offer->$set($p[$k] ? new \DateTimeImmutable($p[$k]) : null);
            }
        }
        if (isset($p['regionals'])) { $offer->setRegionals($p['regionals']); }
        if (isset($p['paymentModalities'])) { $offer->setPaymentModalities($p['paymentModalities']); }
        if (isset($p['channels'])) { $offer->setChannels($p['channels']); }
        if (isset($p['groups'])) { $offer->setGroups($p['groups']); }
        if (array_key_exists('noExtraAutonomy', $p)) { $offer->setNoExtraAutonomy((bool) $p['noExtraAutonomy']); }
        if (array_key_exists('hidePrices', $p)) { $offer->setHidePrices((bool) $p['hidePrices']); }
        if (isset($p['roleAutonomyCapPct'])) { $offer->setRoleAutonomyCapPct((array) $p['roleAutonomyCapPct']); }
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
            $this->em->flush(); // remove os itens antigos antes de recriar (unique offer+code)
            $codes = [];
            foreach (array_values($p['items']) as $k => $it) {
                $it['code'] = trim((string) ($it['code'] ?? '')) ?: 'I' . ($k + 1);
                if (isset($codes[$it['code']])) {
                    throw new \DomainException("Código de item repetido: {$it['code']}.");
                }
                $codes[$it['code']] = true;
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
        $cfg = $o->getCompany()->settings();
        if (!$o->getName() || !$o->getSeason() || ($cfg->requiresCulture() && !$o->getCulture())) {
            $p[] = $cfg->requiresCulture() ? 'Preencha nome, cultura e safra.' : 'Preencha nome e ' . mb_strtolower($cfg->periodLabel()) . '.';
        }
        if (!$o->getValidFrom() || !$o->getValidTo()) { $p[] = 'Informe o período de vigência.'; }
        if (!$o->getPriceList()) { $p[] = 'Selecione a lista de preços.'; }
        // Regional é do agro; sem cultura (tintas) a oferta vale para todas as regiões quando vazia.
        if ($cfg->requiresCulture() && !$o->getRegionals()) { $p[] = 'Selecione ao menos uma regional.'; }
        if (!$o->getPaymentModalities()) { $p[] = 'Selecione ao menos uma modalidade de pagamento.'; }
        if ($o->getItems()->isEmpty()) { $p[] = 'A oferta precisa de ao menos um item.'; }

        foreach ($o->getChannels() as $ch) {
            if (!\in_array($ch, $cfg->channelCodes(), true)) { $p[] = "Canal {$ch} não existe na configuração da empresa."; }
        }
        foreach (array_keys($o->getRoleAutonomyCapPct()) as $r) {
            if (!$cfg->hasRole((string) $r)) { $p[] = "Limite de autonomia para papel inexistente: {$r}."; }
        }

        $items = [];
        foreach ($o->getItems() as $i) {
            $items[$i->getCode()] = $i;
        }
        $groups = [];
        foreach ($o->getGroups() as $g) {
            if (isset($groups[$g['code']]) || isset($items[$g['code']])) { $p[] = "Código de grupo repetido ou igual a um item: {$g['code']}."; }
            $groups[$g['code']] = true;
            if (!$g['items']) { $p[] = "Grupo {$g['name']} sem itens."; }
            foreach ($g['items'] as $c) {
                if (!isset($items[$c])) { $p[] = "Grupo {$g['name']}: item {$c} não existe na oferta."; }
            }
        }
        $priced = [];
        foreach ($o->getPriceList()?->getItems() ?? [] as $pli) {
            $priced[$pli->getProduct()->getId()] = true;
        }
        foreach ($items as $code => $i) {
            $name = $i->getProduct()?->getName() ?? $code;
            if (!$i->getProduct()) {
                $p[] = "Item {$code}: selecione o produto.";
            } elseif ($o->getPriceList() && !isset($priced[$i->getProduct()->getId()])) {
                $p[] = "{$name} sem preço na lista {$o->getPriceList()->getName()}.";
            }
            if ($i->getDose() <= 0) { $p[] = "{$name}: informe a dose."; }
            if ($i->getMsObjectivePct() <= 0) { $p[] = "{$name}: informe o MS% objetivo."; }
            if ($i->getMsOfferPct() > $i->getMsObjectivePct()) { $p[] = "{$name}: MS% oferta acima do objetivo."; }
            if ($i->getMsObjectivePct() > $i->getMsMaxPct()) { $p[] = "{$name}: MS% objetivo acima do máximo."; }
            if ($i->getMsTriggerPct() >= $i->getMsObjectivePct() && $i->getMsObjectivePct() > 0) { $p[] = "{$name}: o gatilho precisa ficar abaixo do objetivo."; }
            foreach ($i->getCombos() as $c) {
                $ok = $c['type'] === OfferItem::COMBO_GRUPO ? isset($groups[$c['ref']]) : isset($items[$c['ref']]);
                if (!$ok) { $p[] = "{$name}: catalisador {$c['ref']} não existe na oferta."; }
                if ($c['discountPct'] < 0) { $p[] = "{$name}: desconto de combo negativo."; }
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
        $data['roleAutonomyCapPct'] = (array) $data['roleAutonomyCapPct'];
        return $this->saveDraft($o->getCompany(), $data);
    }
}
