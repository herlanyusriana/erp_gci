<?php

namespace Database\Seeders;

use App\Models\ConfigMaster;
use Illuminate\Database\Seeder;

class ConfigMasterSeeder extends Seeder
{
    public function run(): void
    {
        $config = [
            ['SYSTEM', 'company_name', 'PT.GEUM CHEON INDO', 'string'],
            ['SYSTEM', 'company_npwp', '02.006.378.0.415.000', 'string'],
            ['SYSTEM', 'company_address', "Jl. Raya Serang KM. 12 DS. Sukadamai\nTangerang", 'string'],
            ['SYSTEM', 'company_phone', '(021) 59400240, 59402454', 'string'],
            ['SYSTEM', 'company_fax', '59401224', 'string'],
            ['SYSTEM', 'director_name', 'HWANG MINHA', 'string'],
            ['SYSTEM', 'application_name', 'Geum Cheon ERP', 'string'],
            ['SYSTEM', 'timezone', 'Asia/Jakarta', 'string'],
            ['SYSTEM', 'date_format', 'DD/MM/YYYY', 'string'],
            ['SYSTEM', 'currency', 'IDR', 'string'],
            ['SYSTEM', 'decimal_precision', '3', 'integer'],
            ['SYSTEM', 'default_language', 'id', 'string'],
            ['PART', 'default_uom', 'PCS', 'string'],
        ];

        foreach ($config as [$group, $key, $value, $dataType]) {
            ConfigMaster::firstOrCreate(
                ['group' => $group, 'key' => $key],
                ['value' => (string) $value, 'data_type' => $dataType, 'is_active' => true],
            );
        }
    }
}
