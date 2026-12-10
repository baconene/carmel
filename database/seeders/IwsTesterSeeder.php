<?php

namespace Database\Seeders;

use App\Models\IwsEnvironment;
use App\Models\IwsService;
use App\Models\IwsTestCase;
use Illuminate\Database\Seeder;

/**
 * Starter configuration for the Carmel IWS API Tester (CM-MyAccounts).
 * Data lives in database/data/iws_tester_seed.php. Idempotent: existing
 * rows are left alone so edits made in the tool survive a re-seed.
 */
class IwsTesterSeeder extends Seeder
{
    public function run(): void
    {
        /** @var array{environments: list<array<string, mixed>>, environment_defaults: array<string, mixed>, services: list<array<string, mixed>>} $seed */
        $seed = require database_path('data/iws_tester_seed.php');

        foreach ($seed['environments'] as $env) {
            IwsEnvironment::firstOrCreate(
                ['name' => $env['name']],
                $env + $seed['environment_defaults'],
            );
        }

        foreach ($seed['services'] as $serviceData) {
            $cases = $serviceData['test_cases'];
            unset($serviceData['test_cases']);

            $service = IwsService::firstOrCreate(['in_svc_name' => $serviceData['in_svc_name']], $serviceData);

            foreach ($cases as $i => $case) {
                IwsTestCase::firstOrCreate(
                    ['iws_service_id' => $service->id, 'name' => $case['name']],
                    $case + ['order' => $i + 1],
                );
            }
        }
    }
}
