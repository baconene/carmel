<?php

namespace Database\Seeders;

use App\Models\Tool;
use Illuminate\Database\Seeder;

class ToolSeeder extends Seeder
{
    public function run(): void
    {
        Tool::updateOrCreate(['slug' => 'ccs-generator'], [
            'name' => 'CCS Interval Read XML Generator',
            'description' => 'Generate realistic Oracle CCS interval read XML payloads for testing meter payload processing',
            'icon' => 'Zap',
            'route' => '/tools/ccs-generator',
            'category' => 'xml',
            'active' => true,
            'order' => 1,
        ]);

        Tool::updateOrCreate(['slug' => 'iws-tester'], [
            'name' => 'Carmel IWS API Tester',
            'description' => 'Configure CCS environments, run Inbound Web Service test cases with assertions, and export them to Postman',
            'icon' => 'Webhook',
            'route' => '/tools/iws-tester',
            'category' => 'api',
            'active' => true,
            'order' => 2,
        ]);
    }
}
