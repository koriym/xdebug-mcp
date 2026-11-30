# CLI Reference

Run `--help` on any tool for the full option list.

## Examples

```bash
# Trace execution
xtrace -- php script.php

# Profile performance
xprofile -- php api.php

# Debug with conditional breakpoint
xstep --break='script.php:42:$user==null' -- php script.php

# Pretty-print JSON, truncate long values, limit nesting depth
xstep --break='script.php:42' --pretty --max-value-bytes=200 --max-depth=3 -- php script.php

# Record only the named variables
xstep --break='script.php:42' --vars='$this,$items' -- php script.php

# Code coverage
xcoverage -- vendor/bin/phpunit

# Code coverage for a plain PHP script (raw mode)
xcoverage --json --raw -- php script.php

# Stack trace at breakpoint
xback --break='app.php:50' -- php app.php

# Compare variables at breakpoint with different inputs
xcompare --break='calc.php:25' --run-a='php calc.php 10' --run-b='php calc.php 0'

# Compare current code vs main branch
xcompare --break='calc.php:25' --run='php calc.php 10' --compare-with=main
```

## Output

Every tool emits JSON with a schema URL (`$schema`, or `schema` for xtrace and xprofile), so the output is machine-verifiable and self-describing. xstep, xback, and xcompare print JSON by default; xtrace, xprofile, and xcoverage print text unless `--json` is given (`xcoverage --raw --branch-coverage` always prints JSON).

```json
{
  "$schema": "https://koriym.github.io/xdebug-mcp/schemas/xstep.json",
  "breaks": [
    {
      "stack": [{"function": "calculateSum", "file": "buggy.php", "line": 22}],
      "variables": {"$a": "int: 10", "$b": "int: 5"}
    }
  ],
  "trace": { "...": "..." }
}
```

Schemas live under [schemas/](schemas/).

## Vendor Filtering

Vendor code is left out of traces, profiles, and raw coverage so the output stays on your code. Traces and raw coverage leave out the `vendor/` of the working directory, so run the tools from the project root; `xtrace` and `xcoverage --raw` say `vendor filter inactive: no vendor/ at <cwd>` on stderr when there is none. With `--source`, raw coverage uses only those paths. Traces of a container or of a PHP version other than the tool's keep vendor code. Profiles leave out every file under a `vendor/` directory. `xtrace`, `xstep`/`xrepl`, `xprofile`, `xcoverage --raw`, and `xcompare` keep selected packages with `--include-vendor="bear/*"` (or `"*/*"` for all).

## xcompare Notes

- The `--run-a`, `--run-b`, and `--run` values are executed through the shell so that quoting, redirection, and environment variables behave as users expect. Only pass trusted input to these options.
- `xcompare` defaults to `--steps=1`, since the comparison only needs the variable snapshot at the breakpoint. Pass `--steps=N` explicitly (e.g. `--steps=100`) to see how execution diverges between the two runs after the break.

## Interactive REPL (xrepl)

`xrepl` is the interactive debugger for humans. It is CLI-only.

```bash
xrepl --break="script.php:42" -- php script.php
```

Inside tmux, `--follow-pane` keeps a read-only vim in another pane on the stopped line:

```bash
tmux split-window -h "vim -R script.php"   # note the new pane's id: tmux display -p '#{pane_id}'
xrepl --follow-pane=%1 --break="script.php:42" -- php script.php
```

| Command | Description |
|---------|-------------|
| `s` | Step into function |
| `o` | Step over line |
| `out` | Step out of function |
| `c` | Continue execution |
| `p <var>` | Print variable (e.g., `p $user`) |
| `bt` | Show backtrace |
| `l` | Show current location (stack and variables) |
| `r` | Run the script again from the beginning (needs `pcntl`) |
| `q` | Quit debugger |
