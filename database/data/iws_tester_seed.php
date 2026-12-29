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

// ---- CM-MyAccounts: AccountContactDetails, RetrieveCCSAccountId, SecondaryUser ----
// Changed 12/2026 (CmLkdAccConD v2, CM_LegAccLk with HTH-CustomMessages, Cm-SecPerson v2).
// Account and person values are {{variables}}: set them per environment (see the
// acctContactDetails test plan for the query that finds TEST accounts).
$post = fn (string $name, string $operationId, string $uri, array $input, array $assertions, string $description, bool $mutating = false) => [
    'name' => $name,
    'operation_name' => $operationId,
    'http_method' => 'POST',
    'operation_uri' => $uri,
    'content_type' => 'application/json',
    'body' => json_encode(['input' => $input ?: new stdClass], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
    'assertions' => $assertions,
    'is_mutating' => $mutating,
    'description' => $description,
];
$ok200 = array_merge([
    ['type' => 'status', 'expected' => '200'],
    ['type' => 'body_not_contains', 'expected' => 'problemType'],
], $noCrash);
$noError = [['type' => 'json_path_equals', 'target' => 'output.errorInformation.isInError', 'expected' => 'false']];
$inError = fn (string $text) => [
    ['type' => 'json_path_equals', 'target' => 'output.errorInformation.isInError', 'expected' => 'true'],
    ['type' => 'body_contains', 'expected' => $text],
];
$has = fn (string ...$paths) => array_map(fn ($p) => ['type' => 'json_path_exists', 'target' => 'output.'.$p], $paths);
$person = [['type' => 'json_path_exists', 'target' => 'output.personId'], ['type' => 'json_path_exists', 'target' => 'output.personName']];

$acd = fn (string $name, string $var, array $extra, string $description) => $post(
    $name, 'AccountContactDetails', '/acctContactDetails', ['accountId' => '{{'.$var.'}}'],
    array_merge($ok200, $noError, $person, $extra, [['type' => 'duration_max', 'expected' => '5000']]), $description);

$recent = [
    $acd('ACD-01 Contact details - primary cell phone and email', 'acdAcctCellEmail', $has('mobileNumber', 'email'),
        'T01. Main customer has a primary CELLPHONE and PRIMARYEMAIL, no home or work phone. mobileNumber and email are filled; alternateNumber is blank.'),
    $acd('ACD-02 Contact details - primary home phone and email', 'acdAcctHomeEmail', $has('alternateNumber', 'email'),
        'T02. Main customer has a primary HOMEPHONE and PRIMARYEMAIL. alternateNumber (HOMEPHONE, list row 10) and email are filled; mobileNumber is blank.'),
    $acd('ACD-03 Contact details - work phone when there is no home phone', 'acdAcctWorkPhone', $has('alternateNumber', 'email'),
        'T03. No HOMEPHONE: alternateNumber is the primary WORKPHONE (list row 20).'),
    $acd('ACD-04 Contact details - non-primary cell phone not used', 'acdAcctCellNonPrimary', $has('alternateNumber', 'email'),
        'T04. The CELLPHONE row is not primary, so mobileNumber stays blank; alternateNumber is the primary HOMEPHONE.'),
    $acd('ACD-05 Contact details - primary work phone picked from several', 'acdAcctSeveralWork', $has('alternateNumber'),
        'T05. One primary and two other WORKPHONE rows: alternateNumber must be the primary one. mobileNumber and email are blank.'),
    $acd('ACD-06 Contact details - inactive cell phone not used', 'acdAcctCellInactive', $has('alternateNumber', 'email'),
        'T06. The only CELLPHONE row is inactive: mobileNumber is blank.'),
    $acd('ACD-07 Contact details - secondary email not in the email list', 'acdAcctSecondaryEmail', $has('alternateNumber'),
        'T07. Only a SECONDARYEMAIL: email is blank with the bundled lists. With SECONDARYEMAIL added as email row 20 (test T13), email is filled.'),
    $acd('ACD-08 Contact details - only the main customer is read', 'acdAcctOtherPersonCell', $has('alternateNumber'),
        'T08. Another person on the account has a primary CELLPHONE; the main customer has none: mobileNumber is blank.'),
    $acd('ACD-09 Contact details - no contact rows', 'acdAcctNoContacts', [],
        'T09. No contact rows: success with personId and personName, all three values blank.'),
    $post('ACD-10 Contact details - blank accountId (negative)', 'AccountContactDetails', '/acctContactDetails', ['accountId' => ''],
        array_merge($ok200, $inError('Account ID is missing.')), 'T10. ACCOUNT_ID_MISSING, 3/21301, from step 10.'),
    $post('ACD-11 Contact details - account not on file (negative)', 'AccountContactDetails', '/acctContactDetails', ['accountId' => '{{invalidAccountId}}'],
        array_merge($ok200, $inError('No Main Person')), 'T11. NO_MAIN_PERSON, 90100/1007, from step 20; the message names the account ID.'),

    $post('LAL-01 Retrieve CCS account - person legacy account and last name', 'RetrieveCCSAccountId', '/retrieveCCSAccountId',
        ['legacyAccountId' => '{{legacyAccountId}}', 'lastNameBusinessName' => '{{legacyLastName}}'],
        array_merge($ok200, [['type' => 'json_path_equals', 'target' => 'output.ccsAccountId', 'expected' => '{{legacyCcsAccountId}}']]),
        'CM_LegAccLk. CMLEGACY account characteristic and the main customer\'s last name (person): returns the CCS account ID.'),
    $post('LAL-02 Retrieve CCS account - business legacy account and name', 'RetrieveCCSAccountId', '/retrieveCCSAccountId',
        ['legacyAccountId' => '{{legacyBusAccountId}}', 'lastNameBusinessName' => '{{legacyBusinessName}}'],
        array_merge($ok200, [['type' => 'json_path_equals', 'target' => 'output.ccsAccountId', 'expected' => '{{legacyBusCcsAccountId}}']]),
        'CM_LegAccLk. Business main customer: the whole business name must match (case does not matter).'),
    $post('LAL-03 Retrieve CCS account - name does not match (negative)', 'RetrieveCCSAccountId', '/retrieveCCSAccountId',
        ['legacyAccountId' => '{{legacyAccountId}}', 'lastNameBusinessName' => 'NOMATCH-ZZZ'],
        array_merge([['type' => 'status', 'expected' => '4xx,5xx'], ['type' => 'body_contains', 'expected' => 'Legacy Account ID not found.']], $noCrash),
        'LEGACY_ACCOUNT_NOT_FOUND from HTH-CustomMessages (90100/101), raised with F1-RethrowError: an error response, not 200.'),
    $post('LAL-04 Retrieve CCS account - unknown legacy account (negative)', 'RetrieveCCSAccountId', '/retrieveCCSAccountId',
        ['legacyAccountId' => '{{invalidAccountId}}', 'lastNameBusinessName' => '{{legacyLastName}}'],
        array_merge([['type' => 'status', 'expected' => '4xx,5xx'], ['type' => 'body_contains', 'expected' => 'Legacy Account ID not found.']], $noCrash),
        'No account has this CMLEGACY value: 90100/101.'),
    $post('LAL-05 Retrieve CCS account - blank input (negative)', 'RetrieveCCSAccountId', '/retrieveCCSAccountId',
        ['legacyAccountId' => '', 'lastNameBusinessName' => ''],
        array_merge([['type' => 'status', 'expected' => '4xx,5xx'], ['type' => 'body_contains', 'expected' => 'Legacy Account ID not found.']], $noCrash),
        'Blank legacy account and name find no account: 90100/101.'),

    $post('SEC-01 Secondary person - invalid action (negative)', 'SecondaryUser', '/secondaryPerson',
        ['action' => 'FOO', 'accountId' => '{{secAccountId}}'],
        array_merge($ok200, $inError('Action FOO is not valid')), 'Cm-SecPerson step 10, INVALID_ACTION 90100/904. Nothing is written.'),
    $post('SEC-02 Secondary person - blank action (negative)', 'SecondaryUser', '/secondaryPerson',
        ['action' => '', 'accountId' => '{{secAccountId}}'],
        array_merge($ok200, $inError('is not valid. Use ADD, ACCEPTED, REJECTED, EXPIRED or DEACTIVATE.')), 'A blank action is rejected (v1 ran ADD). Nothing is written.'),
    $post('SEC-03 Secondary person - ADD without accountId (negative)', 'SecondaryUser', '/secondaryPerson',
        ['action' => 'ADD', 'accountId' => '', 'personData' => ['firstName' => '{{secFirstName}}', 'lastName' => '{{secLastName}}', 'email' => '{{secEmail}}']],
        array_merge($ok200, $inError('accountId is required')), 'REQUIRED_INPUT_MISSING 11102/10423. Nothing is written.'),
    $post('SEC-04 Secondary person - ADD without email (negative)', 'SecondaryUser', '/secondaryPerson',
        ['action' => 'ADD', 'accountId' => '{{secAccountId}}', 'personData' => ['firstName' => '{{secFirstName}}', 'lastName' => '{{secLastName}}', 'email' => '']],
        array_merge($ok200, $inError('personData/email is required')), 'REQUIRED_INPUT_MISSING for personData/email. Nothing is written.'),
    $post('SEC-05 Secondary person - ACCEPTED without personId (negative)', 'SecondaryUser', '/secondaryPerson',
        ['action' => 'ACCEPTED', 'accountId' => '{{secAccountId}}', 'personId' => ''],
        array_merge($ok200, $inError('personId is required')), 'Every action other than ADD needs personId. Nothing is written.'),
    $post('SEC-06 Secondary person - selected account not linked (negative)', 'SecondaryUser', '/secondaryPerson',
        ['action' => 'ADD', 'accountId' => '{{secAccountId}}', 'personData' => ['firstName' => '{{secFirstName}}', 'lastName' => '{{secLastName}}', 'email' => '{{secEmail}}'], 'selectedlinkedAccts' => [['acctId' => '{{secNotLinkedAcctId}}']]],
        array_merge($ok200, $inError('is not linked to account')), 'ACCOUNT_NOT_LINKED 90100/906: every selected account must carry CMACPMNG = accountId. Nothing is written.'),
    $post('SEC-07 Secondary person - ACCEPTED with no invitation (negative)', 'SecondaryUser', '/secondaryPerson',
        ['action' => 'ACCEPTED', 'accountId' => '{{secAccountId}}', 'personId' => '{{invalidAccountId}}'],
        array_merge($ok200, $inError('No Activation Request Invite found.')), 'INVITE_NOT_FOUND 90100/902: the person holds no slot on the account. Nothing is written.'),
    $post('SEC-08 Secondary person - ADD invites a new person [writes]', 'SecondaryUser', '/secondaryPerson',
        ['action' => 'ADD', 'accountId' => '{{secAccountId}}', 'personData' => ['firstName' => '{{secFirstName}}', 'lastName' => '{{secLastName}}', 'phoneNumber' => '{{secPhone}}', 'email' => '{{secEmail}}'], 'selectedlinkedAccts' => [['acctId' => '{{secLinkedAcctId}}']]],
        array_merge($ok200, $noError, [['type' => 'json_path_exists', 'target' => 'output.personId']]),
        "Writes: person (or the existing one with this email), account-person link, slot characteristics on the account and the selected linked account.\nCopy output.personId into the secPersonId variable for SEC-09 to SEC-12.", true),
    $post('SEC-09 Secondary person - ADD the same person again (negative) [writes]', 'SecondaryUser', '/secondaryPerson',
        ['action' => 'ADD', 'accountId' => '{{secAccountId}}', 'personData' => ['firstName' => '{{secFirstName}}', 'lastName' => '{{secLastName}}', 'phoneNumber' => '{{secPhone}}', 'email' => '{{secEmail}}']],
        array_merge($ok200, $inError('already has a pending or active portal invitation')), 'SECONDARY_ALREADY_INVITED 90100/907 after SEC-08. Run SEC-08 first.', true),
    $post('SEC-10 Secondary person - ACCEPTED [writes]', 'SecondaryUser', '/secondaryPerson',
        ['action' => 'ACCEPTED', 'accountId' => '{{secAccountId}}', 'personId' => '{{secPersonId}}'],
        array_merge($ok200, $noError), 'The invitation from SEC-08 becomes ACCEPTED with today as the activation date.', true),
    $post('SEC-11 Secondary person - ACCEPTED twice (negative) [writes]', 'SecondaryUser', '/secondaryPerson',
        ['action' => 'ACCEPTED', 'accountId' => '{{secAccountId}}', 'personId' => '{{secPersonId}}'],
        array_merge($ok200, $inError('cannot be changed to ACCEPTED')), 'INVITE_STATE_INVALID 90100/905 after SEC-10.', true),
    $post('SEC-12 Secondary person - DEACTIVATE [writes]', 'SecondaryUser', '/secondaryPerson',
        ['action' => 'DEACTIVATE', 'accountId' => '{{secAccountId}}', 'personId' => '{{secPersonId}}'],
        array_merge($ok200, $noError), 'Ends the accepted invitation from SEC-10 and frees the slot. Run last.', true),
];
$cases = array_merge($cases, $recent);

$variables = array_fill_keys(array_merge($imported['variables'], $activity['variables']), '');
$variables['startDt'] = '2026-01-01';
$variables['endDt'] = '2026-12-31';
$variables['invalidAccountId'] = '0000000000';
// Carmel, IN is US Eastern; CCS expects ISO 8601 date-times with an offset
$variables['fromDateTime'] = '2026-01-01T00:00:00-05:00';
$variables['toDateTime'] = '2026-12-31T23:59:59-05:00';
$variables['interactionCategories'] = '';
// CM-MyAccounts AccountContactDetails, RetrieveCCSAccountId and SecondaryUser
foreach (['acdAcctCellEmail', 'acdAcctHomeEmail', 'acdAcctWorkPhone', 'acdAcctCellNonPrimary', 'acdAcctSeveralWork', 'acdAcctCellInactive', 'acdAcctSecondaryEmail', 'acdAcctOtherPersonCell', 'acdAcctNoContacts', 'legacyAccountId', 'legacyLastName', 'legacyCcsAccountId', 'legacyBusAccountId', 'legacyBusinessName', 'legacyBusCcsAccountId', 'secAccountId', 'secLinkedAcctId', 'secNotLinkedAcctId', 'secPersonId', 'secFirstName', 'secLastName', 'secPhone', 'secEmail'] as $name) {
    $variables[$name] ??= '';
}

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
                .'ACD-, LAL- and SEC- cases cover AccountContactDetails, RetrieveCCSAccountId and SecondaryUser (12/2026); SEC-08 to SEC-12 write data.\n'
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
