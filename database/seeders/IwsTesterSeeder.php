<?php

namespace Database\Seeders;

use App\Models\Environment;
use App\Models\IwsService;
use App\Models\IwsTestCase;
use Illuminate\Database\Seeder;

/**
 * Starter configuration for the Carmel IWS API Tester (CM-MyAccounts,
 * C1-CustomerActivityHistory).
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
            Environment::firstOrCreate(
                ['name' => $env['name']],
                $env + $seed['environment_defaults'],
            );
        }

        // variables added by newer services: give every environment the missing
        // names (with the seed's default value); values already set are kept
        $defaults = (array) ($seed['environment_defaults']['variables'] ?? []);
        foreach (Environment::all() as $env) {
            $vars = $env->variables ?? [];
            $missing = array_diff_key($defaults, $vars);
            if ($missing !== []) {
                $env->update(['variables' => $vars + $missing]);
            }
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
