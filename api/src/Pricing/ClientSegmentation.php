<?php

namespace App\Pricing;

use App\Entity\Client;
use App\Pricing\Config\CompanySettings;
use App\Pricing\Engine\Segmentation;

/**
 * Segmento automático do cliente conforme a base da empresa (CompanySettings::segmentationBasis()):
 *  - AREA   (Odin):   Σ área plantada da cultura na safra × peso da cultura;
 *  - VOLUME (Futura): volume dos últimos 12 meses (Client::volume12m, em galões).
 * Segmento informado à mão (key account etc.) não é sobrescrito.
 */
final class ClientSegmentation
{
    /** Índice do cliente; nulo = sem base para segmentar (o cliente fica como está). */
    public static function index(Client $client, CompanySettings $cfg, string $season = ''): ?float
    {
        if ($cfg->segmentationBasis() === CompanySettings::SEGMENTACAO_VOLUME) {
            return $client->getVolume12m() === null ? null : Segmentation::volumeIndex($client->getVolume12m());
        }
        $areas = $client->areaByCulture($season);
        return $areas ? Segmentation::index($areas, $cfg->cultureWeights()) : null;
    }

    /** Aplica o segmento automático. Devolve o segmento resultante (ou o atual, se manual/sem base). */
    public static function apply(Client $client, CompanySettings $cfg, string $season = ''): ?string
    {
        if ($client->getSegment() && $client->getSegmentSource() === Client::SEGMENT_SOURCE_MANUAL) {
            return $client->getSegment();
        }
        $idx = self::index($client, $cfg, $season);
        $bands = $cfg->segmentBands();
        if ($idx === null || !$bands) {
            return $client->getSegment();
        }
        $client->setSegment(Segmentation::segmentFor($idx, $bands), Client::SEGMENT_SOURCE_CRM);
        return $client->getSegment();
    }
}
