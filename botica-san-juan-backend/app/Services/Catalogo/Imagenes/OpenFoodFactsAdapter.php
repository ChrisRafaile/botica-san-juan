<?php

namespace App\Services\Catalogo\Imagenes;

final class OpenFoodFactsAdapter extends AdaptadorOpenFacts
{
    public function nombre(): string
    {
        return 'open_food_facts';
    }

    protected function urlBase(): string
    {
        return 'https://world.openfoodfacts.org';
    }
}
