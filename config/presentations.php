<?php

/*
| Presentation library.
|
| Each presentation is a standalone HTML file in resources/presentations.
| It is served at /docs/{slug}. Signed-in users can always open it; guests
| can open it only while it is public. "public" below is the default until
| an admin changes it in the Presentations page, which stores the choice in
| the presentation_settings table.
*/

return [
    'path' => resource_path('presentations'),

    'items' => [
        'acar-1410-linked-accounts-iws' => [
            'title' => 'Linked Accounts IWS',
            'ticket' => 'ACAR-1410',
            'summary' => 'How the MyHUB getLinkedAccounts service finds an account\'s premises and water service points after the ACAR-1410 change.',
            'public' => true,
        ],
        'cmsevcanfee-testing-review' => [
            'title' => 'CmSevCanFee testing review',
            'ticket' => null,
            'summary' => 'Review of the CmSevCanFee severance cancel criteria Testing Document against its screenshots: case verdicts, a likely defect and corrections needed before sign-off.',
            'public' => true,
        ],
        'cm-myaccounts-accountsandservices-redesign' => [
            'title' => 'accountsAndServices redesign',
            'ticket' => null,
            'summary' => 'Design revision 2 for splitting the CM-MyAccounts accountsAndServices IWS into a slim summary with links to smaller operations, with the service scripts.',
            'public' => true,
        ],
        'acar-1421-landlord-premise-defect' => [
            'title' => 'Landlord premise defect',
            'ticket' => 'ACAR-1421',
            'summary' => 'Why a HUB account in a landlord relationship fails accountsAndServices with Premise ID field missing when a linked account has no premise, and the proposed guard.',
            'public' => true,
        ],
        'hth-accounts-and-services-config' => [
            'title' => 'accountsAndServices configuration',
            'ticket' => null,
            'summary' => 'Every CM configuration behind the HomeTownHub accountsAndServices web service: script steps, master configuration switches, business services with their zone SQL, lookups and characteristic types.',
            'public' => true,
        ],
        'hth-accounts-and-services-flow' => [
            'title' => 'accountsAndServices code flow',
            'ticket' => null,
            'summary' => 'Interactive call tree and code flow for the accountsAndServices operations: every script step, the master configuration gates that open or close each call, and the zone SQL behind each business service.',
            'public' => true,
        ],
        'hth-custom-messages-master-config' => [
            'title' => 'HTH-CustomMessages configuration guide',
            'ticket' => null,
            'summary' => 'How to configure the HTH-CustomMessages master configuration that maps each HomeTownHub script to its error messages: animated walkthrough, message explorer, preview of the message a script raises, and the rules for maintainers.',
            'public' => true,
        ],
        'hth-cm-legacclk-custom-messages' => [
            'title' => 'CM_LegAccLk custom messages change',
            'ticket' => null,
            'summary' => 'CM_LegAccLk (retrieveCCSAccountId) now reads its error message from HTH-CustomMessages, with a default when not configured: decision flow, code before and after, test cases, import and rollback.',
            'public' => true,
        ],
        'hth-secondary-person-review' => [
            'title' => 'secondaryPerson review and tuning',
            'ticket' => null,
            'summary' => 'Test results on TEST, defects, tuning and HTH master configuration opportunities for the secondaryPerson web service (CM-MyAccounts/SecondaryUser, script Cm-SecPerson), with the recommended changes and their test cases.',
            'public' => true,
            // served at /docs/hth-secondary-person-review/{page} from hth-secondary-person-review--{page}.html
            'pages' => [
                'refactor' => [
                    'title' => 'Cm-SecPerson v2 refactor',
                    'summary' => 'Before and after comparison of the Cm-SecPerson v2 refactor: script steps, master configuration fields, zone SQL, messages, the bundle and its import order, and the rollback.',
                ],
                'testing' => [
                    'title' => 'Cm-SecPerson v2 test steps',
                    'summary' => 'Step-by-step tests for Cm-SecPerson v2: import checks, configuration checks, each action, error messages and rollback.',
                ],
                'followups' => [
                    'title' => 'Cm-SecPerson follow-ups and tuning',
                    'summary' => 'Follow-up items for Cm-SecPerson v2: a configurable limit of 10 selected accounts and other performance tuning, functional options, and environment and deployment notes.',
                ],
            ],
        ],
        'cm-myaccounts-acct-contact-details' => [
            'title' => 'acctContactDetails IWS',
            'ticket' => null,
            'summary' => 'How the CM-MyAccounts acctContactDetails operation returns the main customer\'s name, phones and email: IWS details, request and response, the CmLkdAccConD code flow, the zone SQL and how each contact value is chosen.',
            'public' => true,
            // served at /docs/cm-myaccounts-acct-contact-details/{page} from cm-myaccounts-acct-contact-details--{page}.html
            'pages' => [
                'tuning' => [
                    'title' => 'acctContactDetails configuration and tuning',
                    'summary' => 'What in acctContactDetails can move into the HTH master configurations, the query and code review with TEST measurements, an interactive contact type playground, and the change with its tests and rollback.',
                ],
                'bundle' => [
                    'title' => 'acctContactDetails v2 bundle',
                    'summary' => 'The CmLkdAccConD v2 bundle and its rollback, both to download: each entity in processing order with what it changes, the script steps with their change markers, the configuration, zone and business service, the rules the bundle meets, import, checks and rollback.',
                    // downloads, served at /docs/{slug}/{page}/files/{name} from files/{slug}--{page}/{name}
                    'files' => ['CmLkdAccConD-v2.bundle.xml', 'CmLkdAccConD-rollback.bundle.xml'],
                ],
                'testing' => [
                    'title' => 'acctContactDetails test plan',
                    'summary' => 'Test plan for acctContactDetails with CmLkdAccConD v2: the contact pattern behind each test account, 18 scenarios with steps and expected responses, a response checker, run order, clean-up and the queries that find TEST accounts.',
                ],
            ],
        ],
    ],

    /*
    | Trails: pages that belong to one piece of work. Each page of a trail is
    | served with a sticky process-flow navigation (left side on wide screens,
    | a strip at the top on narrow ones). It is not printed and not in the PDFs.
    */
    'trails' => [
        [
            'title' => 'HomeTownHub changes',
            'date' => '2026-12-25',
            'groups' => [
                ['label' => 'Configuration map', 'note' => 'hth-accounts-and-services-config', 'url' => '/docs/hth-accounts-and-services-config'],
                ['label' => 'CM_LegAccLk changes', 'note' => 'Custom messages for the Hub', 'steps' => [
                    ['label' => 'Master configuration change', 'note' => 'Add HTH-CustomMessages', 'url' => '/docs/hth-custom-messages-master-config'],
                    ['label' => 'CM_LegAccLk refactor', 'note' => 'Before and after, tests, rollback', 'url' => '/docs/hth-cm-legacclk-custom-messages'],
                ]],
                ['label' => 'Cm-SecPerson changes', 'note' => 'secondaryPerson v2', 'steps' => [
                    ['label' => 'Analysis and tuning review', 'note' => 'Results on TEST, defects, tuning', 'url' => '/docs/hth-secondary-person-review'],
                    ['label' => 'Refactoring', 'note' => 'Implementation and design', 'url' => '/docs/hth-secondary-person-review/refactor'],
                    ['label' => 'Testing', 'note' => 'Import, actions, rollback', 'url' => '/docs/hth-secondary-person-review/testing'],
                    ['label' => 'Follow-ups', 'note' => 'Limit of 10 accounts, tuning', 'url' => '/docs/hth-secondary-person-review/followups'],
                ]],
            ],
        ],
        [
            'title' => 'acctContactDetails changes',
            'date' => '2026-12-29',
            'groups' => [
                ['label' => 'acctContactDetails IWS', 'note' => 'Details and code flow', 'url' => '/docs/cm-myaccounts-acct-contact-details'],
                ['label' => 'Configuration and tuning', 'note' => 'Contact type lists, query review', 'url' => '/docs/cm-myaccounts-acct-contact-details/tuning'],
                ['label' => 'v2 bundle', 'note' => 'Entities, steps, rollback', 'url' => '/docs/cm-myaccounts-acct-contact-details/bundle'],
                ['label' => 'Test plan', 'note' => 'Accounts, scenarios, checker', 'url' => '/docs/cm-myaccounts-acct-contact-details/testing'],
            ],
        ],
    ],
];
