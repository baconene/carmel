<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Carmel IWS API Tester.
 *
 * iws_environments  - target CCS environments (base URL + OUAF basic-auth user)
 * iws_services      - Inbound Web Services (IN_SVC_NAME) and how their URL is built
 * iws_test_cases    - saved requests + assertions per service operation
 * iws_test_runs     - execution history (request/response snapshot + assertion results)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('iws_environments', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('base_url');
            $table->string('username')->nullable();
            $table->text('password')->nullable(); // encrypted cast
            $table->boolean('verify_ssl')->default(true);
            $table->unsignedInteger('timeout_seconds')->default(60);
            $table->json('variables')->nullable();
            $table->json('default_headers')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_default')->default(false);
            // production: test cases flagged is_mutating need explicit confirmation
            $table->boolean('is_production')->default(false);
            $table->timestamps();
        });

        Schema::create('iws_services', function (Blueprint $table) {
            $table->id();
            $table->string('in_svc_name')->unique();
            $table->string('description')->nullable();
            $table->string('web_service_class')->default('REST'); // REST | SOAP
            $table->string('url_style')->default('rest_v2'); // rest_v2 | rest_v1 | soap | custom
            $table->string('owner_uri')->nullable();
            $table->string('resource_category_uri')->nullable();
            $table->string('uri_component')->nullable();
            $table->string('custom_path')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('iws_test_cases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('iws_service_id')->constrained('iws_services')->cascadeOnDelete();
            $table->string('name');
            $table->string('operation_name')->nullable();
            $table->string('http_method', 10)->default('GET');
            $table->string('operation_uri')->nullable();
            $table->json('path_params')->nullable();
            $table->json('query_params')->nullable();
            $table->json('headers')->nullable();
            $table->string('content_type')->nullable();
            $table->longText('body')->nullable();
            $table->json('assertions')->nullable();
            $table->boolean('is_mutating')->default(false);
            $table->text('description')->nullable();
            $table->integer('order')->default(0);
            $table->timestamps();

            $table->unique(['iws_service_id', 'name']);
        });

        Schema::create('iws_test_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('iws_test_case_id')->nullable()->constrained('iws_test_cases')->nullOnDelete();
            $table->foreignId('iws_environment_id')->nullable()->constrained('iws_environments')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('http_method', 10);
            $table->text('url');
            $table->json('request_headers')->nullable();
            $table->longText('request_body')->nullable();
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->json('response_headers')->nullable();
            $table->longText('response_body')->nullable();
            $table->text('error')->nullable();
            $table->json('assertion_results')->nullable();
            $table->boolean('passed')->default(false)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iws_test_runs');
        Schema::dropIfExists('iws_test_cases');
        Schema::dropIfExists('iws_services');
        Schema::dropIfExists('iws_environments');
    }
};
