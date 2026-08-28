<?php
// Example secrets file for claude.php — copy to a path OUTSIDE the webroot
// (e.g. /srv/penloup/config/claude-secrets.php) and fill in real values.
//
// File must stay chown root:www-data, chmod 640 (PHP-FPM/www-data reads it,
// only root can edit it).
//
// To generate the sesame: openssl rand -hex 24

return [
    // Required as the "sesame" URL parameter (?sesame=...). Anyone with
    // this value can use claude.php, so treat it like a password.
    'sesame' => 'CHANGE_ME',

    // Anthropic API key — create one at https://console.anthropic.com
    // (Settings > API Keys). Billed separately from any Claude.ai
    // subscription. This is the ONLY auth claude.php uses (--bare mode
    // never touches a personal OAuth session).
    'api_key' => 'sk-ant-api03-...',

    // Model used to answer.
    'model' => 'claude-sonnet-5',

    // Directory the CLI runs in and is scoped to (via HOME + cwd). Only
    // Read/Grep/Glob are enabled (see call_claude() in claude.php) — no
    // Bash, Edit, or Write — so this only controls what files can be read.
    'workspace' => '/srv/penloup/claude-workspace',

    // Hard caps per request: wall-clock seconds and USD spend, enforced by
    // `timeout` and --max-budget-usd respectively.
    'timeout_seconds' => 90,
    'max_budget_usd'  => 0.50,

    // Sent as the system prompt on every request.
    'system' => 'Tu réponds à des messages envoyés via une interface web distante. Tu as uniquement accès à des outils de lecture seule (Read, Grep, Glob) limités au répertoire de travail : pas d\'exécution de commandes shell, pas d\'écriture de fichiers. Réponds de façon concise.',
];
