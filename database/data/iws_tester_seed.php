<?php

/*
|--------------------------------------------------------------------------
| Carmel IWS API Tester - starter configuration
|--------------------------------------------------------------------------
| Single source for IwsTesterSeeder and for the committed Postman files in
| postman/. No credentials live here.
|
| CM-MyAccounts and C1-CustomerActivityHistory are generated from their real
| OpenAPI documents (docs/iws/openapi/*.json, from CCS "View Specification"),
| then tightened with extra assertions and negative cases below.
*/

use App\Support\Iws\OpenApiImporter;

$spec = json_decode((string) file_get_contents(__DIR__.'/../../docs/iws/openapi/CM-MyAccounts.json'), true);
$imported = OpenApiImporter::import($spec);

// No real hosts in this public repo: set the base URLs in Settings > Environments.
$host = 'https://ccs-host.example.invalid/TENANT';

$noCrash = [
    ['type' => 'body_not_contains', 'expected' => 'NullPointerException'],
    ['type' => 'body_not_contains', 'expected' => 'ORA-'],
];

// extra checks on the generated happy-path cases, keyed by operationId
$extraAssertions = [
    'AccountsAndServices' => [
        ['type' => 'json_path_equals', 'target' => 'output.myAccount.accountId', 'expected' => '{{accountId}}'],
        ['type' => 'duration_max', 'expected' => '10000'],
    ],
    'HistoricalBills' => [
        ['type' => 'json_path_equals', 'target' => 'output.accountId', 'expected' => '{{accountId}}'],
    ],
    'HistoricalPayments' => [
        ['type' => 'json_path_equals', 'target' => 'output.accountId', 'expected' => '{{accountId}}'],
    ],
    'GetLinkedAccounts' => [
        ['type' => 'json_path_exists', 'target' => 'output.linkedList'],
    ],
    'VerifyAccount' => [
        ['type' => 'json_path_exists', 'target' => 'output.verified'],
    ],
    'VerifyAccountToLink' => [
        ['type' => 'json_path_exists', 'target' => 'output.verified'],
    ],
];

$cases = array_map(function (array $case) use ($extraAssertions) {
    $case['assertions'] = array_merge($case['assertions'], $extraAssertions[$case['operation_name']] ?? []);

    return $case;
}, $imported['test_cases']);

$negative = fn (string $name, string $operationId, string $uri, array $input, string $description) => [
    'name' => $name,
    'operation_name' => $operationId,
    'http_method' => 'POST',
    'operation_uri' => $uri,
    'content_type' => 'application/json',
    'body' => json_encode(['input' => $input ?: new stdClass], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
    'assertions' => array_merge([['type' => 'status', 'expected' => '200,400']], $noCrash),
    'is_mutating' => false,
    'description' => $description,
];

// ---- C1-CustomerActivityHistory (base product, GET /{accountId}) -----------
$activitySpec = json_decode((string) file_get_contents(__DIR__.'/../../docs/iws/openapi/C1-CustomerActivityHistory.json'), true);
$activity = OpenApiImporter::import($activitySpec);

$activityCases = array_map(function (array $case) use ($noCrash) {
    $case['assertions'] = array_merge($case['assertions'], [
        ['type' => 'json_path_equals', 'target' => 'accountId', 'expected' => '{{accountId}}'],
        ['type' => 'json_path_exists', 'target' => 'interactionTypes'],
        ['type' => 'duration_max', 'expected' => '15000'],
    ], $noCrash);

    return $case;
}, $activity['test_cases']);

$getActivity = $activity['test_cases'][0];
$activityCases[] = array_merge($getActivity, [
    'name' => '02 Get Customer Activity History - bills and payments, first 20',
    'query_params' => $getActivity['query_params'] + ['interactionCategories' => '{{interactionCategories}}', 'limit' => '20', 'offset' => '0'],
    'assertions' => array_merge($activityCases[0]['assertions'], [
        ['type' => 'json_path_exists', 'target' => 'hasMore'],
    ]),
    'description' => "Paging and category filter. interactionCategories uses C1_ACT_CAT_FLG values (comma separated); set it per environment.\n".$getActivity['description'],
]);
$activityCases[] = array_merge($getActivity, [
    'name' => '03 Get Customer Activity History - unknown account (negative)',
    'path_params' => ['accountId' => '{{invalidAccountId}}'],
    'assertions' => array_merge([['type' => 'status', 'expected' => '200,400,404']], $noCrash),
    'description' => 'Expect a 400/404 problem document or an empty interactions list, never a stack trace or ORA- error.',
]);
$activityCases[] = array_merge($getActivity, [
    'name' => '04 Get Customer Activity History - missing toDateTime (negative)',
    'query_params' => ['fromDateTime' => '{{fromDateTime}}'],
    'assertions' => array_merge([['type' => 'status', 'expected' => '400']], $noCrash),
    'description' => 'toDateTime is required by the spec. Expect a 400 problem document.',
]);

$n = count($cases);
$cases[] = $negative(sprintf('%02d AccountsAndServices - unknown account (negative)', ++$n), 'AccountsAndServices', '/accountsAndServices',
    ['accountId' => '{{invalidAccountId}}'],
    'Expect a 400 problem document or errorInformation.isInError = true, never a stack trace or ORA- error.');
$cases[] = $negative(sprintf('%02d AccountsAndServices - missing accountId (negative)', ++$n), 'AccountsAndServices', '/accountsAndServices',
    [],
    'Empty input. Expect a validation message from the service script.');
$cases[] = $negative(sprintf('%02d Get Linked Accounts - unknown account (negative)', ++$n), 'GetLinkedAccounts', '/getLinkedAccounts',
    ['accountId' => '{{invalidAccountId}}'],
    'Expect an empty linkedList or input.errorMessage, not a crash.');
$cases[] = $negative(sprintf('%02d Historical Bills - end date before start date (negative)', ++$n), 'HistoricalBills', '/bills',
    ['accountId' => '{{accountId}}', 'startDt' => '{{endDt}}', 'endDt' => '{{startDt}}'],
    'Dates swapped. Expect an empty billData or a message in output.message.');
$cases[] = $negative(sprintf('%02d Verify Account - wrong last four (negative)', ++$n), 'VerifyAccount', '/verifyAccount',
    ['accountId' => '{{accountId}}', 'email' => '{{email}}', 'idType' => '{{idType}}', 'lastFourId' => '0000', 'zipCode' => '{{zipCode}}', 'serviceAddress' => '{{serviceAddress}}'],
    'Expect output.verified to be negative. Once you have seen the real value (e.g. "false" / "N"), add a JSON path equals assertion for it.');

$variables = array_fill_keys(array_merge($imported['variables'], $activity['variables']), '');
$variables['startDt'] = '2026-01-01';
$variables['endDt'] = '2026-12-31';
$variables['invalidAccountId'] = '0000000000';
// Carmel, IN is US Eastern; CCS expects ISO 8601 date-times with an offset
$variables['fromDateTime'] = '2026-01-01T00:00:00-05:00';
$variables['toDateTime'] = '2026-12-31T23:59:59-05:00';
$variables['interactionCategories'] = '';

return [
    'environments' => [
        [
            'name' => 'CARMEL-TEST',
            'base_url' => $host.'/CHANGE-ME/ccs',
            'is_default' => true,
            'is_production' => false,
            'notes' => 'Non-production CCS. Replace CHANGE-ME with the environment domain (the CCS URL is https://{host}/{tenant}/{domain}/ccs), '
                .'add an OUAF user with access to CM-MyAccounts, and test data for the variables.',
        ],
        [
            'name' => 'CARMEL-PROD',
            'base_url' => $host.'/CHANGE-ME/ccs',
            'is_default' => false,
            'is_production' => true,
            'notes' => 'PRODUCTION. Set the real base URL here (https://{host}/{tenant}/{domain}/ccs). Requests flagged "writes data" need explicit confirmation here and are skipped by Run all.',
        ],
    ],

    'environment_defaults' => [
        'username' => null,
        'verify_ssl' => true,
        'timeout_seconds' => 60,
        'variables' => $variables,
        'default_headers' => [],
    ],

    'services' => [
        $imported['service'] + [
            'notes' => "Generated from docs/iws/openapi/CM-MyAccounts.json (CCS View Specification).\n"
                ."Internal schemas: CM-SCMLkdAcc, CMLinkedAcct, CMGetAcctBls, CMGetAccPays, CMVerActLink, CMPRUPEMAIL, CMUpdMailSvc, CMVerifyAct, CMUpdSvc.\n"
                .'Re-import the spec from the Tester (Import OpenAPI) after the IWS changes; edited test cases are kept.',
            'test_cases' => $cases,
        ],
        $activity['service'] + [
            'notes' => "Generated from docs/iws/openapi/C1-CustomerActivityHistory.json (CCS View Specification).\n"
                ."Base product API (no input/output groups). Internal schema: C1-GtCuAcHi.\n"
                .'Optional query parameters: interactionCategories (C1_ACT_CAT_FLG values, comma separated), limit, offset.',
            'test_cases' => $activityCases,
        ],
    ],
];
