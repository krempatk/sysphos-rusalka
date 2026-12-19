<?php

declare(strict_types=1);

namespace App\Presentation\Traits;

trait MapTrait
{
    protected function getWmsLayersConfig(): array
    {
        return [
            'cuzk_orthophoto' => [
                'name' => 'Ortofoto ČÚZK',
                'url' => 'https://ags.cuzk.gov.cz/arcgis1/rest/services/ORTOFOTO_WM/MapServer/tile/{z}/{y}/{x}',
                'format' => 'image/jpeg',
                'transparent' => false,
                'attribution' => 'ČÚZK',
                'tileSize' => 256,
                'minzoom' => 0,
                'maxzoom' => 20,
            ],
            'cuzk_cadastral' => [
                'name' => 'Katastrální mapa ČÚZK',
                'url' => 'https://services.cuzk.cz/wms/local-km-wms.asp',
                'layers' => 'KN',
                'format' => 'image/png',
                'transparent' => true,
                'attribution' => 'ČÚZK',
                'tileSize' => 512,
                'minzoom' => 11,
                'maxzoom' => 20,
            ],
        ];
    }
}
