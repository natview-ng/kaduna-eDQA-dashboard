<?php

declare(strict_types=1);

// ODK Central connection (ARCHITECTURE.md §5): error messages for administrators (never a
// password, token or payload) and edqa:source:check odk.

return [

    'errors' => [
        'not_configured' => 'ODK Central is not configured. Set in .env: :problems.',
        'auth_credentials' => 'ODK Central refused the service account (HTTP :status): check ODK_CENTRAL_EMAIL and ODK_CENTRAL_PASSWORD.',
        'auth_forbidden' => 'The service account cannot read this project or form (HTTP :status): it needs the Project Viewer role on ODK_PROJECT_ID.',
        'unreachable_connection' => 'ODK Central could not be reached after :attempts attempts (network, DNS or TLS).',
        'unreachable_connection_call' => 'ODK Central could not be reached for :what after :attempts attempts (network, DNS or TLS): :detail',
        'unreachable_server' => 'ODK Central kept answering HTTP :status after :attempts attempts.',
        'unreachable_server_call' => 'ODK Central kept answering HTTP :status for :what after :attempts attempts.',
        // What answered when it was not ODK Central's JSON error, shown as "ODK Central said: …".
        'non_json_reply' => 'a page instead of its JSON error, probably from a proxy in front of it: ":text"',
        'unexpected_status' => 'ODK Central answered HTTP :status for :what: check ODK_PROJECT_ID and ODK_FORM_ID.',
        'unexpected_body' => 'ODK Central sent an answer the portal cannot read (HTTP :status, :what).',
    ],

    // edqa:pull (ARCHITECTURE.md §5.3).
    'pull' => [
        'dry_run_title' => 'Dry run: nothing was written (no submission, cursor or run row).',
        'dry_run_summary' => 'Fetched :fetched; :stored already stored; of the rest :accepted would be accepted, :flagged flagged and :quarantined quarantined.',
        'dry_run_no_rules' => 'No rule was hit.',
        'rule' => 'Rule',
        'severity' => 'Severity',
        'submissions' => 'Submissions',
        'busy' => 'Another pull is running and did not finish in time; try again shortly.',
        'result' => 'Pull :outcome: fetched :fetched, :duplicates already stored, :accepted accepted, :flagged flagged, :quarantined quarantined.',
        'skipped' => 'Skipped: :error',
        'failed' => 'Pull failed: :error',
    ],

    // edqa:attachments:fetch-pending.
    'attachments' => [
        'queued' => 'Queued attachment fetches for :count submission(s) on the low queue.',
        'fetched' => 'Fetched attachments for :count submission(s); for :failed of them ODK could not deliver every file, now marked failed.',
    ],

];
