<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        DB::table('roles')->upsert(
            [
                ['role_name' => 'Admin'],
                ['role_name' => 'Manager'],
                ['role_name' => 'Staff'],
                ['role_name' => 'Viewer'],
                ['role_name' => 'Customer'],
            ],
            ['role_name'],
            ['role_name'],
        );
    }
}