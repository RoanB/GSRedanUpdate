# 09 — one.com calendar two-way sync

Goal: the club calendar (master copy in the application database,
served to members/Thunderbird by the spec/07 backend) is mirrored to
the **club mailbox's own one.com Webmail calendar** and vice versa.
The board creates and edits events in one.com Webmail — the interface
they already live in — and those flow into the database and out to
every member subscription; edits made in the admin or via the
CalDAV-editing path flow to one.com.

## Why this design (2026-12-02)

one.com Webmail's *connect external calendar* feature (the obvious
first candidate) is **read-only by design** — verified live on
staging: the connector pulls repeatedly and never sends a single
write, no matter what the server advertises (see the 2026-12-02
postmortem block in [07](07-members-calendar.md)). Two-way therefore
runs in the reverse direction: **the application is the CalDAV
client** of the one.com calendar, whose Webmail exposes a full
read-write CalDAV endpoint ("Show CalDAV url", HTTP Basic with the
mailbox login). This engine is the spec/08 (Google) architecture with
a CalDAV transport — no OAuth, no watch channels; the gcal backup was
gone from /tmp/opencode, so this was rebuilt from the spec/08 design.

## Components

| File | Class | Role |
| --- | --- | --- |
| `migration/20261202_150000_onecom_calendar_sync.php` | — | schema (below) |
| `lib/model/Onecom/Event/Map.php` | `Onecom_Event_Map` | one row per synced pair |
| `lib/model/Onecom/Calendar/Sync.php` | `Onecom_Calendar_Sync` | single state row |
| `lib/component/Calendar/Ics.php` | `Calendar_Ics` | shared VEVENT parser + UID→uuid folding (extracted from the CalDAV module) |
| `lib/component/Onecom/Calendar/Client.php` | `Onecom_Calendar_Client` | CalDAV client: PROPFIND/GET/PUT/DELETE + retry |
| `lib/component/Onecom/Calendar/Translator.php` | `Onecom_Calendar_Translator` | field mapping, all-day ±1 day, hashes |
| `lib/component/Onecom/Calendar/Sync/Engine.php` | `Onecom_Calendar_Sync_Engine` | pull/push/reconcile |
| `lib/component/Onecom/Calendar/Exception.php` | `Onecom_Calendar_Exception` | non-retryable failure |
| `app/front/module/Caldav/Sync.php` | `App\Front\Module\Caldav\Sync` | `GET /caldav-sync?token=…` |

Route: `/caldav-sync` in `app/front/config/routes.php`, dispatched to
the **CalDAV submodule** `Caldav\Sync` — the module autoloader
capitalizes only the first letter of a class name, so an underscored
class (Onecom_Sync) would need a file literally named
`Onecom_sync.php`; the project's multi-word convention is the
subdirectory form (like `Members\Calendar`).

### Immediate write kicks (2026-12-02, follow-up to the triggers)

Every write on THIS side fires the same fire-and-forget kick, so a
site-side change reaches one.com within seconds instead of waiting
for the next cron/login (one kick per request — a full-cache
collection PUT is one sync, not N):

- `Admin\Calendar`: `display_add`, `display_edit`, `display_delete`
  and the AJAX `display_visibility` (hiding arrives on one.com as a
  remote deletion, showing as a create);
- the CalDAV editing paths: `put_resource()` (Thunderbird create /
  update / full-cache push) and `delete_resource()`.

Verified live: a CalDAV PUT was on the one.com calendar **6 s later**
(without cron or login), and its DELETE was gone there within the
same window (`deleted_remote: 1`).

### Triggers (2026-12-02): cron ping + login kicks

`lib/component/Onecom/Calendar/Sync/Trigger.php`
(`Onecom_Calendar_Sync_Trigger::background()`) fires one
**fire-and-forget self-call** to `/caldav-sync?token=…` and returns
instantly — hooked into both login flows: a successful admin login
(`Login::display()` before the `/admin` redirect) and a members-gate
unlock (`Members::grant_from_secret()` before the `/members`
redirect). Design notes:

- The framework's transaction daemon is NOT running on this host
  (no monitor file, mails send inline), so a queue was not an option.
- A pure shutdown-hook + `fastcgi_finish_request` variant depends on
  the SAPI; the socket self-call works under any SAPI, and the sync
  endpoint produces no output until its final JSON, so the early
  client disconnect cannot abort the sync work.
- The engine's named lock absorbs overlapping triggers (a second
  login during a run costs nothing); socket failures are silent —
  the external cron ping stays the primary scheduler, login kicks
  only add freshness.
- Verified live: members-gate POST answered in 0.35 s with the sync
  running in the background (visible from the server's own egress IP
  in request.log).
- Log hygiene: `app/front/event/Application.php` masks `?token=…`
  alongside `?access=…` in request.log (the cron token used to be
  written in clear), and `Util_Log::safe_url` masks the `token` key
  too (which also protects password-reset links). Trigger: an
external scheduler pings the token URL every ~15 minutes (hosting cron
/ cron-job.org / uptime pinger — same contract as spec/08 REQ-010,
minus the push webhook: CalDAV has no push). Wrong/missing token →
403; unconfigured sync → 503 with the message; success → the run
counters as JSON.

## Schema

- `onecom_event_map`: `id`, `uuid`, `calendar_event_id` int NULL FK
  **ON DELETE SET NULL** (spec/08 skipped the FK; SET NULL keeps the
  project's referential-integrity standard while the NULL column stays
  the "deleted locally, remove remotely" signal), `remote_uid`,
  `remote_href`, `remote_etag`, `last_pushed_hash`, timing columns.
  Matching is by `remote_uid` (stable across href reshuffles);
  KEY on `remote_uid`.
- `onecom_calendar_sync`: `id`, `uuid`, `last_run_at`, `last_error`.
  **No lock columns**: run exclusion is the MySQL named lock
  `onecom_calendar_sync` (GET_LOCK timeout 0 → loser answers
  `skipped`), which a killed cron run drops with its connection — no
  steal window to tune (deliberately simpler than spec/08's
  lock_owner columns).
- `calendar_event.sync_source` varchar(32) NULL: `'onecom'` on every
  inbound write, NULL for local/CalDAV writes (spec/08 REQ-015).

## Run algorithm

1. **Lock**: GET_LOCK, immediate, loser → `skipped`, zero API calls.
2. **PULL**: PROPFIND Depth 1 (etag listing). Map row pins etag+href →
   skip without a fetch. Otherwise GET the item, parse every VEVENT:
   - RRULE present → per-item failure `recurring_not_supported_v1`,
     row untouched;
   - uid has no map row → if `uid_to_uuid(uid)` matches a local row,
     re-pin the map row (self-heal for a lost row); else create the
     event (`sync_source = 'onecom'`, `visible = 1`) + map row;
   - map row → apply (see conflicts), stamp `remote_etag` +
     `last_pushed_hash` of the applied fields (echo suppression).
   - Mapped uid absent from the listing → the remote deleted it →
     delete local event + map row.

   **Href shape discipline (found live):** sabre/dav lists hrefs as
   server-rooted paths (`/calendars/users/…/calendar/<uid>.ics`), so
   new pushes store `Onecom_Calendar_Client::canonical_href()` —
   the bare `<uid>.ics` filenames the first version wrote never
   matched the listing, and every run re-fetched and re-applied all
   events (`updated: 9` churn with zero real changes).
   **Operational hazard (found live):** an external calendar
   subscribed *inside* the club Webmail (the board's Google mirror
   was attached during the one.com experiments) materialises its
   events as REAL items in the same sabre collection — the pull
   would import every one of them into the public club calendar.
   The synced mailbox calendar must contain only club events;
   external subscriptions belong in a personal mailbox.
3. **PUSH**: first every map row whose local event is gone (NULL FK)
   or hidden (`visible = 0` — hidden is not published anywhere,
   spec/08 semantics) → DELETE remote + drop row (404/410 =
   already gone). Then every visible event whose field hash differs
   from `last_pushed_hash` (or has no map row) → PUT
   `<uuid>.ics`, update etag + hash. First run with "database is
   master": every visible event is pushed; remote strays were already
   imported by the pull phase as new rows (dupe cleanup is the
   admin's, spec/08 scope decision).
4. Conflicts (local drifted since the last push AND remote moved):
   **remote wins** and is counted — the board's daily driver is the
   one.com calendar, a same-window local edit loses. spec/08 used
   timestamp LWW with a Google-wins tie; CalDAV gives no reliable
   remote timestamp, so the etag movement alone decides.
5. Release lock, JSON the counters, append them to
   `tmp/log/onecom-sync.log` (with `error …` / `conflict remote-wins`
   / `pushed uid=…` lines between runs).

## Field mapping

- Timed events: UTC storage ↔ **`DTSTART;TZID=Europe/Brussels` with a
  VTIMEZONE block** (the shape one.com's own server emits). Bare
  Z-suffixed UTC was the first wire shape, but one.com's Webmail
  renders Z times ONE HOUR LATE (verified 2026-12-02: our 18:30Z
  "Ouverture de la salle" displayed as 20:30 while the mirror's
  TZID-tagged items displayed correctly — the user's Brussels setting
  notwithstanding). All 201 mapped events were re-pushed once
  (`last_pushed_hash` cleared) to convert the wire shape; the push
  hash is field-based, so a payload-shape change alone re-triggers
  nothing.
- **The ICS parser honours TZIDs** (`Calendar_Ics::parse_datetime`):
  floating values are read in their OWN named zone (one.com
  materializes `;TZID=Europe/Brussels`, but any zone is possible —
  the board's Google events could carry Europe/London), with the
  club display timezone as fallback. Previously every TZID was read
  as Brussels, which shifted non-Brussels events by their UTC
  offset.
- **All-day DTEND is exclusive on the wire, inclusive in storage**:
  outbound +1 day, inbound −1 day; a remote single-day all-day event
  (no DTEND, or DTEND == DTSTART) stores `ends_at` NULL. NOTE this
  deliberately differs from the public ICS feed (spec/07), which
  writes the inclusive end as-is: the feed is a display artefact, the
  sync is a state mirror.
- UID: outbound = the row uuid; inbound folds through
  `Calendar_Ics::uid_to_uuid()` (UUID passthrough, arbitrary UIDs →
  stable md5-folded uuid — one.com generates non-UUID local ids).
- `LAST-MODIFIED` is emitted outbound but never trusted inbound; etags
  decide. Recurring events: v1 does not model them (spec/08 scope) —
  skipped and logged per item.

## Configuration (gitignored `config/environment.php`)

```php
'onecom_caldav_url' => '…Show CalDAV url from the club mailbox Webmail…',
'onecom_caldav_username' => 'the mailbox address',
'onecom_caldav_password' => 'the mailbox password',
'onecom_sync_cron_token' => '…random, protects GET /caldav-sync…',
```

Retry policy (spec/08 REQ-012, adapted): network errors/429/5xx → 5
attempts, exponential 1/2/4/8 s; 401 fails the run with a clear
`last_error` (Basic credentials do not refresh); DELETE 404/410
counts as success.

## Known v1 limitations

- Recurrence blocked one-way (skip + per-item log), like spec/08.
- Interrupted-push duplicate window (crash between PUT and map-row
  write) — accepted, spec/08 edge case.
- Etag churn: a server that rotates etags per request makes the pull
  re-apply identical payloads every run (harmless — echo suppression
  keeps the push quiet; watch the first live runs).
- Remote TZID values are interpreted as Brussels floating time by the
  shared parser (one.com serves the club's own calendar, which is
  Brussels-based).
- No tests (skeleton-test absent, spec/06); verification is the live
  end-to-end cycle below.

## Verification checklist (live, once configured)

1. `migrate:up` (ask first per AGENTS.md), config filled.
2. `GET /caldav-sync?token=…` → counters JSON; every visible event
   has a map row; the one.com Webmail calendar shows the club events.
3. Edit one event in one.com Webmail → next run: `updated: 1`, the
   admin calendar + ICS feed carry the change.
4. Edit another event in the admin → next run: `pushed: 1`, one.com
   carries the change.
5. Delete in one.com → next run: `deleted_local: 1`; delete in the
   admin → `deleted_remote: 1`.
6. A no-op run: all counters 0, only `last_run_at` moves.

**Executed 2026-12-02 (staging), all green:**

- Run 1: `pushed: 9` (DB → one.com), spot-checked on the server side
  (same UID/times). one.com is sabre/dav; the club mailbox's webmail
  mirrors the board's Google club calendar into the same collection,
  so the first pull imported the real planning: **194 created**,
  29 recurring masters skipped (`recurring_not_supported_v1`), and
  one pushed event propagated a genuine remote deletion
  (`deleted_local: 1`, verified absent from the remote listing).
- Run 2 (after href canonicalisation): `pushed: 1` (the board's admin
  edit) + `deleted_remote: 1` (an admin delete), zero pull churn —
  both directions of the loop observed live.
- Run 3: full no-op, all counters 0.
- DB end state: 201 events, all with map rows; members page shows
  future events only. The 8 pre-sync pushed rows partially duplicate
  the mirror's own copies of the same openings — admin cleanup pending.

**Performance (same session, forced by the login triggers):** the
pull's cheap-skip loop re-hydrated every map row for every listing
item — O(n²) at ~46,000 queries and ~50 s per run. The map rows are
now indexed once before the loop (pinned by etag+href, looked up by
uid): an idle run costs **1,430 queries / ~4 s**. The 23 recurring
skip-refetches (their etags are never pinned) dominate what remains.
