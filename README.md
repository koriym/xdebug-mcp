# Xdebug MCP

<img width="200" alt="xdebug-mcp" src="docs/images/logo.jpeg" />

**Debug PHP with runtime data. No var_dump(), no guesswork.**

[![Packagist](https://img.shields.io/packagist/v/koriym/xdebug-mcp)](https://packagist.org/packages/koriym/xdebug-mcp)
[![CI](https://github.com/koriym/xdebug-mcp/actions/workflows/ci.yml/badge.svg)](https://github.com/koriym/xdebug-mcp/actions/workflows/ci.yml)

One command runs your script under Xdebug and reports what happened: the stack, the variables, the trace. Your AI assistant reads it as schema-backed JSON; see the [CLI reference](docs/cli.md#output) for which tools need `--json`.

![xstep stops at a line and returns the stack and variables as JSON](docs/images/xstep.gif)

## Install

Requires PHP 8.2+ and [Xdebug 3.x](https://xdebug.org/docs/install). Keep Xdebug disabled in php.ini; the tools load it only when they run.

```bash
composer global require koriym/xdebug-mcp
"$(composer global config bin-dir --absolute --quiet)/check-env"
```

## Use with AI

**Claude Code** — install the plugin, which bundles the Skill:

```text
/plugin marketplace add koriym/xdebug-mcp
/plugin install xdebug@xdebug-mcp
```

**Codex CLI** — install the Skill:

```bash
tmp=$(mktemp -d) \
  && git clone --depth 1 https://github.com/koriym/xdebug-mcp.git "$tmp/xdebug-mcp" \
  && mkdir -p ~/.codex/skills \
  && cp -r "$tmp/xdebug-mcp/skills/xdebug" ~/.codex/skills/ \
  && rm -rf "$tmp"
```

**Other MCP clients** (e.g. Claude Desktop) — register the [MCP server](docs/advanced.md#mcp-server).

Then just ask:

```text
"Debug script.php and find why $user is null at line 42"
"api.phpのパフォーマンスボトルネックを見つけて"
```

## Tools

| Tool | What it does | Example |
|------|--------------|---------|
| `xstep` | Stop at a line, record the stack and variables | `xstep --break='app.php:42' -- php app.php` |
| `xtrace` | Record the execution flow | `xtrace -- php app.php` |
| `xprofile` | Find where time and memory go | `xprofile -- php api.php` |
| `xcoverage` | Show which lines ran | `xcoverage -- vendor/bin/phpunit` |
| `xback` | Show how execution reached a line | `xback --break='app.php:50' -- php app.php` |
| `xcompare` | Diff variables between two runs | `xcompare --break='calc.php:25' --run-a='php calc.php 10' --run-b='php calc.php 0'` |

Each tool is a one-shot CLI command and an MCP tool. Vendor code is left out by default. See the [CLI reference](docs/cli.md) for options and output.

## Try It

```bash
git clone --depth 1 https://github.com/koriym/xdebug-mcp.git && cd xdebug-mcp
composer install

./bin/xstep --break="demo/buggy.php:34" -- php demo/buggy.php
./bin/xprofile -- php demo/slow.php
./bin/xtrace -- php demo/buggy.php
```

Or ask your AI: `"Debug demo/buggy.php and find the bugs"`.

## Interactive Debugging

When you want to look around yourself, `xrepl` stops at the breakpoint and takes commands: `p` to print, `s`/`o` to step, `r` to run again from the start.

```bash
xrepl --break="demo/buggy.php:34" -- php demo/buggy.php
```

![xrepl stops at a breakpoint, prints variables, and restarts](docs/images/xrepl.gif)

## Learn More

- [CLI reference](docs/cli.md): options, JSON output, vendor filtering, xrepl commands
- [Advanced setup](docs/advanced.md): MCP server, Docker, older PHP versions
- [Troubleshooting](https://koriym.github.io/xdebug-mcp/TROUBLESHOOTING)
- [Forward Trace guide](https://koriym.github.io/xdebug-mcp/debug-guidelines/): the debugging method behind the tools
- [llms.txt](https://koriym.github.io/xdebug-mcp/llms.txt): documentation for LLMs
- [Motivation](MOTIVATION.md)

The project started as an MCP server, hence the name. The CLI is now the primary interface. For session-based step debugging over MCP, see [kpanuragh/xdebug-mcp](https://github.com/kpanuragh/xdebug-mcp).
