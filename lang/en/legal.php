<?php

return [
    'back_to_home' => 'Back to home', 'last_reviewed' => 'Last reviewed: :date',
    'footer' => ['privacy' => 'Privacy', 'terms' => 'Terms', 'retention' => 'Retention', 'deletion' => 'Deletion'],
    'privacy' => [
        'eyebrow' => 'Privacy', 'title' => 'Privacy Policy', 'updated' => '6 September 2026',
        'intro' => 'iPromise stores the account, people, promises, movements, and activity history you choose to record.',
        'sections' => [
            ['title' => 'What we collect', 'body' => 'Account details and the promise information you enter.', 'items' => []],
            ['title' => 'How we use information', 'body' => 'We use it to show your promises, calculate transparent balances, and secure your account.', 'items' => []],
            ['title' => 'Your choices', 'body' => 'You can correct records, export data within your access, manage your private notes, and request account deletion from Settings.', 'items' => []],
        ],
    ],
    'terms' => [
        'eyebrow' => 'Agreement', 'title' => 'Terms of Use', 'updated' => '6 September 2026',
        'intro' => 'iPromise is an organising tool for personal records. Review entries before relying on them.',
        'sections' => [
            ['title' => 'Your account', 'body' => 'Protect your credentials and do not access another person’s profile.', 'items' => []],
            ['title' => 'Your records', 'body' => 'You are responsible for confirming promises, movements, and settlement information.', 'items' => []],
            ['title' => 'No professional advice', 'body' => 'The application does not provide legal, financial, tax, or credit advice.', 'items' => []],
        ],
    ],
    'retention' => [
        'eyebrow' => 'Data lifecycle', 'title' => 'Retention Policy', 'updated' => '6 September 2026',
        'intro' => 'Promise history is retained while your account needs it so each balance can be explained from its movements.',
        'sections' => [
            ['title' => 'Active accounts', 'body' => 'Active profiles, promises, movements, and activity history remain available to you.', 'items' => []],
            ['title' => 'Deletion', 'body' => 'Account deletion is allowed only when the records and evidence can be safely resolved. Shared financial history and support audit records may require a reviewed resolution.', 'items' => []],
        ],
    ],
    'deletion' => [
        'eyebrow' => 'Your control', 'title' => 'Deletion Policy', 'updated' => '6 September 2026',
        'intro' => 'Export your information before deleting your account if you may need the history later.',
        'sections' => [
            ['title' => 'What deletion does', 'body' => 'Self-service deletion removes the account and its eligible personal records only when the safety checks pass. Other people’s private notes are not deleted with your workspace. Eligible shared financial and closed support history can remain after explicit retention consent, with historical actor identifiers preserved but account credentials removed. Private ownership conflicts, active support access and protected evidence can still prevent deletion.', 'items' => []],
            ['title' => 'How to request help', 'body' => 'Use account settings to export accessible records, recover eligible private records from a former workspace, manage your own notes, or request deletion. If deletion is blocked, follow the reason shown in Settings; do not assume all records can be erased immediately.', 'items' => []],
        ],
    ],
];
