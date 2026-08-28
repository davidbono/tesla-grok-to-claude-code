# tesla-grok-to-claude-code

A PHP web page that lets you send a text command to Claude Code (CLI, read-only mode) via a URL, with simple shared-password access control ("sesame") and a history of exchanges.

## How it works

- `GET /claude.php?sesame=...&commande=...`
- The `sesame` is compared in constant time (`hash_equals`) against a secret value stored outside the webroot.
- If the sesame is valid, the `commande` is sent to the `claude` binary as a subprocess (`--print --output-format json`), with:
  - `--tools Read,Grep,Glob` — no Bash/Edit/Write access
  - `--permission-mode bypassPermissions` — safe here since tool access is already restricted
  - `--bare` — authenticates only via `ANTHROPIC_API_KEY`, never a personal OAuth session; no hooks/CLAUDE.md/auto-memory
  - `--strict-mcp-config` — no MCP servers loaded
  - `--no-session-persistence` — no memory kept between requests
  - `--max-budget-usd` and `timeout` — per-request cost and time caps
- Additional safeguards: per-IP lockout after repeated wrong sesame attempts, per-IP rate limiting, max command length, and a dedicated isolated working directory (`workspace`).
- Every exchange (IP, hostname, command, response, error) is logged in JSONL.

## Installation

1. Copy `claude.php` into the site's webroot (e.g. `/srv/penloup/html/claude.php`).
2. Copy `claude-secrets.example.php` to a path **outside the webroot** (e.g. `/srv/penloup/config/claude-secrets.php`), fill it in, then:
   ```
   chown root:www-data claude-secrets.php
   chmod 640 claude-secrets.php
   ```
3. Adjust the paths at the top of `claude.php` (`$SECRETS_PATH`, `$HISTORY_PATH`, etc.) if needed.
4. Create the `workspace` directory referenced in the secrets file, owned by the PHP-FPM user (e.g. `www-data:www-data`, `750`).
5. Add the nginx block from `nginx-claude.conf.snippet` to the site's configuration (adjust the PHP-FPM socket name if different).

## Security

This access model (sesame only, no SSO) is a deliberate choice for personal/private use. The sesame should be a strong value (`openssl rand -hex 24`) in real use — do not use a simple word in production.

## License

GPLv3 — see [LICENSE](LICENSE).
