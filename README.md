# tesla-grok-to-claude-code

Page web PHP permettant d'envoyer une commande texte à Claude Code (CLI, mode lecture seule) via une URL, avec un contrôle d'accès simple par mot de passe partagé ("sesame") et un historique des échanges.

## Fonctionnement

- `GET /claude.php?sesame=...&commande=...`
- Le `sesame` est comparé en temps constant (`hash_equals`) à une valeur secrète stockée hors du webroot.
- Si le sesame est valide, la `commande` est envoyée au binaire `claude` en sous-processus (`--print --output-format json`), avec :
  - `--tools Read,Grep,Glob` — aucun accès Bash/Edit/Write
  - `--permission-mode bypassPermissions` — sans risque puisque l'accès aux outils est déjà restreint
  - `--bare` — authentification uniquement via `ANTHROPIC_API_KEY`, jamais via une session OAuth personnelle ; pas de hooks/CLAUDE.md/mémoire auto
  - `--strict-mcp-config` — aucun serveur MCP chargé
  - `--no-session-persistence` — pas de mémoire entre les requêtes
  - `--max-budget-usd` et `timeout` — plafonds de coût et de temps par requête
- Protections supplémentaires : verrouillage par IP après plusieurs mauvais sesame, limite de requêtes par IP, longueur max de commande, répertoire de travail (`workspace`) dédié et isolé.
- Chaque échange (IP, hostname, commande, réponse, erreur) est journalisé en JSONL.

## Installation

1. Copier `claude.php` dans le webroot du site (ex. `/srv/penloup/html/claude.php`).
2. Copier `claude-secrets.example.php` vers un chemin **hors webroot** (ex. `/srv/penloup/config/claude-secrets.php`), le remplir, puis :
   ```
   chown root:www-data claude-secrets.php
   chmod 640 claude-secrets.php
   ```
3. Adapter les chemins en tête de `claude.php` (`$SECRETS_PATH`, `$HISTORY_PATH`, etc.) si besoin.
4. Créer le répertoire `workspace` défini dans les secrets, appartenant à l'utilisateur PHP-FPM (ex. `www-data:www-data`, `750`).
5. Ajouter le bloc nginx de `nginx-claude.conf.snippet` à la configuration du site (adapter le nom du socket PHP-FPM si différent).

## Sécurité

Ce mode d'accès (sesame seul, pas de SSO) est un choix délibéré pour un usage personnel/privé. Le sesame doit être une valeur forte (`openssl rand -hex 24`) en usage réel — ne pas utiliser un mot simple en production.
