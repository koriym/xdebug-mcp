# Advanced Setup

## MCP Server

For AI coding agents with shell access, the Skill is the recommended integration (see the [README](../README.md#use-with-ai)). Register the MCP server instead when your client supports MCP but cannot run shell commands or Skills (e.g. Claude Desktop), or when you want a schema-validated tool interface shared across MCP clients.

| | Skill (recommended) | MCP server |
|---|---|---|
| How it works | The agent reads `SKILL.md` and runs the CLI tools directly | The client calls the tools over JSON-RPC (stdio) |
| Setup | Plugin install, or copy one directory | Register in the client's MCP config |
| Best for | AI coding agents with shell access (Claude Code, Codex, ...) | MCP-capable clients without shell/Skill support (e.g. Claude Desktop) |

Add `xdebug-mcp` to the client's MCP config (e.g. `.mcp.json`). MCP exposes all one-shot tools: `xtrace`, `xprofile`, `xstep`, `xcoverage`, `xback`, and `xcompare`:

```json
{
  "mcpServers": {
    "xdebug": {
      "command": "php",
      "args": ["/ABSOLUTE/PATH/TO/xdebug-mcp"]
    }
  }
}
```

Find the path with `echo "$(composer global config bin-dir --absolute 2>/dev/null)/xdebug-mcp"`. Restart your client after editing the config.

The server speaks the stateless 2026-07-28 protocol revision (handshake-less, discoverable via `server/discover`) and keeps the legacy `initialize` handshake for clients on 2025-11-25 and earlier — both over stdio.

## Docker

All tools work with Docker, Podman, and Kubectl:

```bash
xstep --break="/app/script.php:42" -- \
  docker compose run --rm php php /app/script.php

xtrace -- docker compose run --rm php php /app/script.php
```

The tools automatically detect container runtime and configure Xdebug networking. See [tests/docker/README.md](../tests/docker/README.md) for details.

## Legacy PHP (7.x / 5.x)

While xdebug-mcp itself requires PHP 8.2+, it can debug older PHP versions as long as a compatible Xdebug 3.x release is installed on the target PHP. Specify the target PHP binary after `--`:

```bash
xtrace -- /opt/homebrew/opt/php@7.2/bin/php legacy_app.php
xprofile -- /opt/homebrew/opt/php@7.2/bin/php legacy_app.php
xstep --break="legacy_app.php:30" -- /opt/homebrew/opt/php@7.2/bin/php legacy_app.php
```

The tool runs on your modern PHP while the target script executes on the specified PHP binary. No Docker required.

`xback` and `xcoverage` also accept `--php=PATH` to pick the target binary while keeping `php` in the command. `xcoverage` takes the target only this way: a binary named after `--` is dropped, and without `--php` the script runs on the tool's own PHP.

```bash
xback --break="legacy_app.php:30" --php=/path/to/php7.2 -- php legacy_app.php
```

When the target is named explicitly — an absolute path, a versioned name such as `php8.2`, or `--php=` — it is asked about its own Xdebug: if its `php.ini` already loads Xdebug, nothing is injected; otherwise an Xdebug build matching the *target's* version is looked up. An extension built for another PHP version is never pushed into it, and when no matching build exists the run fails with a message naming the target version. A bare `php` is assumed to be the interpreter running the tool, so if your `PATH` resolves `php` to a different version than the one running xdebug-mcp, name that interpreter explicitly.

| Xdebug | Supported PHP |
| -------- | --------------- |
| 3.0-3.1 | PHP 5.4 - 8.0 |
| 3.2 | PHP 5.6 - 8.3 |
| 3.3 | PHP 7.0 - 8.4 |
| 3.4 | PHP 7.4 - 8.5 |

See [Xdebug compatibility](https://xdebug.org/docs/compat) for details.

## Tool Discoverability Tests

See [tests/ai/README.md](../tests/ai/README.md).
