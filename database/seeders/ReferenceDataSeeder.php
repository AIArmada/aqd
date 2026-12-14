<?php

declare(strict_types=1);

namespace Database\Seeders;

use AIArmada\Addressing\Contracts\CountryDatasetSeeder;
use AIArmada\Addressing\Contracts\CountryLinkSeeder;
use Illuminate\Database\Seeder;

final class ReferenceDataSeeder extends Seeder
{
    public function run(CountryDatasetSeeder $countries, CountryLinkSeeder $links): void
    {
        $countries->execute();
        $links->execute();
    }
}
