# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.16.0] - 2026-12-01

### Added
- `xprofile` adds `top_inclusive`, the functions that take the most time including their callees. Each function in `bottlenecks` and `top_inclusive` also has `calls`, `inclusive_percentage`, and `inclusive_ms`.
- `xprofile` adds `warning` when Xdebug recorded calls out of call order, as it does with Fibers, or when the file holds several appended runs (`xdebug.profiler_append`). Only the last run is analyzed.

### Changed
- README is shorter and opens with a demo GIF. The CLI reference moved to `docs/cli.md`, and the MCP server, Docker, and legacy PHP setup moved to `docs/advanced.md`.

### Fixed
- `xrepl` command `r` stops the current run before starting again, so the code after the breakpoint does not run.
- `xprofile` `bottlenecks` reports each function's self time as a share of the total execution time. The numbers differ from earlier releases, which mixed in the time of callees.
- `xprofile` with vendor excluded keeps the time of vendor callees in the caller's time, and no longer hides functions whose names merely contain `require` or `include`.
- `xprofile` counts file inclusions (`include::`, `require::`) as internal functions, so `user_functions` and `internal_functions` change.
- `xprofile` suggests the cachegrind viewer found on `PATH` (`qcachegrind` or `kcachegrind`), or how to install one, instead of always suggesting `kcachegrind`.

## [0.15.0] - 2026-11-18

### Added
- `xrepl --follow-pane=PANE` moves the vim in that tmux pane to each stopped line and highlights it.
- `xrepl` command `r` runs the script again from the beginning with the same options.

### Fixed
- `llms.txt` and `llms-full.txt` follow the README: the Skill for Claude Code and Codex CLI, MCP for other clients, a portable `check-env` path, no `--exit-on-break`, and no php.ini that turns Xdebug on for every request. The README's "Try CLI Tools" `--compare-with` example runs against this repository's demo, and the README describes vendor filtering.
- README and `llms` docs show `xstep --vars`.
- `xrepl` opens at the first `--break` hit instead of an internal bootstrap file, prints only the session (set `XDEBUG_DEBUG=1` for the diagnostic log), and exits when the script ends before any breakpoint or input closes.
- `xrepl` no longer ends the session after an hour at the prompt.
- `docs/debug_guideline_for_ai.md` and the `demo/buggy.php` header show commands that exist, without `--exit-on-break`. The `xdebug` Skill says how to find Composer's global bin directory when it is not `~/.composer/vendor/bin`.

## [0.14.0] - 2026-11-11

### Added
- `xstep --vars=LIST` (MCP `xstep` argument `vars`) records only the listed variables in `variables` and `diff`, e.g. `--vars='$this,$items'`.

### Changed
- `xstep` leaves Composer's `$__composer_autoload_files` out of recorded variables unless `--vars` names it.
- `xstep` renders arrays and objects from Xdebug's property data instead of evaluating code in the target. Nesting stops at 3 levels unless `--max-depth` says otherwise, and an array or object lists its first 32 entries followed by an `(N total)` note. An object that refers back to itself repeats down to the depth limit. `INF` and `NAN` inside them appear as strings.

### Removed
- The unused `Koriym\XdebugMcp\Exceptions\SocketException`. Nothing threw it, and its typed class constant (PHP 8.3+) made the file unparseable on PHP 8.2, the minimum this package declares.

### Fixed
- `xstep --watch` on an array or object, including one returned by an expression such as `$o->get()`, records a change nested inside it. Changes are detected within the depth and the first 32 entries that xstep records.
- `xstep` no longer drops a whole breakpoint hit when a string variable or a variable name holds invalid UTF-8; the bad bytes are shown as `�`.
- The MCP `xstep` tool accepts `steps` given as a number; it failed with a TypeError.
- `xstep` renders private and protected properties (including a parent's) and `__class` for every object, with or without `--max-depth`. A property name shared by several classes in the hierarchy is keyed `Class::name` for the private one.
- `xstep` no longer crashes the target on a self-referencing array (it shows `[RECURSION array]`), runs on PHP 7 targets, and renders a large array without walking all of it.
- `xstep` no longer inserts spaces after `:` and `,` inside rendered string values (`http://` became `http: //`).
- `xstep` keeps rendered values valid UTF-8 when it cuts a multibyte string, writes an empty `variables` as `{}`, and shows `__class` for an object without properties.
- `xstep --help` states what several `--break` locations do: without `--steps` every hit is recorded; with `--steps` recording starts at the first hit and runs for N steps.
- `xcoverage` in PHPUnit mode (the default) counts the files of namespaced classes, which PHPUnit's clover report nests under `<package>`. They were skipped, so a namespaced project reported `0% (0/0 lines covered)`.
- `xtrace` and the breakpoint tools exclude the traced project's `vendor/`, found under the working directory as `xcoverage` does; a global install excluded its own vendor tree, so every project package filled the trace. When the working directory has no `vendor/`, `xtrace` and `xcoverage --raw` (without `--source`) say so on stderr (`vendor filter inactive: no vendor/ at <cwd>`); run the tools from the project root.
- `xcoverage --raw` passes the report through a temporary file, apart from the target's output. Output without a trailing newline (`php -r 'echo 1;'`) or rewritten by the target's output buffer no longer makes the run fail with "coverage JSON was not produced", and a target line starting with `{"$schema"` is no longer dropped.
- `xcoverage --raw` removes the `coverage_end_*` bootstrap it writes to the temp directory when a run fails, not only when it succeeds.
- `xstep`/`xrepl` accept an absolute PHP binary after `--` as the README documents; `xback` accepts one without `--php`. This also fixes `-- php -d key=value script.php`, which previously took `-d` itself as the script.
- `xback` emits the documented `xback.json` document (`stack` frames with `level`, `--depth` applied) instead of the `xstep.json` one.
- `xback` without `--break` reports the first executable line of the target script instead of an empty `stack`; the injected `auto_prepend_file` helper is stepped past so the frame is user code.
- `xback --depth` above 5 no longer gets silently capped: `DebugServer`'s internal stack-frame limit is now caller-controlled instead of a fixed constant.
- MCP `xcoverage` tool now always requests `--json` (previously returned compact text despite its description promising JSON), accepts a `raw` argument, and implies raw mode automatically when `include_vendor`/`source` (raw-mode-only options) or an inline-code script is given, instead of silently ignoring them in the default PHPUnit mode. `skills/xdebug/SKILL.md` examples corrected to include `--raw` where required.
- Cross-version targets resolve Xdebug from the target binary instead of the host: the target is probed for its own Xdebug, an extension built for the tool's PHP is never injected into a different version, and an unsatisfiable target fails with a message naming its version. Container commands no longer receive the host extension or the host-path `auto_prepend_file` helper either.
- The vendor-filter helper is kept for any target running this PHP version, including one named on `PATH` such as `php8.2`: the decision now compares the probed version rather than the binary's path, which had silently dropped the filter for same-version targets.
- A target whose Xdebug cannot be resolved is reported the same way by every tool — one line naming the target version, exit 1. `xstep` and `xback` previously printed a result document with an empty `breaks`/`stack` before dying with an uncaught fatal.
- README and skill docs: xtrace, xprofile, and xcoverage need `--json` for JSON output; the xrepl `l` command shows the current location, not source code.

## [0.13.0] - 2026-08-03

### Added
- MCP 2026-07-28 (stateless) protocol support: `server/discover`, per-request `_meta` protocol fields, `resultType`, and cache hints. Legacy `initialize` clients (2025-11-25 and earlier) remain supported.
- Protocol-level integration tests for the stateless workflows and the legacy `initialize` flow.

### Changed
- README recommends the Skill integration over the MCP server for AI coding agents.
- Consolidate the xcompare skill into `skills/xdebug/SKILL.md` (removing `.claude/skills/xcompare.md`); llms docs now cover xcompare and xrepl.

### Fixed
- Tools no longer break or analyze stale output when `XDEBUG_MODE`/`XDEBUG_CONFIG`/`XDEBUG_TRIGGER` is inherited: spawned processes pin their own Xdebug env, with a one-line notice when overriding (#94).
- Docker runs inject `-e XDEBUG_MODE=<tool mode>` so a host value leaked through compose `environment:` cannot override `-dxdebug.mode`.
- MCP requests with non-object `params` return -32602 instead of an internal error leaking file paths.
- Stateless request detection keys on the presence of `io.modelcontextprotocol/protocolVersion` only.
- `initialize` negotiates within legacy revisions only, falling back to 2025-11-25.
- The -32022 error data now matches the 2026-07-28 schema: `{supported, requested}`.
- Notifications (requests without an `id`) are never answered, per JSON-RPC 2.0.

## [0.12.0] - 2026-07-28

### Added
- `xcompare` MCP tool: compare variable states at the same breakpoint across two PHP executions (#91).
- xcoverage now defaults to a compact AI-first report (coverage percent + uncovered lines per file); `--json` keeps the schema-backed JSON (#91).

### Changed
- xcoverage: STDOUT carries only the coverage report; the target program's own output and failed PHPUnit output go to STDERR (#91).
- `tools/call` responses surface execution error messages instead of a bare "No result" (#91).
- Extract `PhpCommandParser` and `CachegrindAnalyzer` from CLI scripts into unit-testable classes (#91).
- Commit messages no longer use Conventional Commits prefixes (#91).

### Fixed
- xcompare rejects comma-separated breakpoint lists instead of silently mis-parsing them (#91).
- `findScriptIndex()` returns false for inline code (`-r`/`--run`) instead of treating the code as a script file (#91).
- Cachegrind analysis resolves Callgrind-style bare `fn=(id)` aliases instead of dropping their costs, and counts PDO static calls as database operations (#91).
- Japanese locale detection matches `ja` as a primary language tag (no more `Azerbaijani` false positive), with POSIX priority order (LC_ALL → LC_MESSAGES → LANG) and macOS AppleLanguages fallback (#91).
- `DbgpXml::sanitize()` preserves U+007F, consistent with `isXmlCharacter()` (#91).
- xcoverage exits non-zero when the coverage payload is missing or corrupt instead of inheriting the target's exit status (#91).
- Cross-platform `claude` CLI detection via PATH lookup instead of a hard-coded macOS path (#91).

## [0.11.1] - 2026-07-03

### Added
- DebugServer supports concurrent sessions: falls back to an OS-assigned ephemeral port when the configured port (9004) is already in use, and cleanup now only targets its own child process instead of every session sharing a session key (#89).
- xstep JSON output includes `debug_port` (always) and `requested_port` (only when a fallback occurred), so JSON-only callers can detect a port fallback (#90).

### Changed
- Cachegrind profile parsing now streams the file in a single pass instead of loading it whole, reducing memory use on large profiles (#89).

### Fixed
- DebugServer no longer silently discards session failures (listener-bind, connection, spawn errors); they now propagate with a non-zero exit and a stderr message (#89).
- Conditional breakpoints are sent DBGp-encoded instead of as unescaped source on the command line, fixing a silent parse error for conditions containing spaces (#89).
- A read failure mid-DBGp-frame no longer desyncs subsequent reads (#89).
- `setBreakpoint()` throws `BreakpointException` on an empty response instead of recording a breakpoint that was never actually set (#89).
- The MCP stdin loop no longer wedges on a single malformed line; each line is now parsed independently (#89).
- Non-UTF-8 bytes in tool output no longer break MCP response encoding (#89).
- CompareRunner removes its temporary git worktree on a fatal error, not only on normal return or a thrown exception (#89).

## [0.11.0] - 2026-06-27

### Changed
- xstep step-recording JSON is slimmed (~30% smaller, no information loss): per-step `location`/`function` are dropped (read them from `stack[0]`), the shared `breakpoint` is emitted once at the top level instead of on every step, and `variables` is omitted on diff frames (recoverable from `diff`) (#86).
- xprofile `time_ms`/`memory_mb` are now real measurements parsed from the cachegrind `summary:` line (via the `events:` header) instead of heuristic estimates (#87).
- xprofile `bottlenecks` is now a structured array `[{function, percentage, time_ms}]` instead of preformatted strings, so it can be filtered/sorted programmatically (#87).
- Output format details now live in the JSON schemas; the xdebug skill and MCP tool descriptions defer to them instead of restating the shape (#86, #87).

### Fixed
- xprofile per-function cost summed the line number instead of the Time column, making bottleneck percentages meaningless; costs are now time-based and the bottleneck `time_ms` values sum to the reported total (#87).

### Removed
- Dead `XdebugProfiler` class and unused `ProfileStatistics`/`ProfileAnalysis` DTOs — never instantiated; both the CLI and MCP paths go through `bin/xprofile` (#88).

## [0.10.2] - 2026-06-15

### Added
- xcoverage raw mode now supports collecting coverage for inline PHP passed via `-r`/`--run` (#83).
- xprofile JSON mode supports profiling inline PHP via `-r`/`--run` (#83).

### Fixed
- Inline code handling preserves `__LINE__` and leading `declare(strict_types=1)` (#83).
- `--branch-coverage` is rejected for PHP inline code with a clear error message (#83).
- Safer git worktree creation and cleanup in xcompare with improved failure recovery (#84).
- xcompare diff output is now deterministic with consistent ordering (#84).
- CLI error messages on runtime failures are now concise without stack traces (#84).

## [0.10.1] - 2026-05-21

### Added
- Add `AGENTS.md` contributor guidance, including public output hygiene for
  PRs, issues, release notes, docs, and examples (#82).

### Changed
- Align CLI help, bin documentation, troubleshooting examples, and the internal
  JSON regression script with the current `x*` command set (#82).
- Stop publishing `bin/test-json` as a Composer bin command; it remains an
  internal regression script (#82).

### Fixed
- Apply shared vendor filtering across trace, step, profile analysis, and raw
  coverage paths so `--include-vendor` behavior matches the CLI help (#82).
- Update profile schema validation references to the current `xprofile.json`
  schema (#82).

## [0.10.0] - 2026-05-08

### Added
- xcoverage / xback: `--cwd`, `--php` to support running against external
  projects without changing directory (#80).
- xcoverage: `--source=PATH[,...]` to restrict raw-mode coverage; mutually
  exclusive with `--include-vendor` (#80).

### Fixed
- DBGp XML sanitization: strip invalid numeric character references
  (`&#0;`, `&#x0;`, surrogates, beyond `U+10FFFF`) (#81).
- xback: `--php` override now reaches `DebugServer` (#80).

## [0.9.0] - 2026-04-30

### Added
- **xstep JSON ergonomics** (#74):
  - `--pretty` for indented JSON output
  - `--max-value-bytes=N` to truncate long string values (UTF-8 safe via `mb_strcut`)
  - `--max-depth=N` to cap nested array/object rendering
  - `function` and `stack` context attached to each break
  - Scalar before/after `diff` and shallow key diffs between consecutive snapshots
  - `breakpoint.id` / `breakpoint.label` attached to each break
  - `recording_type` field (`full` | `diff`) documented in `docs/schemas/xstep.json`
- **xcompare**: Compare variable states at breakpoint across two different executions
  - Runs xstep twice with different commands/inputs
  - Computes diff: changed, unchanged, only_in_a, only_in_b
  - Provides analysis_hints for AI-readable summary
  - JSON schema: `docs/schemas/xcompare.json`
  - Use case: Debug edge cases by comparing normal vs problematic inputs
  - `--compare-with=REF` mode to compare current code vs another git branch/commit
    - `xcompare --break=file.php:25 --run="php test.php" --compare-with=main`
    - Automatically creates temporary worktree, runs comparison, cleans up
- **`composer demo`** (#76): runs every CLI tool documented in the README against
  the bundled `demo/` scripts and reports PASS/FAIL. Smoke test for users and CI.
- **`bin/xrepl` and `bin/xcompare` exposed via `composer global require`** (#76):
  both shipped in `bin/` but were missing from `composer.json`'s `bin` array.

### Changed
- **BREAKING — Drop PHP 8.1 support** (#75): minimum PHP version is now `^8.2`.
  - Upgrade to PHPUnit 11 (`^11.0`), migrate test attributes (`#[DataProvider]`
    static providers, removed `expectDeprecation*`, `assertObjectHasAttribute`).
  - Remove `composer audit ignore` entries no longer needed under 8.2+.
  - CI matrix runs on PHP 8.2 / 8.3 / 8.4 / 8.5.

### Fixed
- **README CLI examples** (#76):
  - Drop the broken `--exit-on-break` flag from `xstep` examples (the parser
    silently dropped it; default JSON mode already exits after recording).
  - Interactive REPL section now invokes `xrepl` (not `xstep`).
  - `xcoverage --raw` is required for plain PHP scripts; the previous example
    failed with "Class coverage cannot be found" because the default PHPUnit
    mode interpreted the script path as a test class.
  - Replace hard-coded `~/.composer/vendor/bin/check-env` path with
    `composer global config bin-dir`-based lookup so it works under XDG.
- Document `--pretty` / `--max-value-bytes` / `--max-depth` in README CLI Usage.
- Stale `php8.1` references in `profiler/examples/basic-usage.md` and
  `src/McpServer.php` example messages updated to `php8.2`.

## [0.8.0] - 2026-01-30

### Added
- **xstep --watch**: Expression-based step filtering for efficient loop debugging
  - `--watch=EXPR` evaluates PHP expressions at each step, records only when value changes
  - Multiple watches supported: `--watch="$i" --watch="count($items)"`
  - Detects array/object internal mutations via content hashing
  - Handles scope transitions (`initial`, `changed`, `out_of_scope`)
  - JSON schema updated (`docs/schemas/xstep.json`) with `watches` field

### Changed
- **Coding Standards**: Enforce Doctrine Coding Standard 13 strict rules
  - Enable `EarlyExit` rule: all `else` blocks converted to early return pattern
  - Enable `PropertyTypeHint.MissingNativeTypeHint`
  - Enable `ReturnTypeHint.MissingNativeTypeHint`
  - Enable `PropertyTypeHint.MissingAnyTypeHint`

### Fixed
- Prevent duplicate JSON output in step recording

## [0.7.1] - 2026-01-16

### Added
- **MCP Tool Search Optimization**: Add server-level `instructions` field to initialize response
  - Helps Claude Code's Tool Search feature find Xdebug tools when dynamically loading
  - Keywords: PHP debugging, profiling, coverage, tracing
- **Documentation**: Add "Skills vs MCP Tools: Dual Interface Design" section to CLAUDE.md
  - Explains difference between user-initiated Skills (`/xtrace`) and AI-initiated MCP Tools
  - Documents Tool Search optimization behavior

## [0.7.0] - 2026-01-11

### Changed
- **xcoverage**: PHPUnit mode is now the default
  - Uses `--coverage-clover` for stable PHPUnit version compatibility
  - Respects `@codeCoverageIgnore` annotations and `phpunit.xml` settings
  - No php-code-coverage dependency (parses clover XML directly)

### Added
- **xcoverage**: `--raw` option for original Xdebug direct coverage behavior
  - Use for non-PHPUnit projects or when annotation support is not needed
  - `--branch-coverage` and `--include-vendor` work in raw mode only

## [0.6.1] - 2026-01-11

### Added
- **Plugin Marketplace**: Full plugin marketplace support with `marketplace.json`
  - Install via: `/plugin marketplace add koriym/xdebug-mcp` then `/plugin install xdebug@xdebug-mcp`

### Fixed
- **Plugin Discovery**: Add `skills` field to `plugin.json` for skill registration
- **README**: Add complete installation and usage instructions

## [0.6.0] - 2026-01-11

### Added
- **Claude Code Plugin**: Plugin marketplace support (`.claude-plugin/plugin.json`)
  - Install via: `/plugin marketplace add koriym/xdebug-mcp`

### Changed
- **Token Optimization**: Reduce xcoverage output by 89% using range notation
- **Key Naming**: Improve readability (`user_functions`, `db_queries`)
- **README**: Update for plugin-first approach, add "Why xdebug-mcp?" section

### Fixed
- **Schema**: Support cross-platform path regex (Windows/Unix)

## [0.3.2] - 2025-11-03

### Fixed
- **Standalone Execution Support**: Fixed MCP server to work when invoked from any working directory ([#27](https://github.com/koriym/xdebug-mcp/issues/27))
  - Replaced relative paths (`./bin/*`) with absolute paths using `dirname(__DIR__)`
  - Enables Claude Code to invoke xdebug-mcp tools regardless of current working directory
  - All MCP tools (x-trace, x-debug, x-profile, x-coverage) now work standalone
- **Profiler Filename Placeholder**: Fixed cachegrind output filename to display actual process ID ([#28](https://github.com/koriym/xdebug-mcp/issues/28))
  - Changed placeholder from `%s` (script name) to `%p` (process ID) in profiler_output_name
  - Output now shows `/tmp/cachegrind.out.12345` instead of `/tmp/cachegrind.out.%s`
  - Makes profile files easy to identify and use with analysis tools
- **JSON Output Parsing**: Fixed `xdebug-profile --json` to suppress script output for clean JSON ([#28](https://github.com/koriym/xdebug-mcp/issues/28))
  - Script stdout/stderr now automatically suppressed in JSON mode
  - Enables clean piping to jq: `... | jq '.["🎯 bottleneck_functions"]'`
  - Human-readable mode unchanged (still shows script output)
- **Windows Compatibility**: Cross-platform output suppression in JSON mode
  - Detect platform using `PHP_OS_FAMILY`
  - Use 'NUL' on Windows, '/dev/null' on Unix for output redirection
  - Fixes `xdebug-profile --json` to work on Windows systems

## [0.3.1] - 2025-09-24

### Fixed
- Escape special glob characters in trace_output_name pattern
- Improve error messages for trace file detection

### Changed
- Remove obsolete skipped tests
- Clean up test suite

## [0.3.0] - 2025-01-02

### Added
- **AI-Optimized Help Documentation**: Comprehensive `--help` output for all xdebug tools with AI-first design philosophy

### Fixed
- **MCP Tool Security**: Added proper shell escaping with `escapeshellarg()` to prevent command injection
- **Claude Code Compatibility**: Fixed x-coverage MCP tool not responding in interface
- **Argument Parsing**: Improved handling of quotes and spaces in MCP tool arguments
- **Default Behavior**: x-coverage now defaults to `php vendor/bin/phpunit --no-coverage` when no arguments provided

### Enhanced
- **xdebug-coverage**: AI-optimized JSON output with PHPUnit integration and automatic `--no-coverage` flag
- **xdebug-debug**: Non-invasive debugging with JSON output for AI consumption
- **xdebug-trace**: Runtime execution analysis as alternative to static code analysis
- **xdebug-profile**: Precision performance metrics with microsecond timing
- **MCP Tools**: All 4 slash commands (x-trace, x-debug, x-profile, x-coverage) now work reliably in Claude Code

### Security
- Fixed shell injection vulnerability in x-coverage tool
- Added comprehensive argument validation across all MCP tools

### Documentation
- Updated README.md with AI-first design philosophy
- Enhanced PACKAGE_USAGE.md with tool usage guidance

## [0.2.1] - 2025-08-31

### Added
- **Unified Trace Analysis System**: New comprehensive trace analysis infrastructure
  - Added `xdebug-analyze` unified CLI tool for all trace analysis needs
  - Support for multiple analysis modes: summary, comparison, bottlenecks extraction, function search
  - Emoji-prefixed JSON output for enhanced AI readability and navigation
  - Context-aware analysis with `--context` option for self-explanatory debugging data
- **Advanced Profiler Integration**: Complete profiler directory structure
  - `TraceAnalyzer.php` and `TraceUtils.php` for large file processing (>10MB)
  - Comprehensive bin tools: `trace-analyze`, `trace-bottlenecks`, `trace-compare`, `trace-summary`
  - AI integration strategy and architecture documentation
  - JSON schema for trace analysis standardization
- **AI-Optimized Debugging Workflow**: Strategic integration planning
  - `INTEGRATION_PLAN.md` with phased implementation roadmap
  - Navigation tools for large trace file analysis
  - AI-driven performance bottleneck identification
  - Self-contained analysis data with contextual metadata

### Enhanced
- **Trace Analysis Capabilities**: Multi-mode analysis support
  - Executive summary generation for quick insights
  - Performance comparison between trace files
  - Targeted bottleneck extraction with configurable limits
  - Function search and call pattern analysis
- **Documentation**: Complete profiler architecture documentation
  - AI integration strategy and technical implementation details
  - Usage examples and workflow guidelines
  - Schema validation and output standardization

## [0.2.0] - 2025-08-30

### Added
- **Dynamic Vendor Filtering System**: Intelligent vendor package inclusion/exclusion
  - CLI `--include-vendor` option with pattern matching support using `fnmatch()`
  - Support for specific packages (`bear/resource,ray/di`), wildcards (`bear/*`), and full inclusion (`*/*`)
  - Integration with MCP tools via `include_vendor` parameter for AI-driven filtering
  - Robust CLI argument parsing using `getopt()` instead of manual parsing
  - Backward compatibility with default vendor exclusion behavior
- **Ultra-Simple Coverage Tool**: New 25-line `xdebug-coverage` implementation
  - Native Xdebug format output with JSON schema validation
  - Automatic vendor/ and tests/ directory filtering using `xdebug_set_filter()`
  - Works with any PHP script, not just PHPUnit
  - Clean JSON output with comprehensive schema documentation

### Changed
- **Enhanced Vendor Filtering**: Replaced environment variable-based filtering with advanced CLI argument system
- **CLI Tool Consistency**: Standardized argument handling across all tools with `--` separator support
- **Slide Presentation Completion**: Finalized "Forward Trace Revolution" presentation
  - Removed framework-specific examples (Laravel/Pest) for universal focus
  - Enhanced AI Code Quality messaging beyond "Tests Pass"
  - Streamlined coverage tool advantages to core value propositions
- **Documentation Improvements**: Fixed broken links and updated tool references
  - Fixed `docs/index.html` broken links pointing to non-existent directories
  - Updated all `test-coverage` references to `xdebug-coverage` in CLAUDE.md
  - Enhanced JSON schema documentation with xdebug.org links

### Removed  
- Environment variable-based vendor filtering (`XDEBUG_MCP_DISABLE_VENDOR_FILTER`)
- Redundant test methods for simplified tools
- "Test framework independent" obvious advantage from coverage tool messaging

### Fixed
- Command injection vulnerabilities through proper argument escaping
- Tool reliability issues by using PHP_BINARY instead of shell execution
- Test suite alignment with simplified tool implementations

## [0.1.0] - 2025-08-26

### Added
- **JSON Schema Support for AI-Optimized Debugging**
  - Added `--json` flag to `xdebug-debug` CLI for structured output
  - Implemented JSON output with trace metadata: `trace_file`, `lines`, `size`, `command`
  - Created comprehensive JSON Schema (draft-07) with AI guidance links
  - Added GitHub Pages publication for documentation

- **AI Debugging Integration**
  - Published AI debugging principles to `docs/ai-debugging-with-debugger.md`
  - Created practical AI analysis guidelines in `docs/debug_guideline_for_ai.md`
  - Integrated file size-based AI reading strategies (small/medium/large files)
  - Added Xdebug trace format documentation for AI systems

- **Documentation Enhancements**
  - Added "From Guesswork to Evidence" narrative with Var_Dump Age vs AI-Native Age comparison
  - Enhanced README with debugging evolution examples
  - Created comprehensive debugging workflow documentation
  - Added JSON debugging integration guidelines

- **Quality Improvements**
  - Implemented command argument escaping with `escapeshellarg()` for security
  - Added URL validation GitHub Actions workflow
  - Created versioned JSON schema with proper validation
  - Enhanced error handling and input validation

### Security
- Command arguments are now properly escaped to prevent shell injection
- JSON output uses secure string handling

### Infrastructure
- Added GitHub Actions workflow for documentation URL validation
- Enhanced CI pipeline with link checking capabilities
- Improved schema validation and documentation integrity

---

## About This Release

This initial release introduces revolutionary AI-powered PHP debugging capabilities that eliminate the need for traditional `var_dump()` debugging. The JSON Schema support enables AI assistants to perform evidence-based debugging analysis using actual runtime data from Xdebug traces.

### Key Innovation
- **Evidence-Based Debugging**: Move from guesswork-driven to technology-driven debugging
- **AI Integration**: Native support for AI analysis of execution traces
- **Non-Invasive**: Zero source code modification required
- **Comprehensive**: Full execution visibility with conditional breakpoints

### Next Steps
- Gather user feedback on AI debugging workflows
- Expand JSON support to additional Xdebug tools
- Enhance AI analysis capabilities based on real-world usage
- Build community around modern PHP debugging practices

[0.8.0]: https://github.com/koriym/xdebug-mcp/releases/tag/v0.8.0
[0.7.1]: https://github.com/koriym/xdebug-mcp/releases/tag/v0.7.1
[0.7.0]: https://github.com/koriym/xdebug-mcp/releases/tag/v0.7.0
[0.6.1]: https://github.com/koriym/xdebug-mcp/releases/tag/v0.6.1
[0.6.0]: https://github.com/koriym/xdebug-mcp/releases/tag/v0.6.0
[0.3.2]: https://github.com/koriym/xdebug-mcp/releases/tag/v0.3.2
[0.3.1]: https://github.com/koriym/xdebug-mcp/releases/tag/v0.3.1
[0.3.0]: https://github.com/koriym/xdebug-mcp/releases/tag/v0.3.0
[0.2.1]: https://github.com/koriym/xdebug-mcp/releases/tag/v0.2.1
[0.2.0]: https://github.com/koriym/xdebug-mcp/releases/tag/v0.2.0
[0.1.0]: https://github.com/koriym/xdebug-mcp/releases/tag/v0.1.0
