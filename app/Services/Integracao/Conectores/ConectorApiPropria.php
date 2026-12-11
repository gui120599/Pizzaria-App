<?php

namespace App\Services\Integracao\Conectores;

/**
 * Conector da API própria (/api/parceiros/v1). O contrato da API própria
 * (docs/planos/integracao-apps-delivery-fase1.md §3) usa as mesmas chaves do
 * formato neutro, então o catálogo passa sem conversão.
 */
class ConectorApiPropria implements ConectorCanal
{
    public function catalogo(array $catalogoNeutro): array
    {
        return $catalogoNeutro;
    }
}
