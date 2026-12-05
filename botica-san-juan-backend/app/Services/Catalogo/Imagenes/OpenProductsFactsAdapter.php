<?php

namespace App\Services\Catalogo\Imagenes;

final class OpenProductsFactsAdapter extends AdaptadorOpenFacts
{
    public function nombre(): string
    {
        return 'open_products_facts';
    }

    protected function urlBase(): string
    {
        return 'https://world.openproductsfacts.org';
    }
}
