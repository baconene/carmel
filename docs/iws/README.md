# Carmel IWS API Tester

Test and configuration set for the City of Carmel Utilities (ACAR) Oracle CCS **Inbound Web Services**.
It lives in the tools app at **`/tools/iws-tester`**, and the same test set is exported to Postman in `postman/`.

## What's in it

| Piece | Where |
|---|---|
| Tester page (request library, editor, response viewer, run history) | `resources/js/pages/IwsApiTester.vue`, `resources/js/components/iws/` |
| Server-side runner: the browser never talks to CCS and never sees the password | `app/Services/Iws/IwsTestRunner.php` |
| URL building, `{{variable}}` substitution, assertions, Postman export (plain PHP) | `app/Support/Iws/` |
| JSON endpoints | `app/Http/Controllers/IwsTesterController.php`, routes under `tools/iws-tester/api` in `routes/web.php` |
| Tables `iws_services`, `iws_test_cases`, `iws_test_runs` | `database/migrations/2026_12_10_010000_create_iws_tester_tables.php` |
| Global `environments` table + each user's current environment (`users.active_environment_id`) | `database/migrations/2026_12_12_000000_make_environments_global.php`, `app/Models/Environment.php` |
| Settings > Environments (connection settings, shared by the whole app) | `app/Http/Controllers/Settings/EnvironmentController.php`, `resources/js/pages/settings/Environments.vue` |
| CM-MyAccounts OpenAPI spec (from CCS *View Specification*) | `docs/iws/openapi/CM-MyAccounts.json` |
| C1-CustomerActivityHistory OpenAPI spec (base product, `GET /{accountId}` with date-range query parameters) | `docs/iws/openapi/C1-CustomerActivityHistory.json` |
| Starter set generated from that spec: 9 operations + 5 negative cases, CARMEL-TEST and CARMEL-PROD | `database/data/iws_tester_seed.php` → `IwsTesterSeeder` |
| OpenAPI → service + test cases importer (request bodies, path parameters, required query parameters) | `app/Support/Iws/OpenApiImporter.php` (also the *Import* button) |
| Postman collection + environments | `postman/` |
| SQL for the IWS definition and runtime log in `F1_IWS_*` | `docs/iws/CM-MyAccounts.sql` |

## Setup

```bash
php artisan migrate
php artisan db:seed --class=ToolSeeder
php artisan db:seed --class=IwsTesterSeeder   # idempotent; never overwrites edits made in the tool
```

Then open **IWS API Tester** in the sidebar.

Environments are a **global setting**, not part of the tester: every screen uses the environment shown in the
app header, and you switch it there. Any feature that calls CCS (the tester, and IWS-driven screens) should use
`Environment::current($user)`.

1. **Settings > Environments** (or *Manage environments* in the header switcher).
   - **CARMEL-TEST** and **CARMEL-PROD:** set the real base URL, `https://{host}/{tenant}/{domain}/ccs`. The repo is
     public, so real hosts are never committed: enter them in the app only. CARMEL-PROD is marked **Production**.
   - **Both:** add an OUAF user and password.
2. **Tester > Variables tab.** With an environment selected in the header, fill in its test data variables
   (`accountId`, `startDt`, `endDt`, `serviceAddress`, `email`, `idType`, `lastFourId`, `zipCode`, …). Variables
   stay per environment and are edited only here.
3. **Run all** (▶ next to CM-MyAccounts) on CARMEL-TEST. Look at the real responses, then tighten the
   assertions, for example the actual `output.verified` value for the negative Verify Account case.

## CM-MyAccounts operations

All operations are `POST {{baseUrl}}/rest/apis/cm/customers/accounts/<operation>` with a `{"input": {...}}` body.

| # | Operation | URI | Internal schema | Writes |
|---|---|---|---|---|
| 01 | AccountsAndServices | `/accountsAndServices` | CM-SCMLkdAcc | |
| 02 | GetLinkedAccounts | `/getLinkedAccounts` | CMLinkedAcct | |
| 03 | HistoricalBills | `/bills` | CMGetAcctBls | |
| 04 | HistoricalPayments | `/payments` | CMGetAccPays | |
| 05 | VerifyAccountToLink | `/verifyAccountToLink` | CMVerActLink | |
| 06 | UpdateEmailAddressAfterLinking | `/updateEmailAfterLink` | CMPRUPEMAIL | ✔ |
| 07 | UpdateMailingAddress | `/updateMailingAddress` | CMUpdMailSvc | ✔ |
| 08 | VerifyAccount | `/verifyAccount` | CMVerifyAct | |
| 09 | UpdateDetails | `/updateInfo` | CMUpdSvc | ✔ |

Cases 10–14 are negative tests: unknown or missing account, swapped bill dates, and a wrong last-four.
They pass on a 200 or 400 as long as the body has no `NullPointerException` or `ORA-`.

## Production guard

Environments marked **Production** and test cases marked **Writes data** work together:

- **Sending one write request to production** asks for confirmation first. The server enforces this too,
  using the saved flag, so unticking the box in the editor doesn't get around it.
- **Run all on production** skips write requests and lists them as skipped.
- **Postman:** write requests have a pre-request script that stops them when the environment has
  `isProduction=true`, unless you also set `allowProductionWrites=true`.

## Importing other IWS specs

In CCS, open the REST IWS, choose *View Specification*, and save the JSON. Then click **Import** in the
Tester. The import:

- Creates the service from `servers[0].url`.
- Adds one test case per operation, with a `{{variable}}` for every input field.
- Flags `Update*` / `Create*` / `Delete*` / `Link*` / … operations as *writes data*.
- Adds the new variable names, empty, to every environment.

Re-importing only adds operations that are missing, so edited test cases are kept.

## URL styles

| Style | URL |
|---|---|
| `rest_v2` (REST engine 2.0) | `{{baseUrl}}/rest/apis/{owner}/{resourceCategory}/{uriComponent}{operationUri}` |
| `rest_v1` (REST engine 1.0) | `{{baseUrl}}/rest/ouaf/api/iws/{IN_SVC_NAME}{operationUri}` |
| `soap` | `{{baseUrl}}/webservices/{IN_SVC_NAME}`. POST a SOAP envelope with `text/xml` |
| `custom` | `{{baseUrl}}/{anything}`, for example `/soap/api/iws/NAME` on Cloud |

`{{name}}` is replaced from the environment's variables in the URL, headers, body, and assertion values.
Fields inside arrays are named with their parent, e.g. `{{updates.object}}`.
`{name}` in an operation URI becomes a path parameter field. The URL preview under the request line
shows any variables that aren't set yet, and the request is blocked until they are.

## Assertions

| Type | Example |
|---|---|
| Status | `200`, `2xx`, `200,404` |
| Response time ≤ ms | `5000` |
| Body contains / does not contain | `faultstring`, `ORA-`, `{{accountId}}` |
| JSON path exists / equals | `output.myAccount.accountId` = `{{accountId}}` |
| JSON path is not | `errorInformation.isInError` is not `true`. Passes when the field is missing |
| Header exists | `Content-Type` |
| XML element (= value) | `accountId`. Namespaces are ignored, so SOAP responses work |

A request with no assertions passes on any 2xx. Use **Run all** (▶ next to a service) to run every
saved case against the selected environment. Results and full request/response snapshots are kept in
**Run history**. The Authorization header is masked, and bodies are capped at 1 MB.

## Postman

- **In the app:** the *Postman collection* and *Postman env* buttons download what's currently in the database.
- **From the command line:** `php artisan iws:export-postman` writes `postman/` from the database.
  `--from-seed` writes it from the seed file instead, which is how the committed files were generated.

The collection uses basic auth with `{{username}}` / `{{password}}` at the collection level. Each
environment file supplies `baseUrl`, `username`, and the test variables. **Passwords are never
exported**, so set `password` in Postman's environment (it's typed as secret). Assertions are
converted to `pm.test(...)` scripts, so the collection also runs in the Postman Collection Runner
or with Newman:

```bash
newman run postman/Carmel-IWS.postman_collection.json \
  -e postman/carmel-test.postman_environment.json \
  --env-var password="$CCS_PASSWORD"
```

## Security notes

- Every page and endpoint needs a logged-in, verified user, and the endpoints are CSRF-protected.
- Passwords are stored with Laravel's `encrypted` cast (`APP_KEY`). They aren't serialized to the
  browser and aren't written to run history.
- Requests only go to an environment's own base URL, plus a path built from the service and test case.
