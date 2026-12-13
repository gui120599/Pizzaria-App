<?php

namespace App\Services\Integracao\Conectores;

/**
 * Tradução entre o formato neutro do ERP e o formato de API que o canal fala
 * com o app de delivery (canais_integracao.conector). Cada conector recebe as
 * estruturas montadas pelo ERP e devolve o que vai na resposta ao parceiro.
 */
interface ConectorCanal
{
    /**
     * Catálogo no formato do canal, a partir do catálogo neutro de
     * CatalogoDoCanal::montar().
     *
     * @param  array{categorias: list<array<string, mixed>>, produtos: list<array<string, mixed>>}  $catalogoNeutro
     * @return array<string, mixed>
     */
    public function catalogo(array $catalogoNeutro): array;
}
