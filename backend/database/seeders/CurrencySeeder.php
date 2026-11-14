<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CurrencySeeder extends Seeder
{
    public function run(): void
    {
        DB::table('currencies')->upsert(
            [
                ['currency_code' => 'MYR', 'currency_name' => 'Malaysian Ringgit'],
                ['currency_code' => 'SGD', 'currency_name' => 'Singapore Dollar'],
                ['currency_code' => 'USD', 'currency_name' => 'United States Dollar'],
            ],
            ['currency_code'],
            ['currency_name'],
        );
    }
}