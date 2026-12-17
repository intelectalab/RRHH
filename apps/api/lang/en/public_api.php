<?php

return [
    'errors' => [
        'api_token_kind_invalid' => 'The token type is not valid.',
        'api_token_expiry_past' => 'The expiry date must be in the future.',
        'api_token_ip_invalid' => 'Each allowed address must be a valid IP or CIDR range.',
        'api_token_scopes_required' => 'Choose at least one scope for the token.',
        'api_token_scope_invalid' => 'The scope ":scope" is not well formed.',
        'api_token_scope_unknown' => 'The scope ":scope" does not match any permission.',
        'api_token_scope_not_held' => 'You cannot grant the scope ":scope" because you do not have that permission.',
        'webhook_url_invalid' => 'The address must be public HTTPS (localhost and private networks are not allowed).',
        'webhook_events_required' => 'Choose at least one event.',
        'webhook_event_unknown' => 'The event ":event" is not in the catalog.',
        'webhook_endpoint_deleted' => 'The subscription of this delivery was deleted.',
    ],
    'events' => [
        'employee.created' => 'An employee hire was registered.',
        'employee.updated' => 'An employee\'s job data changed (position, unit, manager or others).',
        'employee.terminated' => 'An employee termination was registered.',
        'leave.approved' => 'A vacation request was approved.',
        'payroll.closed' => 'A payroll period was closed.',
        'candidate.hired' => 'A candidate was hired.',
    ],
    'mcp' => [
        'instructions' => 'GestiaHR MCP server. Tools are read-only and answer with the permissions of the user who authorized the connection. Every figure comes with its definition and filters.',
        'period' => 'Indicator period: current month, quarter or year.',
        'errors' => [
            'parse_error' => 'The body is not valid JSON.',
            'invalid_request' => 'The request is not a valid JSON-RPC 2.0 message.',
            'method_not_found' => 'The method does not exist on this server.',
            'unknown_tool' => 'The tool does not exist.',
            'invalid_arguments' => 'The tool arguments are not valid.',
        ],
    ],
    'changelog' => [
        'v1_public_api' => ['title' => 'Public API v1', 'description' => 'Organization tokens with scopes, expiry, revocation, per-token rate limit and call log.'],
        'v1_webhooks' => ['title' => 'Webhooks', 'description' => 'Subscriptions to six events with HMAC-SHA256 signature, deduplication id, retries with growing backoff and manual resend.'],
        'v1_mcp' => ['title' => 'MCP server', 'description' => 'External AI assistants query indicators with the permissions of the user who connects them; no high-impact actions.'],
    ],
    'versioning_policy' => 'Compatible changes are added to the current version. A breaking change ships in a new version and the previous one is kept for at least :days days after its retirement is announced; meanwhile its responses carry the Deprecation and Sunset headers.',
    'sandbox_description' => 'The sandbox is a demo organization with fictitious data. Tokens created there only see that data and never touch a real organization.',
    'deliveries_attempted' => 'Webhook deliveries attempted: :count.',
];
