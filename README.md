# FreshRSS MCP extension

A [Model Context Protocol](https://modelcontextprotocol.io/) server that runs *inside* FreshRSS.
It is an ordinary PHP system extension: no sidecar or second container. An MCP
client that speaks Streamable HTTP can list the feeds, pull the unread queue, run a search, and read
one article. Feed access is read-only and scoped to the user whose API password the client was given.
The optional event service keeps its own small, account-scoped delivery database.

It answers both eras of the protocol on the one URL: revision **2026-07-28**, where every request
carries its own version and there is no handshake, and the earlier handshake revisions back to
**2024-11-05**. See [Protocol versions](#protocol-versions).

```
MCP client ──POST /api/misc.php?ext=MCP──▶ FreshRSS ──▶ FreshRSS_EntryDAO / FeedDAO / CategoryDAO
             (FreshRSS API password)         (this extension)
```

## Why an extension rather than a sidecar

* **One secret.** Requests are checked against the same API password that the Google Reader API and
  the mobile apps already use, so there is no second credential to rotate.
* **One process.** Nothing to deploy, supervise, or keep in step with FreshRSS upgrades.
* **Free multi-user scoping.** The user names itself in the credential, and the extension loads that
  user's context before touching the database.

## Requirements

* FreshRSS **1.30.4** or newer — needs `p/api/misc.php` and the `ApiMisc` hook.
* PHP 8.2 or newer (the version FreshRSS 1.30 requires).
* The FreshRSS API enabled (`api_enabled`); the extension has no other dependency.

Tested against `freshrss/freshrss:edge` (PHP 8.4) and against the released 1.30.4 auth code.

## Install

### 1. Put the code where FreshRSS looks for it

The extension must land in `extensions/xExtension-MCP`, i.e. **the folder keeps its `xExtension-` prefix**.

With Docker, either copy it into the extensions volume:

```sh
git clone https://github.com/samteezy/freshrss-mcp-extension
docker cp -a freshrss-mcp-extension/xExtension-MCP freshrss:/var/www/FreshRSS/extensions/
docker restart freshrss
```

…or bind-mount it read-only, which makes upgrades a `git pull`:

```yaml
services:
  freshrss:
    image: freshrss/freshrss:edge
    volumes:
      - data:/var/www/FreshRSS/data
      - ./xExtension-MCP:/var/www/FreshRSS/extensions/xExtension-MCP:ro
volumes:
  data:
```

A bare-metal install is the same copy into `<install>/extensions/`, followed by
`cli/access-permissions.sh` so that the web server user can read it.

### 2. Turn it on, inside FreshRSS

1. **Administration → Authentication** → tick *Enable API* (`api_enabled`). Without it
   `/api/misc.php` answers 503.
2. **Administration → Extensions** → enable **MCP**. System extensions are listed under their own
   heading; enabling one writes `extensions_enabled => ['MCP' => true]` to `data/config.php`.
3. **Settings → Profile → API** → set an **API password** for the account the agent will use. It is
   separate from the login password.

For the original read-only tools there are no further settings. Optional event delivery requires
explicit administrator configuration. If it does not
appear on the Extensions page, FreshRSS cannot read the folder — check the name (`xExtension-MCP`)
and that `metadata.json` parses.

### 3. Point a client at it

```
https://freshrss.example.net/api/misc.php?ext=MCP
```

The `PATH_INFO` form `https://freshrss.example.net/api/misc.php/MCP/` works too, for clients that
cannot keep a query string. Replies are plain `application/json`; the optional SSE stream is not
used, and the server keeps no session, so any single request can hit any worker. An `Accept` header
that rules JSON out (a client insisting on `text/event-stream`, say) gets `406` instead of a body it
said it did not want.

## Optional MCP Events (webhook delivery)

FreshRSS 1.31.1 or newer can expose the `article.created` event over MCP
Events, including to compatible ChatGPT Dots and other clients. The
existing five feed triage tools remain read-only and unchanged. An event
contains the committed article ID, feed ID, category ID and title, not
the article body. Use `get_article` for details. Feed contents and
titles remain untrusted data.

Events are disabled by default. To opt in, the server administrator
must configure the same environment variables in the PHP web process
and the scheduled FreshRSS feed refresh process:

| Variable | Purpose |
| --- | --- |
| `FRESHRSS_MCP_EVENTS_ENABLED=1` | Enable event discovery and refresh hooks. |
| `FRESHRSS_MCP_EVENTS_CALLBACK_HOSTS` | Comma-separated exact HTTPS callback hostnames approved by the administrator; no wildcard. |

Determine the callback hostname from your trusted MCP client's documented
subscription configuration and approve that exact public host before
enabling delivery. Do not add arbitrary destinations or network-internal
services. This extension uses the FreshRSS API credentials for
subscription ownership. Give the client only an account whose feeds it
should be allowed to monitor. The opt-in also requires PHP cURL and PDO
SQLite; installations lacking those prerequisites or the post-commit
hook advertise only the existing tools.

The plugin's MCP endpoint supports event discovery, subscription/refresh
and unsubscription following the
[MCP Events webhook integration](https://developers.openai.com/plugins/build/mcp-events).
Choose all new articles for the authenticated account, or filter by one
feed ID **or** category ID from `list_feeds`. A subscription is activated
only after a signed callback challenge is returned successfully. Callbacks
use HTTPS, a validated public destination, verified TLS certificates,
no redirect or outbound proxy, and Standard Webhooks signatures. Secrets
are never included in feed data or logs.

A prospective new article ID is staged before insert. The post-commit
refresh hook checks that the corresponding FreshRSS entry is visible
before it queues its event; changes to previously known articles do not
generate new events. Persistent state is stored in a private,
owner-only SQLite database under the account's extension data directory,
separate from the feed database. The callback signing secret is stored
there and should be protected like existing FreshRSS credentials.

Delivery is at-least-once within the queue's retry limits, so consumers
should deduplicate stable event IDs. Delivery is bounded to avoid
monopolizing a feed refresh. Unsuccessful transient deliveries are retried
on future refreshes with backoff, up to eight attempts. A 410 removes the
subscription, while permanent failures and exhausted retries drop the
corresponding event. Subscriptions expire after at most 24 hours unless
refreshed, and new subscriptions start at enrollment rather than backfill
old feeds. Credential changes invalidate queued delivery. This first
version does not advertise historical replay, and delivery waits for the
next scheduled refresh if a retry is due; keep the normal FreshRSS
refresh scheduler enabled. Disabling events stops queue processing.

## Credentials

`p/api/misc.php` authenticates nothing on its own, so this extension does. Accepted headers:

| Header | Value |
| --- | --- |
| `Authorization: Basic …` | `base64("<user>:<api-password>")` |
| `Authorization: Bearer …` | `<user>/<secret>` |
| `Authorization: GoogleLogin auth=…` | `<user>/<secret>`, exactly as `clientLogin` returns it |
| `Authorization: Token …` | `<user>/<secret>` |
| `X-Api-Key: …` | `<user>/<secret>` |

`<secret>` is either the API password itself, or the 40-character `Auth` token that the Google Reader
API hands out from `clientLogin` — the same value the mobile apps store. Prefer the token: it cannot
be used to sign in to the web interface, and revoking it does not disturb anything else. Both are
secrets in transit, so serve FreshRSS over TLS.

**Credentials are read verbatim.** Nothing is percent-decoded, nothing is trimmed, and a credential
holding whitespace or a control character is refused, so every secret has exactly one spelling.
`%74est` is not `test`, and a leading space is not a password. Percent-decoding first would let
whatever a proxy in front happened to do to the bytes decide which account a request belonged to.

**The account name travels in the header, never in the URL.** There is no `?user=` parameter: request
lines end up in access logs, and an account name in them is a leak that buys nothing. A secret with
no account name in it is refused for the same reason.

**A refusal is a refusal.** An account that does not exist, one with the API switched off, and a right
name with a wrong secret all get the same `401` with `WWW-Authenticate`, so the endpoint is not a list
of the accounts. Anything that goes wrong inside authentication is logged through
`Minz_Log::warning` and answered the same way: a failure to decide is a refusal.

```sh
URL='https://freshrss.example.net/api/misc.php?ext=MCP'

# 2026-07-28: no handshake, the request says everything itself
curl -s -u 'alice:secret' -H 'Content-Type: application/json' \
  -H 'MCP-Protocol-Version: 2026-07-28' -H 'Mcp-Method: server/discover' \
  -d '{"jsonrpc":"2.0","id":1,"method":"server/discover","params":{"_meta":{
        "io.modelcontextprotocol/protocolVersion":"2026-07-28",
        "io.modelcontextprotocol/clientCapabilities":{}}}}' "$URL"

# 2025-06-18 and older: open with the handshake, then ask for the tools
curl -s -u 'alice:secret' -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"curl"}}}' \
  "$URL"
```

## Protocol versions

One endpoint, both eras, chosen per request and remembered for nothing — which is how a stateless PHP
endpoint wants to work anyway:

| The request looks like | Served as |
| --- | --- |
| `params._meta` names `2026-07-28` | the handshakeless era: `server/discover`, `resultType`, cache hints |
| `MCP-Protocol-Version: 2025-11-25` … `2024-11-05` | the handshake era, under the revision named |
| nothing names a version | `2025-03-26`, the last revision before the version header existed |
| `initialize` asking for a revision this server does not speak, or for `2026-07-28` | answered with `2025-11-25`, as the handshake revisions require; the client decides whether to go on |

**The modern era.** `server/discover` answers with `supportedVersions`, `capabilities`, the server
identity under `_meta['io.modelcontextprotocol/serverInfo']`, `instructions`, and the cache fields
`ttlMs` / `cacheScope`. Every result carries `resultType: "complete"` and the same `serverInfo`, so a
client needs no prior state to know who it is talking to. `tools/list` adds `ttlMs` and `cacheScope`
(`private`, since every answer belongs to one account and every reply says `Cache-Control: no-store`).
`initialize` and `ping` are gone, as they are in the revision, and the error says what to call instead.

The transport headers a modern request mirrors from its body are checked, and must agree: a gateway may
route on `Mcp-Method` while this server acts on the body, and a difference between the two is a
security problem and not a curiosity. The checks run before the notification short-circuit too, so a
`notifications/…` message cannot smuggle a header that contradicts itself.

| Situation | Answer |
| --- | --- |
| a header is missing, or contradicts the body | `400` with `-32020` (HeaderMismatch) |
| a protocol version this server does not speak | `400` with `-32022` and `data.supported` |
| `_meta` lacks a required field, or one of them is the wrong shape | `400` with `-32602` |
| a method that does not exist | `404` with `-32601` |
| `Accept` that will not take JSON | `406` with `-32600` |
| an `id` that is not a string or a whole number | `400` with `-32600` |
| a batch, or a response object instead of a request | `400` with `-32600` |

`Mcp-Name` is decoded from the `=?base64?…?=` sentinel form before it is compared. No tool parameter
is annotated with `x-mcp-header`, so there are no `Mcp-Param-*` headers to validate.

**The handshake era.** `initialize` answers with the revision the client asked for, `ping` works, and
results carry no `resultType` — a client of that era treats an absent one as `complete`, and does not
expect to see other fields either.

**Deliberately not implemented:** the per-request SSE stream (every reply is one JSON object), the GET
stream and `Last-Event-ID` resumption that 2026-07-28 removed, protocol-level sessions and the `DELETE`
that ended them, tasks, and `subscriptions/listen`. An `Origin` allowlist is also not checked: this
endpoint is behind the FreshRSS API password and, as FreshRSS itself is, it is meant to sit behind TLS
and, ideally, not be world-readable.

## Tools

| Tool | What it gives back | Arguments |
| --- | --- | --- |
| `list_feeds` | every feed, grouped by category, with unread counts | `category` filters by name, `include_totals` adds stored counts, `include_hidden` adds hidden feeds |
| `get_unread` | the unread queue: id, title, link, feed, publication time | `feed_id` or `category_id` (not both) narrows it, plus the paging arguments below |
| `search` | the same shape, over all stored entries | `query` (required) in FreshRSS syntax, `unread_only`, plus the paging arguments |
| `get_article` | one entry as plain text | `id`, or `feed_id` + `guid` (not both); `max_chars`; `fetch_full_content` (feeds with an article CSS selector only) |
| `feed_stats` | totals plus the ten noisiest feeds | none |

Shared by `get_unread` and `search`: `limit` (default 20, max 100), `since`, `until`, `sort` (`date`
or `id`), `continuation`, `include_content`, `max_chars` (default 4000, max 20000). Bodies are left
out unless `include_content` is set — a queue is usually wide, and one article is where the text
belongs.

Every argument is type-checked and every argument a tool does not declare is refused, by name, with
the list of the ones it does take. A `limit` of `"lots"`, a `feed_id` of `12.5` and a `since` in the
year 3000 are refusals and not silent defaults, and `since` may not be later than `until`.

### Search syntax

`search` speaks FreshRSS' own syntax and the database does the matching:

| Write | Meaning |
| --- | --- |
| `two words` | both anywhere in title or body |
| `f:123`, `c:12`, `e:1639310674957894` | one feed, one category, one entry (`f:1,2` for several) |
| `L:3`, `S:1`, `L:*` | by label id, by saved-search id, any label |
| `label:name`, `search:name` | by label name, by saved-search name |
| `author:name` | the author field |
| `intitle:word`, `intext:word`, `inurl:word` | a word in the title, the body, the link |
| `#tag` | a tag |
| `date:`, `pubdate:`, `mdate:`, `userdate:` | an ISO 8601 interval: `2026-11-01`, `2026-11-01/2026-11-08`, `PT12H` |
| `( a b ) OR c` | a group, joined or nested |
| `!term` or `-term` | everything except the term |

**Nothing is quietly ignored.** FreshRSS reads the operators it knows and drops the rest, which is the
wrong failure for a tool a model drives: a `date:` it cannot parse would drop the date constraint and
return everything, looking exactly like a search that worked. So a query is checked first, and
`is:unread`, `tag:name`, `after:2026-11-01`, a bad `f:` id, an unbalanced `(` and friends come back as
a refusal naming the word and saying what to write instead.

There is deliberately no `is:unread`: FreshRSS keeps read and starred as a *state* of an entry, not as
part of a search string. Pass `unread_only: true` to `search`, or use `get_unread`.

### Paging

The `continuation` token is signed (HMAC-SHA256 over the entry key, the sort order and the account,
with a key derived from the installation salt). A token is therefore something only this server could
have issued, to this account, for this ordering: one forged or edited by hand, one from another
account and one issued for the other sort order are all refused as a tool error, and none of them
reaches the database as a value nobody checked. It is an integrity check and not a session — nothing is
stored, so a token stays valid until the entry it names is gone.

### Answers

Every tool declares an `outputSchema`, and a successful call answers with both `content` — one text
block, the JSON, which is what a model reads — and `structuredContent`, the same object already decoded
for a client that wants to check it. A tool that fails answers `isError: true` with a sentence a model
can act on, which is what the spec asks for; only protocol mistakes become JSON-RPC errors.

`feed_stats` reports `null` for a count it could not read, with the reason in `warnings`, rather than
a confident zero.

## Client configuration

Claude Code:

```sh
claude mcp add --transport http freshrss \
  'https://freshrss.example.net/api/misc.php?ext=MCP' \
  --header 'Authorization: Bearer alice/<api-password>'
```

Generic JSON config (the shape most MCP clients accept):

```json
{
  "mcpServers": {
    "freshrss": {
      "type": "http",
      "url": "https://freshrss.example.net/api/misc.php?ext=MCP",
      "headers": { "Authorization": "Bearer alice/<api-password>" }
    }
  }
}
```

Clients that only speak stdio (Claude Desktop, for instance) need a bridge such as
[`mcp-remote`](https://github.com/modelcontextprotocol/ext-apps):

```sh
npx mcp-remote 'https://freshrss.example.net/api/misc.php?ext=MCP' \
  --header 'Authorization: Bearer alice/<api-password>'
```

Suggested framing for the agent: *"`feed_stats` and `list_feeds` first, then `get_unread` a feed at a
time, and `get_article` only for the items worth reading in full."*

## Read-only, on purpose

There is no tool that marks anything read, stars it, adds a feed, or deletes anything. Triage is
useful; an agent that can silently empty an inbox is not. No MCP method writes to FreshRSS feed or article state, and the tools only ever go through
the same DAOs the web reader uses, so a client sees exactly what that user would see when logged in.
Event subscriptions write only their own optional delivery state.

## Security notes

* The API password is scoped to one user, but it does expose that user's whole archive and search to
  whoever holds it. Treat it as a credential, not as a preference.
* Give the agent its own FreshRSS user if you want to keep your starred items and read state out of
  reach — the feeds can be shared by importing the same OPML.
* Failures are logged through `Minz_Log::warning`, so they land in the FreshRSS log. Nothing that
  looks like a secret is written there: usernames appear only where FreshRSS itself would name them.
* No CSRF token and no cookie is involved: the endpoint is a plain authenticated API, and it answers
  `405` to anything but POST.
* **`fetch_full_content` is the only outbound request made by an article tool.** FreshRSS fetches the article page and extracts
  the text with the feed's article CSS selector, so it works only for feeds that have one set; any
  other feed gets a refusal that says so. The URL comes from a feed rather than from us, so it is
  checked first: `http` and `https` only, no credentials in the URL, and every address the host
  resolves to must be public — private, loopback, link-local, CGNAT, multicast and reserved ranges are
  refused, as is a NAT64 address carrying one of them, so this endpoint will not read the LAN, the
  router or a cloud metadata address on behalf of a publisher. FreshRSS then makes the request, checks
  every redirection against its own private-range rules and pins the connection to the addresses it
  checked. Two FreshRSS settings weaken that, and this check then covers only the first URL: an
  outbound proxy (FreshRSS checks the proxy's address, not the page's) and `internal_host_allowlist`.
  A host that must never be reachable this way belongs on a different network, not merely on another
  port.
* **Refusals take the same time.** An account that does not exist, or has no API password, is refused
  after the same bcrypt check a wrong password costs, so response times do not reveal which accounts
  exist.
* Replies carry `Cache-Control: no-store` and the tool catalogue advertises `cacheScope: 'private'`, so
  an intermediate cache is told the truth about content that belongs to one account.

## Development

```
xExtension-MCP/
├── metadata.json          # type: system, so it is reachable from /api/misc.php
├── extension.php          # Minz_Extension: registers the ApiMisc hook, nothing else
└── src/
    ├── Auth.php            # API password / Auth token → FreshRSS_Context::initUser()
    ├── Server.php          # JSON-RPC 2.0 routing, header checks, and the two eras' envelopes
    ├── ProtocolVersion.php # which revision one request is speaking, and what that implies
    ├── ProtocolError.php   # a JSON-RPC error, with the HTTP status that goes with it
    ├── Http.php            # HTTP primitives: body, headers, Accept, the answer
    ├── Query.php           # refuses a search string FreshRSS would have partly ignored
    ├── Continuation.php    # the signed, account- and order-bound paging cursor
    ├── UrlPolicy.php       # which URLs fetch_full_content may fetch
    ├── Events.php          # optional catalogue, subscriptions and refresh hooks
    ├── EventStore.php      # durable per-account subscription and outbox state
    ├── EventWebhook.php    # callback verification and bounded signed delivery
    └── Tools.php           # the five tools, on top of the FreshRSS DAOs
```

Syntax-check without a host PHP:

```sh
docker run --rm -v "$PWD:/w:ro" php:8.4-cli sh -c \
  'for f in /w/xExtension-MCP/extension.php /w/xExtension-MCP/src/*.php; do php -l "$f"; done'
```

The URL policy has its own harness, which needs no FreshRSS and no server: 79 cases of schemes,
literals, encodings and reserved ranges.

```sh
docker run --rm -v "$PWD:/w:ro" php:8.4-cli php /w/tests/url_policy.php
```

End-to-end checks, against any FreshRSS (they only read). A hundred and forty-four of them, both eras:
the legacy handshake and a modern `server/discover`, every header-mismatch and version-refusal path,
each tool, the Accept matrix, every credential form, the strict-credential and enumeration probes, and
forged, edited and cross-account continuation tokens.

```sh
FRSS_URL=https://freshrss.example.net FRSS_USER=alice FRSS_API_PASSWORD=secret python3 tests/smoke.py
```

Mount an extension read-only when you test it. A container that can write to the source tree will
turn a stray `echo` into a mystery bug.

### Things worth knowing before editing

* `Minz_HookType::ApiMisc` gives the extension the whole HTTP response: no controller, no user
  context, no template. `Auth::authenticate()` is what stands between the network and the account, so
  it must fail closed — and the FreshRSS context layer throws things it does not document, hence the
  broad `catch` there.
* `FreshRSS_Context::initUser($user)` is needed before any DAO call; the DAOs read the user's own
  configuration.
* Configuration objects are magic: `empty($conf->enabled)` is **wrong**, because `__isset()` only
  reports keys stored in that user's file, and defaults then look unset. Write `!$conf->enabled`, the
  way the core does.
* `json_decode(..., true)` makes `{}` and `[]` the same empty PHP array. `Http::object()` treats an
  empty array as the empty object it usually is — a request with `"params": {}` is an ordinary
  request — and only rejects a list that actually has members.
* `FreshRSS_EntryDAO::listWhere()` starts a continuation page *at* the entry named by the token, so
  ask for one row more than you return and drop the first, but only when it is the token's entry: in an
  unread queue that entry may have been read since, and is then not returned at all. With `sort: 'date'` the DAO also needs that
  entry's date as `continuation_values[0]`, which is why the token carries `id:date`.
* A `Throwable` cannot be cloned in PHP, so `FreshMcp_ProtocolError::withId()` mutates and returns
  `$this`. One error answers one request, once, which is all the chaining has to survive.
* `listWhere()` with `type: 'a'` or `'A'` consults `FreshRSS_Context::$search` for feed visibility, so
  always pass a `FreshRSS_BooleanSearch`, even an empty one.
* Anything memoised per process must be keyed by user or reset per request: `Server::serve()` calls
  `FreshMcp_Tools::reset()` because a PHP worker lives on to serve the next account.

### Event tests

The added deterministic event state and signature checks run without network
access. A separate integration fixture boots a disposable FreshRSS 1.31.1
instance, tests both protocol modes and runs the real entry hooks with
synthetic records. For example, from the checkout:

```sh
tar -cf - xExtension-MCP tests | docker run --rm -i --network none \
  --entrypoint sh freshrss/freshrss:1.31.1 -c \
  'mkdir /tmp/test && tar -xf - -C /tmp/test && cd /tmp/test && php tests/events.php && sh tests/events-integration.sh'
```

The fixture tests protocol discovery, denied callbacks, and post-commit
queuing, not a live ChatGPT connection. Test a real authorized subscription
in a non-production installation before enabling it on your main reader.

## Changelog

**Unreleased** — opt-in MCP Events webhook subscriptions for new committed articles.

**0.3.1** — fixes from a review.

* `get_article(fetch_full_content)` now actually fetches. It used to reload the stored text and
  report success; it now forces FreshRSS to fetch, refuses feeds with no article CSS selector, and
  reports a fetch that failed.
* Paging no longer skips an unread entry when the entry a token points to was marked read or purged
  between two pages.
* `initialize` asking for a revision this server does not speak is answered with `2025-11-25` instead
  of an error, as the handshake revisions require.
* `feed_id` with `category_id`, an `id` with `feed_id`/`guid`, and `arguments` sent as a list are
  refused instead of partly ignored.
* An unknown account or one with no API password costs the same bcrypt check as a wrong password, so
  timing no longer tells which accounts exist.
* The URL check reads the same DNS records FreshRSS connects to, blocks `::/96` and `64:ff9b:1::/48`,
  and judges a NAT64 address by the IPv4 address inside it.
* The request body is read only up to the size limit; `_meta` on a result is merged rather than
  replaced.
* Tests: 86 URL-policy cases; the end-to-end suite checks for gaps between pages and for each refusal
  above.

**0.3.0** — a hardening pass over the whole surface.

* Authentication fails closed and no longer distinguishes a missing account from a wrong password; an
  internal error during authentication is a refusal and not a `500`.
* Credentials are verbatim: no percent-decoding, no trimming, no whitespace or control characters, so
  `%74est` and a leading-space password are refused. `Authorization: Token …` is accepted, and the
  account name is no longer taken from the URL.
* `get_article(fetch_full_content)` fetches only `http`/`https` links whose every address is public.
* Continuation tokens are signed and bound to the account and the sort order.
* `search` refuses a query FreshRSS would have partly ignored, and `unread_only` replaces the `is:`
  operators that do not exist. The tool description now states the syntax that actually works.
* Arguments are type-checked, timestamps bounded and compared, and undeclared arguments refused.
* `Accept` is honoured (`406`), request ids are validated instead of echoed, notifications no longer
  get a result body, and header/body mirror checks apply to notifications too.
* Every tool declares an `outputSchema`, and a successful call returns `structuredContent` beside the
  text. `cacheScope` is `private`, matching `Cache-Control: no-store`, and a count that could not be
  read is `null` in `feed_stats` rather than `0`.
* Tests: 79 URL-policy cases on their own, and the end-to-end suite grew from 70 checks to 144.

**0.2.0** — both protocol eras on one endpoint: `2026-07-28` with `server/discover`, and the handshake
revisions back to `2024-11-05`.

**0.1.0** — the five read-only tools, over the FreshRSS API password.

## License

AGPL-3.0-or-later, the same as FreshRSS, since this runs inside it and uses its code.
