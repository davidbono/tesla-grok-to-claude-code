<?php
declare(strict_types=1);

// Deliberately public (no Authentik gate) — access is controlled only by
// the "sesame" URL parameter, checked with hash_equals() below. See
// /srv/penloup/config/claude-secrets.php for the secret and API key.

$SECRETS_PATH    = '/srv/penloup/config/claude-secrets.php';
$HISTORY_PATH    = '/srv/penloup/claude_history.jsonl';
$FAILED_LOG_PATH = '/srv/penloup/claude_failed.log';
$SECURITY_PATH   = '/srv/penloup/claude_security.json';

$HISTORY_LIMIT      = 50;
$MAX_COMMAND_LEN    = 4000;
$RATE_WINDOW        = 300;   // 5 min
$RATE_MAX           = 20;    // messages per IP per window
$FAILED_WINDOW       = 900;  // 15 min
$FAILED_MAX          = 5;    // wrong sesame attempts per IP per window

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
ini_set('max_execution_time', '100'); // must exceed the CLI's own --timeout in call_claude()

function client_ip(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
}

function client_host(string $ip): string
{
    if ($ip === 'unknown') {
        return $ip;
    }
    $host = @gethostbyaddr($ip);
    return ($host && $host !== $ip) ? $host : $ip;
}

function security_state(string $path, callable $mutate)
{
    $fh = fopen($path, 'c+');
    if (!$fh) {
        return $mutate([]);
    }
    flock($fh, LOCK_EX);
    $raw  = stream_get_contents($fh);
    $data = json_decode($raw ?: '{}', true);
    if (!is_array($data)) {
        $data = [];
    }
    $now = time();
    foreach ($data as $k => $v) {
        $v = array_values(array_filter($v, fn($t) => $t > $now - 3600));
        if (empty($v)) {
            unset($data[$k]);
        } else {
            $data[$k] = $v;
        }
    }

    $result = $mutate($data);

    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($data));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    return $result;
}

function rate_peek(string $path, string $key, int $window): int
{
    return security_state($path, function (array $data) use ($key, $window) {
        $now  = time();
        $hits = array_filter($data[$key] ?? [], fn($t) => $t > $now - $window);
        return count($hits);
    });
}

function rate_record(string $path, string $key): void
{
    security_state($path, function (array &$data) use ($key) {
        $data[$key]   = $data[$key] ?? [];
        $data[$key][] = time();
        return null;
    });
}

function rate_check(string $path, string $key, int $window, int $limit): bool
{
    return security_state($path, function (array &$data) use ($key, $window, $limit) {
        $now  = time();
        $hits = array_values(array_filter($data[$key] ?? [], fn($t) => $t > $now - $window));
        if (count($hits) >= $limit) {
            $data[$key] = $hits;
            return false;
        }
        $hits[]     = $now;
        $data[$key] = $hits;
        return true;
    });
}

function append_history(string $path, array $entry): void
{
    $fh = fopen($path, 'a');
    if (!$fh) {
        return;
    }
    flock($fh, LOCK_EX);
    fwrite($fh, json_encode($entry, JSON_UNESCAPED_UNICODE) . "\n");
    flock($fh, LOCK_UN);
    fclose($fh);
}

function load_history(string $path, int $limit): array
{
    if (!file_exists($path)) {
        return [];
    }
    $fh = fopen($path, 'r');
    if (!$fh) {
        return [];
    }
    flock($fh, LOCK_SH);
    $lines = [];
    while (($line = fgets($fh)) !== false) {
        $line = trim($line);
        if ($line !== '') {
            $lines[] = $line;
        }
    }
    flock($fh, LOCK_UN);
    fclose($fh);

    $lines = array_slice($lines, -$limit);
    $out   = [];
    foreach ($lines as $l) {
        $d = json_decode($l, true);
        if (is_array($d)) {
            $out[] = $d;
        }
    }
    return $out;
}

function call_claude(array $secrets, string $commande): array
{
    $binary    = '/usr/bin/claude';
    $workspace = $secrets['workspace'] ?? '/srv/penloup/claude-workspace';
    $timeoutS  = (int) ($secrets['timeout_seconds'] ?? 90);
    $budget    = (string) ($secrets['max_budget_usd'] ?? 0.50);

    if (!is_executable($binary)) {
        return [null, "Binaire claude introuvable ($binary)."];
    }

    // Read-only on purpose: --tools hard-restricts which tools even exist
    // for this invocation (no Bash/Edit/Write), so there is nothing
    // destructive to gate behind --permission-mode bypassPermissions.
    // --bare forces ANTHROPIC_API_KEY auth (never OAuth/keychain) and skips
    // hooks/CLAUDE.md/auto-memory — this must never read or write dav's
    // personal Claude Code memory. --strict-mcp-config with no --mcp-config
    // loads zero MCP servers. --no-session-persistence avoids piling up
    // session files from public traffic.
    $cmd = [
        '/usr/bin/timeout', (string) $timeoutS,
        $binary,
        '--print',
        '--output-format', 'json',
        '--tools', 'Read,Grep,Glob',
        '--permission-mode', 'bypassPermissions',
        '--bare',
        '--strict-mcp-config',
        '--no-session-persistence',
        '--max-budget-usd', $budget,
        '--model', $secrets['model'] ?? 'claude-sonnet-5',
    ];
    if (!empty($secrets['system'])) {
        $cmd[] = '--append-system-prompt';
        $cmd[] = $secrets['system'];
    }
    $cmd[] = $commande;

    $env = [
        'PATH'              => '/usr/bin:/bin',
        'HOME'              => $workspace,
        'ANTHROPIC_API_KEY' => $secrets['api_key'] ?? '',
    ];

    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc        = proc_open($cmd, $descriptors, $pipes, $workspace, $env);
    if (!is_resource($proc)) {
        return [null, 'Impossible de lancer claude.'];
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);

    if ($exitCode !== 0) {
        $msg = trim($stderr) !== '' ? trim($stderr) : "claude a quitté avec le code $exitCode";
        return [null, substr($msg, 0, 500)];
    }

    $data = json_decode($stdout, true);
    if (!is_array($data)) {
        return [null, 'Réponse illisible du CLI claude.'];
    }
    if (($data['is_error'] ?? false) === true) {
        return [null, substr((string) ($data['result'] ?? 'Erreur inconnue du CLI claude.'), 0, 500)];
    }
    $text = (string) ($data['result'] ?? '');
    return $text !== '' ? [$text, null] : [null, 'Réponse vide.'];
}

function render_shell_open(string $title): void
{
    ?>
<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars($title) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Press+Start+2P&family=VT323&display=swap" rel="stylesheet">
<style>
  :root {
    --bg: #0f0a1e;
    --bg-grid: #1a1330;
    --panel: #241a3d;
    --text: #f4f1ff;
    --muted: #9c8fc9;
    --border: #f4f1ff;
    --shadow: #000000;
    --p1: #ff5ca8;
    --p2: #48d1ff;
    --p3: #ffd23f;
    --p4: #4dff88;
    --p7: #ff5c5c;
  }
  * { box-sizing: border-box; }
  html, body { margin: 0; padding: 0; }
  body {
    min-height: 100vh;
    padding: 3rem 1.25rem;
    background-color: var(--bg);
    background-image:
      linear-gradient(var(--bg-grid) 2px, transparent 2px),
      linear-gradient(90deg, var(--bg-grid) 2px, transparent 2px);
    background-size: 32px 32px;
    color: var(--text);
    font-family: "VT323", monospace;
    font-size: 1.3rem;
    display: flex;
    flex-direction: column;
    align-items: center;
  }
  h1 {
    font-family: "Press Start 2P", monospace;
    font-size: 1.6rem;
    margin: 0 0 0.5rem;
    color: var(--p3);
    text-shadow: 3px 3px 0 var(--p1), 6px 6px 0 var(--shadow);
    letter-spacing: 1px;
    text-align: center;
  }
  p.subtitle {
    color: var(--muted);
    margin: 0 0 2rem;
    font-size: 1.1rem;
  }
  .wrap {
    width: 100%;
    max-width: 760px;
  }
  .msg {
    background: var(--panel);
    border: 4px solid var(--border);
    box-shadow: 6px 6px 0 var(--shadow);
    padding: 1rem 1.25rem;
    margin-bottom: 1.5rem;
  }
  .meta {
    font-size: 1rem;
    color: var(--muted);
    margin-bottom: 0.6rem;
  }
  .meta .ip { color: var(--p2); }
  .bubble {
    white-space: pre-wrap;
    word-break: break-word;
    padding: 0.6rem 0.8rem;
    margin-bottom: 0.6rem;
    border-left: 4px solid var(--p2);
  }
  .bubble.reply { border-left-color: var(--p4); }
  .bubble.error { border-left-color: var(--p7); color: var(--p7); }
  .bubble .label {
    display: block;
    font-family: "Press Start 2P", monospace;
    font-size: 0.65rem;
    letter-spacing: 0.5px;
    margin-bottom: 0.4rem;
    color: var(--p2);
  }
  .bubble.reply .label { color: var(--p4); }
  .bubble.error .label { color: var(--p7); }
  form.chat {
    display: flex;
    gap: 0.75rem;
    margin-top: 1rem;
  }
  form.chat input[type=text] {
    flex: 1;
    font-family: "VT323", monospace;
    font-size: 1.3rem;
    background: var(--panel);
    color: var(--text);
    border: 4px solid var(--border);
    padding: 0.6rem 0.8rem;
  }
  form.chat button {
    font-family: "Press Start 2P", monospace;
    font-size: 0.75rem;
    background: var(--p4);
    color: var(--bg);
    border: 4px solid var(--border);
    box-shadow: 4px 4px 0 var(--shadow);
    padding: 0 1rem;
    cursor: pointer;
  }
  form.chat button:active {
    transform: translate(4px, 4px);
    box-shadow: 0 0 0 var(--shadow);
  }
  .none { color: var(--muted); font-style: italic; }
  .banner {
    border: 4px solid var(--p7);
    color: var(--p7);
    padding: 0.75rem 1rem;
    margin-bottom: 1.5rem;
  }
</style>
</head>
<body>
    <?php
}

function render_shell_close(): void
{
    ?>
</body>
</html>
    <?php
}

function render_denied(string $reason = ''): void
{
    http_response_code($reason === 'Trop de tentatives, réessaie plus tard.' ? 429 : 403);
    render_shell_open('Accès refusé');
    ?>
  <h1>ACCÈS REFUSÉ</h1>
    <?php
    render_shell_close();
}

$secrets = require $SECRETS_PATH;
$ip      = client_ip();

$failedCount = rate_peek($SECURITY_PATH, "failed:$ip", $FAILED_WINDOW);
if ($failedCount >= $FAILED_MAX) {
    render_denied('Trop de tentatives, réessaie plus tard.');
    exit;
}

$sesameParam = (string) ($_GET['sesame'] ?? '');
$commande    = trim((string) ($_GET['commande'] ?? ''));

$validSesame = $sesameParam !== ''
    && !empty($secrets['sesame'])
    && hash_equals((string) $secrets['sesame'], $sesameParam);

if (!$validSesame) {
    rate_record($SECURITY_PATH, "failed:$ip");
    $line = sprintf(
        "%s ip=%s host=%s sesame_prefix=%s\n",
        date('c'),
        $ip,
        client_host($ip),
        substr($sesameParam, 0, 8)
    );
    @file_put_contents($FAILED_LOG_PATH, $line, FILE_APPEND | LOCK_EX);
    render_denied();
    exit;
}

$error = null;

if ($commande !== '') {
    if (strlen($commande) > $MAX_COMMAND_LEN) {
        $error = "Message trop long (max $MAX_COMMAND_LEN caractères).";
    } elseif (!rate_check($SECURITY_PATH, "req:$ip", $RATE_WINDOW, $RATE_MAX)) {
        $error = 'Trop de messages envoyés récemment, réessaie dans quelques minutes.';
    } elseif (empty($secrets['api_key']) || str_starts_with($secrets['api_key'], 'REPLACE_ME')) {
        $error = "Clé API Anthropic non configurée côté serveur (voir claude-secrets.php).";
    } else {
        [$reply, $apiError] = call_claude($secrets, $commande);
        append_history($HISTORY_PATH, [
            'ts'       => date('c'),
            'ip'       => $ip,
            'host'     => client_host($ip),
            'commande' => $commande,
            'reponse'  => $reply,
            'erreur'   => $apiError,
        ]);
        $error = $apiError;
    }
}

$history = load_history($HISTORY_PATH, $HISTORY_LIMIT);

render_shell_open('Claude Chat');
?>
  <h1>CLAUDE CHAT</h1>
  <p class="subtitle">&gt; PENLOUP.EU_</p>
  <div class="wrap">
<?php if ($error): ?>
    <div class="banner">⚠ <?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<?php if (empty($history)): ?>
    <p class="none">Aucun message pour l'instant.</p>
<?php else: foreach ($history as $entry): ?>
    <div class="msg">
      <div class="meta">
        <?= htmlspecialchars($entry['ts'] ?? '') ?> —
        <span class="ip"><?= htmlspecialchars($entry['host'] ?? '') ?></span>
        (<?= htmlspecialchars($entry['ip'] ?? '') ?>)
      </div>
      <div class="bubble">
        <span class="label">COMMANDE</span><?= htmlspecialchars($entry['commande'] ?? '') ?>
      </div>
<?php if (!empty($entry['reponse'])): ?>
      <div class="bubble reply">
        <span class="label">CLAUDE</span><?= htmlspecialchars($entry['reponse']) ?>
      </div>
<?php endif; ?>
<?php if (!empty($entry['erreur'])): ?>
      <div class="bubble error">
        <span class="label">ERREUR</span><?= htmlspecialchars($entry['erreur']) ?>
      </div>
<?php endif; ?>
    </div>
<?php endforeach; endif; ?>

    <form class="chat" method="get" action="">
      <input type="hidden" name="sesame" value="<?= htmlspecialchars($sesameParam) ?>">
      <input type="text" name="commande" placeholder="Écris ta commande..." autofocus autocomplete="off">
      <button type="submit">ENVOYER</button>
    </form>
  </div>
<?php
render_shell_close();
