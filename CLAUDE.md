# llmor-cli — architecture notes

A PHP 8.3 / Symfony Console CLI client for the llmor.com (llmonrails) API.
Buildable to a phar (Box) or a self-contained static binary (static-php-cli).

## Layout

- `bin/llmor` — entry point; locates the autoloader and runs `Application`.
- `src/Application.php` — Symfony Console app; resolves config, wires `Services`,
  registers commands. Both `Services` and `ConfigResolver` are injectable for tests.
- `src/Services.php` — tiny explicit service container (no DI component, to keep
  the static binary small). Accepts an optional `HttpClientInterface` for tests.
- `src/Config/` — `ConfigResolver` reads both the project `.llmor/.env` (walking
  up from CWD) and `~/.llmor/.env`, then layers them **per key**: home < project
  < `LLMOR_*` env vars (empty values fall back, not shadow). The session dir is
  the project `.llmor` when present, else `~/.llmor`. `EnvFile` reads/writes the
  `.env`; `Configuration` is the resolved value object.
- `src/Auth/` — `Session` (value object), `SessionStore` (`session.json`, 0600),
  `AccessTokenSigner` (pure HMAC signer), `SessionManager` (create → sign-in →
  re-auth state machine).
- `src/Client/` — `LlmorClient` signs each request, sends the configured vendor
  key as the `X-Vendor` header, and retries once on 401; `ApiResponse` normalises
  the `{data, meta}` envelope; typed exceptions in `Client/Exception/`. `requestAsync()`
  returns a `PendingRequest` — the same signed request (both paths share `options()`, so
  the bytes match) left unread, whose `pump($timeout)` advances the transfer a slice at a
  time. That path deliberately **does not** retry a 401: re-sending a POST that may already
  have been accepted would double-post a chat message.
- `src/Command/` — Symfony commands (`auth:login`, `auth:logout`, `auth:whoami`,
  `conversations:list`, `models:list`, `sync`, `apps:import`, `run`, `runs:list`,
  `runs:show`, `test`, `self-update`, `secrets:{list,set,rotate,delete}`,
  `clients:{list,sync,rotate,retire,revoke,adopt}`).
  `AbstractCommand` holds
  shared error/format helpers — including `mergeKeyValues()`, the "`--*-json` object with
  repeatable `key=value` pairs layered on top" shape `run` and `test` both take their
  structured input in; `AbstractVendorCommand` adds the client, the configured vendor
  **key** and `resolveVendorId()` (the key → numeric id step every vendor-scoped command
  needs, `models:list` included); `AbstractManifestCommand` extends *that* with manifest
  discovery/parse for the manifest-driven `sync`/`run`/`runs:*` commands, plus the
  app factories (`lockFile`, `appResolver`, `appSynchronizer`) and `renderReport()`,
  which is driven entirely by the `SyncOutcome` interface so it holds no per-kind
  knowledge (each outcome pre-formats its own `detail()`/`detailLines()` and reports its
  own `fileCounts()`; the `created`/`updated`/`unchanged` constants live on the interface,
  not on one implementor). The `RendersRun`
  trait holds the shared run-result rendering (status labels, result/console/error) reused by
  `run` (inline build) and `runs:show` (a persisted run). `self-update` talks to GitHub
  (not the llmor API, so it takes the raw `Services::$http`), downloads + checksum-verifies the
  latest `llmor.phar` release asset, and swaps it over `Phar::running()`. Because replacing the
  running phar corrupts its own lazy class loads, it prints success **before** the rename and
  `exit()`s straight after. Releases are automated by `.github/workflows/release.yml`:
  every push to `main` reads the **major.minor** from `Application::VERSION` (its patch
  digit is a placeholder), computes the next patch from existing `vMAJOR.MINOR.*` tags,
  pushes a `vX.Y.Z` tag, then builds the phar + linux binary with that version `sed`-injected
  into `Application.php` (no commit-back, so it never re-triggers itself). Bump major/minor by
  editing the const; the patch auto-resets since no tags exist for the new pair. `self-update`
  strips the leading `v` from the latest release tag and compares with `version_compare()`.
- `src/Console/` — `OutputStyle extends SymfonyStyle` is the **house style**: every
  command builds `new OutputStyle($input, $output)` (not `SymfonyStyle`) and all the
  output helpers type-hint it. It overrides the heavy renderers for a compact look —
  colored Unicode glyphs (`✓ ✗ ! ↳ ●`), borderless aligned tables (`table()`), quiet
  `kv()` blocks (replacing `definitionList()`/two-column tables), dim `note()`/`meta()`
  lines, and bold (not gray) table headers so they stay visible on any terminal theme.
  Semantic tags `<ok>/<bad>/<warn>/<muted>/<accent>` are registered on the formatter and
  degrade cleanly when undecorated. `--json` paths bypass it entirely.
- `src/Relay/` — a dependency-free Socket.IO client for the conversation relay, which is
  where live chat output actually comes from (see the chat section below).
  `RelayEndpoint` turns a conversation's `relay_url`/`relay_path` into a transport +
  host + port; `WebSocketFrame` is the RFC 6455 codec (client frames **must** be masked;
  `decode()` returns null until a whole frame has arrived, so a stream can hand over
  bytes in any sized pieces); `WebSocketHandshake` is the pure request/verify half, split
  out so the `Sec-WebSocket-Accept` derivation is testable without a network;
  `WebSocketConnection` owns the socket, reassembles fragments and answers pings, and
  never blocks without a timeout — a framing bug must not hang the CLI. `SocketIoClient`
  layers Engine.IO (`0` open, `2` ping → `3`, `4` message) over Socket.IO (`40` connect,
  `42["event",…]`) and *must* answer pings or the relay drops us mid-turn.
  `ConversationRelay` is the domain layer: `join(token)`, `poll()` → `RelayEvent`s,
  `drain()` for stragglers, `interrupt()`. Everything here is best-effort — a relay that
  will not connect costs the live preview, never the turn.
- `src/Chat/` — `ConversationSession` (create/resume + the interact calls; note every
  response carries the *whole* message list, so it keeps a watermark and
  `consumeNewMessages()` returns just the new ones); `TurnRunner` is the loop that
  advances the HTTP request and the relay together; `TurnRenderer` writes the turn, and
  owns the one genuinely subtle rule — the streamed text and the final message list are
  the *same* text, so it tracks what it already showed and `finish()` prints only the
  remainder (footer only when streamed; the whole answer when not). Model text always
  goes through `OutputFormatter::escape()`, per chunk, so a `<tag>` split across two
  chunks still cannot reassemble into live markup. `AskUserPrompter` maps
  `pending_ask_user` prompts to console questions.
- `src/Manifest/` — parses the project `llmor.scsc` (SchemaScript) into typed
  `FunctionDefinition`s and `AppDefinition`s. `ManifestLocator` walks up from CWD for
  `llmor.scsc`; `ManifestParser` lexes + parses **at the AST level only** (`Lexer` →
  `ScopeParser`, no `ImportLinker`/`SchemaEvaluator`) so the `: Function` / `: App` /
  `: Config` parent-type tag survives as the discriminator and the manifest needn't
  declare/import those types. `ManifestParser` itself only lexes, discriminates and
  dispatches; each kind is built by `Builder/{Function,App,Config}DefinitionBuilder`
  sharing a `Builder/DeclarationContext` (key/path/baseDir + the `invalid()`/`require()`/
  `resolvePath()` error vocabulary). `linkDeclarations()` then validates cross-references
  (sub-agent `[app]` targets, and a `[functions]` key that names another kind) once every
  declaration is known — before any network call. A `[functions]` key this manifest
  doesn't declare is *not* an error there: the function may exist only remotely.
  `: Config` is the odd one out: it describes nothing remote, only the CLI's local
  behaviour (`[prompt_dir]`, read by `apps:import` alone). It shares the declaration
  namespace but a manifest may declare it **once**, and `Manifest::$config` substitutes
  `ConfigDefinition`'s defaults when it is absent, so no caller branches on that.
  `ParameterTree` converts metadata nodes to JSON-shaped PHP (**maps → `stdClass`,
  lists → `list`**, so `json_encode` emits `{}` vs `[]` correctly); `NamedEntries`
  normalises the shapes SchemaScript's overloaded `{ }` can produce (`{}`, `{ one }`,
  `{ a, b }`, `{ 'a' }`, `{ [a] = {…} }`, and a bare value) — note a single block cannot
  *mix* bare names with bracket entries, which `ManifestParser::parseHint()` explains; `FileValueLoader`
  implements `@file('./path')`. Comments in `.scsc` are `//`, **not** `#`.
- `src/Manifest/Writer/` — the emitter, the mirror of `Manifest/Builder/`. `ScscEncoder`
  is the grammar vocabulary (keys, strings, numbers); `ScscBlock` accumulates indented
  lines; `ParameterEmitter` renders a JSON-shaped value and owns the **drop-propagation
  rule**; `ValueExtractor` decides which values become `@file` references;
  `AppDeclarationWriter` turns an `AppDefinition` back into its `: App { … }` declaration
  (taking the same VO `AppDefinitionBuilder` produces, which is what makes the round-trip
  test one line); `ManifestAppender` appends byte-preservingly. All pure — no HTTP, and
  no filesystem except the appender.
- `src/Import/` — the reverse of `Sync/` for one app. `RemoteAppReader` makes the two
  (memoised) reads; `RemoteAppMapper` turns the payload into an `AppDefinition` from an
  **allow-list** of fields, omitting any value that breaks a `Manifest\AppLimits` rule —
  the same constants `AppDefinitionBuilder` *rejects* on, held once because the two read
  them to opposite ends and a second copy drifts silently;
  `SubagentTargetNamer` maps `target_vendor_app_id` back to a
  declaration name (lock/`[id]` pin) or keeps the numeric form; `DeclarationNamer`
  slugifies `[name]` and guards the shared declaration namespace; `AppImporter`
  orchestrates read → map → emit → **verify** → write; `ImportPlan` is what `--dry-run`
  and the real run share.
- `src/Sync/` — `VendorResolver` maps the vendor key → numeric id; `PagedList` reads every
  page of a list endpoint; `LocalSourceCollector` walks `srcdir`; `FunctionSynchronizer`
  reconciles a function + its files with the API. `AppResolver` + `RemoteAppIndex` +
  `AppLockFile` decide which remote app a declaration means; `AppSynchronizer` reconciles
  the record, its `[parameters]` (via `ParameterMerger`), its `[functions]` links and its
  `[subagents]`; `ModelResolver` maps a model name → id; `FunctionIdResolver` maps a
  function key → id. `AppResolver::resolve()` returns its non-fatal notes on the
  `ResolvedApp` it hands back, so nothing keeps a parallel warnings map.
  `SyncResult`/`AppSyncResult` are the per-declaration outcomes, both
  implementing `SyncOutcome`. `Json` holds the `mixed`-narrowing helpers that keep PHPStan
  level 8 quiet without casts or ignores.
- `src/Secrets/` — `SecretApi` (`…/vendors/{v}/secrets`), `SecretValueResolver` (a
  declaration's `[source]` → value: env, hidden prompt, or an `[exec]` command's stdout),
  `SecretSynchronizer` + `SecretSyncResult` (a `SyncOutcome`, so `sync` renders it with no
  per-kind code).
- `src/Clients/` — `ClientApi` (`…/apps/{app}/clients[/{id}[/rotate]]`), `ClientManager`
  (adopt / mint / repair / rotate / retire / revoke for one consumer key), `ClientToken`
  (masks itself everywhere but `reveal()`), `Delivery/` (the sinks: `ExecSink`, `FileSink`,
  `TtySink`, built by `SinkFactory`). `src/Process/CommandRunner` is the `proc_open` runner
  both `[exec]` kinds share: input on **stdin only**, always a timeout.

## Function manifest (`llmor.scsc`) — `sync` / `run`

A project declares functions in `llmor.scsc` at its root:

```scsc
pjas_silicon_docs: Function {        // declaration name → function_key
  [name] = '…'  [description] = '…'  [runtime] = 'silicon'   // 'silicon' | 'graph'
  [srcdir] = './main'  [entry] = 'main.lua'
  @path('docs/')  [copy] = { '../README.md' }   // → docs/README.md in the function
}
```

- `entry` file contents → the function's single `code` field. Every **other** file under
  `srcdir` → a `VendorFunctionFile` (path relative to `srcdir`, POSIX). Non-UTF-8 files are
  skipped (content travels as a JSON string); `content_type` is omitted so the server guesses
  it. Limits mirror the server: 1 MiB/file, 8 MiB/bundle, 256 files (`Sync/FunctionLimits`).
- `[copy]` pulls files from **outside** `srcdir` into the function's file set. The value is a
  list of source paths resolved relative to the **manifest directory** (same base as `srcdir`);
  the optional `@path('dir/')` annotation gives the destination directory, and each source's
  basename is appended (`@path('docs/')` + `../README.md` → `docs/README.md`; no `@path` ⇒
  function root). `ManifestParser` resolves these into `CopyInstruction`s (validating the source
  exists); `LocalSourceCollector` reads them alongside the `srcdir` walk, so copies are ordinary
  function files — same UTF-8/limit checks, `sha256` reconciliation, and `--prune`. A copy
  destination that collides with a `srcdir` file is a `SyncException`. A function may declare
  **multiple** `[copy]` blocks, each with its own `@path` (collected as a list in
  `buildFunction`, merged by `buildCopies` over a shared dedup map so cross-block destination
  collisions still error) — this lets same-basename files (e.g. several `index.md`) land under
  distinct dirs. The `@path`-on-metadata syntax needs clancats/schemascript ≥ `d920464`.
- A `[copy]` source containing `*` or `?` is a **pattern**, expanded by `CopyPatternExpander`
  (`*`/`?` stay inside one segment, `**` crosses them; dot-entries and directories are skipped).
  A pattern contributes each match's path **relative to the pattern's fixed prefix** — the leading
  wildcard-free directory — instead of a flat `basename()`, so `./res/books/silicon/**/*.md` under
  `@path('docs/book/')` mirrors the tree (`data/dql.md` → `docs/book/data/dql.md`, the root
  `index.md` → `docs/book/index.md`) rather than colliding every `index.md` onto one destination.
  `**/` matches zero directories too, so a recursive pattern also covers files sitting directly in
  its root. A pattern matching **nothing** is a `ManifestException` (indistinguishable from a typo,
  and a silent no-op would ship a bundle missing the files it promised); a literal source still
  must exist and still contributes its basename, so explicit lists are unaffected. Both kinds feed
  the same dedup map, so a wildcard colliding with a literal is still an error.
- `sync` create-or-updates by exact `function_key` (lists with `?search=` then matches), PUTs
  only when a field/`code` differs, and mirrors files by comparing local `sha256` to the
  remote `content_hash` (`--prune` deletes orphans). `run` syncs the one function then
  `POST …/functions/{id}/build {code, arguments, config}` (build runs against persisted files,
  hence sync-first). Both resolve `LLMOR_VENDOR` (key) → numeric id via `GET /v1/vendors`.
- Endpoints: `…/v1/vendors/{vendorId}/functions[/{id}[/files[/{id}]|/build|/runs[/{runId}]]]`. List
  endpoints are **zero-indexed** (`page`, `page_size`≤200); the functions list includes `code`.
  `runs:list`/`runs:show` GET `…/functions/{id}/runs[/{runId}]` read-only (resolve the function id
  via `findFunction`, no sync); a run record carries `id, status, took, memory, result, console,
  error` (same shape `build` returns).

## App manifest (`llmor.scsc`) — `sync`

The same manifest declares apps. An app is an **installed instance of a registered app
type**: `[app_type]` (`llmor/generic`, `llmor/generic_embedded`, `llmor/oneshot`,
`llmor/autopilot`, `llmor/silicon`) names the *type* and is deliberately non-unique per
vendor, so **a record's only identity is its numeric id** — hence the lock file. The API
spells that field `app_key`, so `AppDefinition::$appType` is translated back at the
payload boundary (`AppSynchronizer::create()`) and nowhere else; the pre-rename manifest
key `[app_key]` still parses, sets `AppDefinition::$legacyTypeKey` and is reported as
deprecated by `AppSynchronizer::sync()` — which is where it rides, the manifest parse
having no warnings channel of its own.

```scsc
support_bot: App {
  [app_type] = 'llmor/generic'  // create-only server-side
  [name] = 'Support Bot'  [description] = '…'  [model] = 'GPT-4'   // all optional
  // [id] = 17                  // optional pin, overrides the lock file
  [parameters] = { @file('./prompts/support.md') prompt = ''  temperature = 0.2 }
  [functions]  = { [silicon_greeter] = {}  [weather] = { units = 'metric' } }
  [subagents]  = { [research] = { [app] = research_bot  [expose_as_tool] = true } }
}
```

- **Identity** (`AppResolver`): `[id]` pin → `llmor.lock` entry → adopt the single remote
  app with the same `[name]` + `[app_type]` → create. Adoption filters the server's
  `?search=` (a LIKE over name *or* `app_key`) down to exact matches, skips ids already
  claimed by another declaration, and prints a visible `adopted #N` line. ≥2 candidates
  is an error naming every id. App-type drift is checked against **both** the lock and
  the remote record. A locked id missing from the index means the app was deleted: warn,
  `forget()`, re-adopt or recreate.
- **`llmor.lock`** sits beside the manifest (not in the gitignored `.llmor/`), is keyed
  `vendors.<vendorKey>.apps.<declaration> = {id, app_type}` (a pre-rename `app_key`
  entry is read and rewritten in place, which is why the rename needed no `version`
  bump), and is **meant to be committed**. `AppLockFile` is read-merge-write (never truncate: a `--app x` run must
  preserve other apps *and other vendors' sections* and unknown keys), atomic (`.tmp` +
  `rename()`), `ksort`ed + pretty-printed for churn-free diffs, and flushed the moment an
  app is created — an unrecorded app is orphaned, and `DELETE` needs super-admin, so a
  failed write is fatal. `version > 1` is a hard error. A `--dry-run` constructs it
  **read-only**, which is what makes "writes nothing" hold for resolution too — dropping
  a stale entry is a write, and gating it at each call site had missed that one.
- **`PUT` is a partial update** (`UpdateEndpointScaffolding` starts from `$record->raw()`
  and only overwrites `isset` keys), so the manifest sends only what it declares;
  `embed_config`/`allowed_origins`/`conversation_expire_after` stay console-managed and
  are never echoed back. Two consequences: a field can never be *cleared* (no `null`),
  and validation runs against the merged record, so an out-of-scope field can still fail
  (hence its `ValidationErrorFormatter` label). Hints are keyed `scope.field` with a
  field-only fallback, because a rule can differ per kind (a function's `[name]` has no
  minimum length, an app's does).
- **Create** sends `{app_key, name?, description?, completion_vendor_model_id?, parameters}`
  — `app_key` being the wire name for `[app_type]` — in one `POST`: the server merges the
  declared parameters over the app type's defaults and seeds the model's runtime
  settings, so we never mirror those default tables. Sending
  `[model]` on create also side-steps that a *later* model change does not re-seed its
  runtime knobs (which is warned about).
- **`[parameters]` are overrides** (`ParameterMerger`): maps merge recursively, lists and
  scalars replace. Comparison is structural and lenient about JSON number drift (int/float
  tolerance, numeric strings) — comparing encoded strings would PUT on every run. Both
  sides go through `bag()` so an empty remote bag (`[]`) equals an empty declared one
  (`{}`). Changed dotted leaf paths are reported (`params ~2 (temperature, prompt)`).
- **`[functions]`** is a virtual write field (`{functions:{data:[{id, config}]}}`) and is
  a **full replace** when present, so: absent ⇒ never sent (console links survive);
  `{}` ⇒ unlink all; and **if any referenced key fails to resolve, the key is omitted
  entirely and the app errors** — shipping the subset that resolved would silently unlink
  a function nobody touched. Ids come from `FunctionIdResolver` (this run's results, then
  `findFunction`), never from `SyncResult::$functionId` alone (null in dry-run).
  Current links only come back via `GET /apps/{id}?resolve=functions` — the list
  endpoint's resolvers are `['creator']` only.
- **`[subagents]`** reconcile by `alias` in a **pass of their own, after every app has an
  id**, so a target may be declared later in the file. All seven fields go out on every
  write (the API requires them and stores '' for absent text), so the manifest owns them
  outright — unlike `[parameters]`. Effective tool name is `trim(tool_name) ?: alias`,
  mirrored locally to catch sibling collisions early. Orphans warn, never delete.
- `sync` passes: functions → app records (`--app` filters *writes*; resolution always
  covers every declared app, since an unselected one may be a sub-agent target) →
  sub-agents. `--dry-run` writes nothing at all, including no lock file, and reports an
  uncreatable sub-agent target as `pending` rather than an error.
- Endpoints: `…/v1/vendors/{vendorId}/apps[/{appId}[/subagents[/{id}]]]` (`PUT` **and**
  `DELETE` share the sub-agent item route), `…/v1/vendors/{vendorId}/models?type=chat_completion`.
  `models:list` reads that same endpoint through `ModelResolver::list()` (a null `type`
  for `--type all`, `ModelResolver::TYPE` otherwise), which owns the path, the paging and
  the `order=name` pin — the endpoint applies no ordering of its own, and unordered
  paging is undefined, so the command and the manifest's name→id lookup must not each
  build that read for themselves.
  A non-admin token gets `id, default, name, image, type, cost_per_1k_micros,
  cost_per_1k_formatted, prepaid, available_tokens, created_at, expires_at` — no
  `provider`/`parameters`. Expired models are still listed but rejected at generation
  time, hence the `(expired)` marker.

## App manifest — `apps:import` (the reverse direction)

`apps:import [id]` reads a remote app and appends the declaration it would have been
parsed from, then `AppLockFile::record()`s the id. The whole design serves one invariant:
**`sync --app <decl> --dry-run` must report `unchanged` immediately afterwards**, which is
why the *full* parameter bag is imported (server-seeded defaults included) rather than a
tidier subset. `AppImporter` enforces it by parsing the prospective whole manifest before
touching disk and requiring the declaration to read back as the app it describes — so a
successful import cannot leave a manifest `sync` can't read. Verification uses the
`inline` variant of the declaration (values written out literally) precisely because no
`@file` sources exist yet; the `@file`-referencing text is re-verified after they're
written.

- Extracted values land in the manifest's `[prompt_dir]` (`ConfigDefinition`, default
  `prompts`), which `ValueExtractor` receives from `ImportCommand`; the builder normalises
  it and rejects an absolute or `..` path, since the same string is both joined onto the
  manifest directory and emitted inside `@file('./…')`.
- **Emission rules, all probed against the lexer** — numbers are `-?\d+(\.\d+)?` with **no
  exponent** (`ScscEncoder::number()` spells `1e-5` out as `0.00001`, and refuses `1e100`);
  the only string escapes are `\\`, `\'` and `\"`, so `\n` is **not** an escape and a
  literal newline inside quotes is fine; a **list always gets a trailing comma** (it forces
  list shape, and without it `{ true }` reads as a block with a valueless key) while a
  **block never does** (a comma in a block body is a parse error); `{ , }` is the empty
  list, `{}` the empty object; a plain `key =` needs a leading letter (an all-digit key
  lexes as a Number, so `[0]` is required); declaration-level keys are *always* bracketed.
- **The drop-propagation rule** (`ParameterEmitter`) is the load-bearing correctness
  detail. A key like `top-k` has no spelling in the grammar and no escape hatch, so it is
  left out — safe because `[parameters]` are overrides and the declaration is a snapshot
  of the very state it was read from, making omission a *provable* no-op. That holds
  through maps (which merge) and **breaks for lists** (which replace wholesale), so a list
  that lost anything is dropped **whole**, bubbling to the nearest map entry. A too-large
  float degrades to a quoted numeric string instead, which `ParameterMerger::equals()`
  still compares equal.
- `[functions]` is all-or-nothing on import for the same reason `AppSynchronizer::resolveLinks()`
  refuses a subset; an *empty* `functions.data` omits the block too (absent = leave the
  console's links alone, `{}` = unlink everything). A sub-agent target the manifest doesn't
  declare keeps the numeric `[app] = 21` form, and a **self**-reference must, since
  `linkDeclarations()` rejects self-delegation by name.
- Names are never silently suffixed (`DeclarationNamer`): a taken name is asked about
  interactively, or reported with the `--as` to use. `ManifestAppender` only ever
  concatenates — the sole normalisation is the trailing newline run — and re-reads the
  file immediately before `rename()` so a concurrent edit is refused, not clobbered.
- The strongest tests are the round trip (`AppDeclarationWriterTest`: emit → parse → compare,
  with the lossy cases asserted as *merge-is-a-no-op*) and the two acceptance tests in
  `ImportAppCommandTest` that run `SyncCommand` over a just-imported project and assert
  `writes() === []`. Write those first when changing the emitter.

## Secrets and clients — `: Secret`, `: Client`

Two kinds of credential sit around every app, and both used to live in committed files.
**Outbound**: a function calling another system (bn_browser → bn-manager) needs its token.
**Inbound**: a consumer (pjas PHP, a script) calls an app with a llmor client token. Neither
may ever be in the manifest, the lock file or the terminal output.

```scsc
bn_manager_token: Secret {
  [name]        = 'BN_MANAGER_TOKEN'           // default: the declaration, upper-cased
  [description] = 'bn-manager client 20, read by bn_browser'
  [source]      = { [env] = 'BN_MANAGER_TOKEN' }   // or { prompt }, or { [exec] = './mint' }
}

pjas_stage: Client {
  [name] = 'pjas-stage'                         // remote name prefix → pjas-stage-2026-12
  [apps] = { [autopilot_pjas] = pjas_autopilot  [form_make_question] = 713 }
  [deliver] = {
    [exec] = { command = 'bin/secrets set stage/pjas llmor.{key} -'  cwd = '../pjas-orchestrator' }
    [file] = { path = './app.ctn.env'  line = "override :llmor.token.{key}: '{token}'" }
  }
}
```

**Secrets** are llmonrails vendor secrets: encrypted per vendor, readable only by a function's
own `secret('NAME')` (the runtime scrubs the value from output as `[secret:NAME]`), never
returned over HTTP, and every route — even listing names — needs `vendor:secrets:manage`.
Installed-function `config` is the opposite (stored and returned in plaintext), which is why a
credential belongs here and link config should carry at most a secret's *name*.

- `sync` runs a secrets pass **before** functions (they read secrets), and only when the
  manifest declares one: for a user without the permission the endpoint answers 401, which
  `LlmorClient` treats as an expired session and signs in again. Missing remotely → created
  from `[source]`; no value available → `missing` (its own `SyncOutcome` action, a warning, not
  a failure). An `[env]` value is uploaded only after the user confirms variable → secret
  (`--yes` non-interactively; otherwise `missing`), because the manifest picks the variable. Existing → only `description` is reconciled; the value is never compared (it
  can't be read) and never sent. A dry run never resolves a value. **`sync` never runs an
  `[exec]` source** — it is a command from a committed file, and `sync` is what people run on
  any checkout — so such a secret is `missing` and points at `secrets:rotate`, which shows the
  command and asks. `[env]` may not name a `LLMOR_*` variable (the CLI's own settings,
  `LLMOR_SECRET` included). Anything a user approves (a sink, a source) is printed through
  `OutputStyle::literal()`, so formatter tags, escape bytes and invisible or bidi characters
  can't hide part of it (`literalLines()` for messages that span lines). After the functions pass, every name in a synced function's `secret_schema`
  the vendor lacks is a warning (one functions-list call).
- `[value]` in a `: Secret` is a parse error on purpose. `secrets:set` reads from a hidden
  prompt or stdin (`--stdin`), never argv; `secrets:rotate` re-reads the `[source]`.
- `Configuration::env()` reads a key from the process env, then the layered `.llmor/.env`
  files (whose extra keys used to be parsed and dropped) — that's what `[env]` sources use.

**Clients** are llmonrails `VendorClient`s: one app each, `X-Vendor` + `X-VendorToken`. The
token comes back in plaintext exactly twice — `meta.full_token` on create, top-level
`full_token` on `POST …/{id}/rotate` (which kills the old one at once) — and is masked to
`****…abcd` everywhere else. There is no DELETE: switch off with `PUT active=false`, after a
rotate so the leaked value is dead even if someone switches it back on. Permission is vendor
membership only (no ACL check server-side).

- The `[apps]` **key** is the consumer's own name for the token (`{key}` in templates), so
  pjas's `:llmor.token.<key>` naming needs no app renames. A target is an app declaration
  (resolved via `[id]` pin or `llmor.lock`; never synced → error) or a numeric id.
- `llmor.lock` gains `vendors.<v>.clients.<decl> = {keys: {<key>: {id, app_id, name,
  undelivered?}}, retiring: [{id, app_id, name, key}]}` — ids and names, never tokens.
- **The invariant: no live token nobody holds.** Mint → `recordClient()` *immediately*,
  marked undelivered to every sink → deliver in order → rewrite with only the failed sinks →
  if none received it, switch it off. The CLI never keeps a token, so a repair *rotates* and
  re-delivers to **all** sinks, which keeps the sinks from disagreeing.
- Adoption (no lock entry): the single **active**, unclaimed client on the app named
  `<prefix>`, `<prefix>-YYYY-MM` or `<prefix>-YYYY-MM-N`; ≥2 → error, `clients:adopt --id`
  resolves it. `claimedClientIds()` spans every declaration, live and retiring.
- Rotation is **two-phase** by default: `clients:rotate` mints a new generation and moves the
  old client to `retiring`; `clients:retire` (rotate + switch off) runs after the consumer is
  deployed and refuses a key whose current token is undelivered or a client whose remote name
  isn't the recorded one (`--force` overrides both), and always any key's current client.
  `--now` rotates in place. `clients:revoke` is rotate + off + forget.
- Sinks: `exec` gets the token on **stdin** (`{token}` in a command is a parse error), `file`
  upserts a line whose rendered text before `{token}` is its identity, writes atomically,
  keeps the file's mode (0600 when new), resolves symlinked directories, refuses a symlink and
  **refuses a path git doesn't ignore**. No `[deliver]` → the token is shown once, only when
  stdin and stdout are a real terminal (Symfony's `isInteractive()` is true in a pipeline). Placeholders (`{key}
  {KEY} {app} {client} {declaration}`) are checked at parse time and every substituted value
  must match `[A-Za-z0-9_.-]+`; the token must match `ClientToken::PATTERN`.
- `[deliver]` makes the CLI run commands from a committed file, so it only ever runs from
  `clients:*`, after a dry pass shows exactly what will run and the user confirms (`--yes`
  non-interactively). The real pass mints only what that dry pass planned
  (`ClientManager::approvals()`), and every sink must be describable *before* a token exists.
  `sync` only *reports* client drift (missing / undelivered / retiring),
  from the lock alone.
- `apps:import` withholds the declaration text (terminal and `--json`) when a function config
  key looks like a credential, and says to move it into a `: Secret`.

## Chat (`llmor test`) — conversations and the relay

The conversation API is **flat and not vendor-scoped**; identity is the conversation
token and holding it is the credential (those actions extend `PublicConversationAction`
server-side and require no auth — we sign anyway, harmlessly).

- `POST /v1/conversations` `{vendor_app_id, vendor_channel?, parameters?}` → the record.
  Its `token` is `"{vendorAppId}-{token}"`, and it also carries `api_path`, `relay_url`
  (`https://relay.llmor.com` in prod, `http://localhost:2053` otherwise) and `relay_path`
  (`/stream`). Parameters cap at 64 KB, `vendor_channel` at 144 chars.
- `POST /v1/conversations/{token}` — interact. `{content (1..65536), stream, relay,
  async, ask_user_response?, ask_user_cancel?}`; `stream`/`relay` default **true** and
  are what make the server publish to the relay. **It blocks for the whole turn** and
  returns `{conversation, meta, data, pending_ask_user?}`.
- `GET /v1/conversations/{token}[/status]` — the same shape, or just `{status}`:
  `idle｜running｜interrupt｜waiting_for_ask_user`. A second interact while a turn is
  running is a 400 ("currently being processed"), guarded by a server-side mutex.
- `data` is the **entire** message list every time, not a delta. A message is
  `{role, creator, message, has_been_modified, created_at, function_calls:[{id,name,arguments}],
  function_response, versions, meta:{took, usage:{model:{input,output,total,source}}}}`.
  **A tool call is a pair**: an `assistant` message carrying `function_calls[]`, then a
  `role:"tool"` message whose `function_response` is that call's id and whose `message`
  is the JSON result. `role:"log"` carries runtime notices.

**Streaming is not SSE and not on the HTTP response.** The runtime publishes
`ConversationRelayMessage{type,data}` to Redis `conversation.relay:<token>`, and a Node
Socket.IO service re-emits them as `message` events (payload: a JSON *string*) into a
room named after the token. It is **websocket-transport-only** — there is no long-polling
fallback, which is why `src/Relay/` speaks raw WebSocket. A client connects, emits
`join <token>`, and reads. Types: `completion.started`, `completion_stream` (`chunk` —
note the underscore while the lifecycle events are dotted), `completion` (`content` —
sent at the end of **every** model call, streamed or not, so it *repeats* the chunks
rather than replacing them), `completion.ended`, `function_call.begin`
(`id, function_name, arguments`), `function_call.end` (`id, result`),
`function_call_iteration`, `completion.finished` (terminal; `suspended`),
`ask_user.request`/`.resolved`, `user_input`.

Consequences the code is shaped by:

- The turn's deltas and its result arrive on **two connections**, so `TurnRunner`
  alternates `PendingRequest::pump()` with `ConversationRelay::poll()`. Using the
  *synchronous* interact (not `async:true`) is deliberate: it needs no queue worker
  deployed, and its response is the authoritative final state.
- The response can overtake the last relay messages, which took the slower Redis path —
  hence `drain()` after the request completes.
- **Three sources carry the same assistant text**: the `completion_stream` chunks, the
  `completion` event that follows them, and the message list in the response. Exactly one
  may reach the screen, and getting this wrong printed every answer twice. `TurnRenderer`
  therefore tracks the current *segment* (one model call) as well as the whole turn:
  `completion` prints only when its segment streamed nothing, and `finish()` prints only
  what the turn did not already show.
- `stream`/`relay` are sent as **false** whenever no relay actually connected; asking the
  server to publish deltas nobody is listening for is pure waste.
- **Ask-user** suspends a turn instead of executing: the response comes back with
  `pending_ask_user` `[{id, type: text｜bool｜radiolist｜checklist, question, arguments}]`
  and the conversation sits in `waiting_for_ask_user` until the **whole batch** is
  answered (`{ask_user_response:[{id,result}]}`) or cancelled — a partial answer leaves
  it pending.
- `interrupt` on the relay sets a status flag the runtime checks at the top of each
  function-call iteration, so Ctrl+C stops generation **between iterations**, not
  mid-token. Say so rather than implying otherwise.
- A **sub-agent runs in its own conversation** on its own relay channel, and is not
  client-addressable; you only see the parent's `function_call.*` around it.

## Auth protocol (mirrors llmonrails `src/Auth/SessionManager.php`)

1. `POST /v1/auth/session` → `{token, secret}` (may be nested under `data`).
2. Per request: `X-AccessToken = base64(json({token, timestamp, signature}))`,
   `signature = hash_hmac('sha256', "METHOD:REQUEST_URI:TIMESTAMP", secret)`.
   `REQUEST_URI` is path **plus query string**, no host — it must match the wire
   request exactly, so `LlmorClient::buildRequestUri()` signs the same string it sends.
3. `POST /v1/auth/signin` `{identifier, secret}` (signed) upgrades to a 30-day
   signed-in session. Tokens older than 3600s are rejected server-side.
4. `401` ⇒ discard session, re-authenticate, retry once.

Vendor scoping: there are two vendor identifiers. The **key** (string) is sent
as the `X-Vendor` header — server resolves it via `vendorRepository->get($key,
'key')` (`llmonrails/src/Auth/SessionAuth.php`) and checks the user's access. The
numeric **id** is what `{vendorId}` path segments expect
(`BaseVendorAction::getAuthorizedVendorFromPayload`). `LLMOR_VENDOR` holds the
**key**; path-scoped commands still need the numeric id.

## Conventions

- PHP 8.3, `declare(strict_types=1)`, PSR-4 namespace `Llmor\Cli\`.
- Coding standard: PHP-CS-Fixer `@PSR12` + `@Symfony` (`composer cs-fix`).
- Static analysis: PHPStan level 8 (`composer stan`).
- Tests: PHPUnit; use `MockHttpClient` for HTTP, temp dirs for config/session.
  `tests/Support/` owns the shared fixtures: `TempProject` (throwaway project dir),
  `FakeLlmorApi` (scriptable API + `findCall()`/`writes()` assertions on what was sent),
  and `TestClient::forApi()` (the Configuration → Services → client bootstrap;
  `forHttp()` takes any transport, for response shapes `FakeLlmorApi` can't express —
  a chunked body, say). `FakeLlmorApi` matches the **first** route that fits, so an
  override must be registered *before* the default, not added after it.
  `FakeRelayServer` is the other half of a real `stream_socket_pair()`, so the relay is
  tested against actual bytes rather than a mock: it drives the handshake in explicit
  order (both ends are in one process, so nothing may block) and queues writes that a
  test alternates with client reads via `flush()` — which is how the partial-frame path
  gets covered. `tests/Functional/StreamingTurnTest.php` puts it together: the HTTP
  response body is a generator that publishes relay messages between its yields, so they
  are genuinely in flight while the request is open.
- `composer check` runs cs + stan + test; do this before committing.
- Never commit `.llmor/` or real credentials. **Do** commit `llmor.lock` — it binds app
  declarations to ids, so a manifest without it means different apps on another machine.
