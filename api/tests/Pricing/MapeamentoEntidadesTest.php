<?php

namespace App\Tests\Pricing;

use App\Entity\ClientProductMatrixEntry;
use App\Entity\Company;
use App\Entity\Offer;
use App\Entity\OfferItem;
use App\Entity\PriceList;
use App\Entity\PriceListItem;
use App\Entity\Product;
use App\Pricing\Engine\OfferEngine;
use PHPUnit\Framework\TestCase;

/**
 * A ida e volta ENTIDADES → motor não pode perder nada: carregamos a oferta da planilha nas
 * entidades (como o app:zeus:seed-demo faz), geramos a entrada do motor pelos toEngine() e o
 * resultado tem que ser o mesmo da planilha — agora com ids de banco no lugar dos nomes.
 */
final class MapeamentoEntidadesTest extends TestCase
{
    public function testOfertaCarregadaNasEntidadesPrecificaIgualAPlanilha(): void
    {
        $fx = json_decode((string) file_get_contents(__DIR__ . '/fixtures/odin-planilha.json'), true)[2]; // catalisadores
        $in = $fx['input'];
        $company = (new Company())->setName('Teste')->setSlug('teste');
        $list = (new PriceList())->setCompany($company)->setName('L')->setSeason('X')->setBaseDate(new \DateTimeImmutable());

        $products = [];
        $seq = 1;
        foreach ($in['products'] as $p) {
            $prod = (new Product())->setCompany($company)->setCode($p['productId'])->setName($p['name'])->setUnit($p['unit'])
                ->setProductClass($p['productClass'])->setPackageMultiple((float) $p['packageMultiple']);
            self::setId($prod, $seq++);
            $products[$p['productId']] = $prod;
            $list->addItem((new PriceListItem())->setProduct($prod)->setListPrice((float) $p['listPrice'])->setFloorPrice((float) $p['floorPrice'])
                ->setOfferBaseDiscountPct((float) $p['offerBaseDiscountPct'])->setOfferMinDiscountPct((float) $p['offerMinDiscountPct'])
                ->setOfferMaxDiscountPct((float) $p['offerMaxDiscountPct']));
        }
        $offer = (new Offer())->setCompany($company)->setName('O')->setSeason('X')->setCulture('Soja')->setPhases($in['offer']['phases']);
        foreach ($in['offer']['items'] as $k => $it) {
            $item = (new OfferItem())->applyValues($it)->setSortOrder($k);
            if ($it['productId']) {
                $item->setProduct($products[$it['productId']]);
            }
            $offer->addItem($item);
        }
        $matrix = array_map(static fn ($m) => (new ClientProductMatrixEntry())->setSegment($m['segment'])->setProductClass($m['productClass'])->applyValues($m)->toEngine(), $in['matrix']);

        $r = OfferEngine::price([
            'offer' => $offer->toEngine(),
            'products' => array_map(static fn (PriceListItem $i) => $i->toEngine(), $list->getItems()->toArray()),
            'matrix' => $matrix,
            'context' => $in['context'],
            'items' => $in['items'],
        ]);

        self::assertEqualsWithDelta($fx['expected']['totalWithOffer'], $r['totalWithOffer'], 1e-3);
        self::assertEqualsWithDelta($fx['expected']['totalWithoutOffer'], $r['totalWithoutOffer'], 1e-3);
        $bySlot = array_column($r['items'], null, 'slot');
        foreach ($fx['expected']['items'] as $slot => $e) {
            if (isset($e['offerPrice'])) {
                self::assertEqualsWithDelta($e['offerPrice'], $bySlot[$slot]['offerPrice'], 1e-9, $slot);
                self::assertEqualsWithDelta($e['offerDiscountPct'], $bySlot[$slot]['offerDiscountPct'], 1e-9, $slot);
            }
        }
    }

    private static function setId(object $e, int $id): void
    {
        $r = new \ReflectionProperty($e, 'id');
        $r->setValue($e, $id);
    }
}
