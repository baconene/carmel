<?php

namespace App\Console\Commands;

use App\Models\IwsEnvironment;
use App\Models\IwsService;
use App\Support\Iws\PostmanExporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * php artisan iws:export-postman              # from the database (what you edited in the tool)
 * php artisan iws:export-postman --from-seed  # from database/data/iws_tester_seed.php
 */
class ExportIwsPostmanCommand extends Command
{
    protected $signature = 'iws:export-postman
        {--path=postman : Output folder, relative to the project root}
        {--from-seed : Build from the seed file instead of the database}';

    protected $description = 'Write the Carmel IWS test set as a Postman v2.1 collection plus one environment file per CCS environment';

    public function handle(): int
    {
        $dir = base_path((string) $this->option('path'));
        File::ensureDirectoryExists($dir);

        if ($this->option('from-seed')) {
            $seed = require database_path('data/iws_tester_seed.php');
            $files = PostmanExporter::filesFromSeed($seed);
        } else {
            $services = IwsService::with('testCases')->orderBy('in_svc_name')->get()->map(fn (IwsService $s) => [
                'in_svc_name' => $s->in_svc_name,
                'description' => $s->description,
                'path' => $s->computedPath(),
                'test_cases' => $s->testCases->map->toArray()->all(),
            ])->all();

            $files = ['Carmel-IWS.postman_collection.json' => PostmanExporter::collection($services)];
            foreach (IwsEnvironment::orderBy('name')->get() as $env) {
                $files[Str::slug($env->name).'.postman_environment.json'] = PostmanExporter::environment(
                    $env->only(['name', 'base_url', 'username', 'variables', 'is_production']),
                );
            }
        }

        foreach ($files as $name => $payload) {
            File::put($dir.'/'.$name, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
            $this->line("  wrote {$this->option('path')}/{$name}");
        }

        $this->info('Postman export complete. Passwords are never exported; set {{password}} in Postman.');

        return self::SUCCESS;
    }
}
