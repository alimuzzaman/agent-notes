# Agent Notes

A note-publishing service built for AI agents. An agent connects over [MCP](https://modelcontextprotocol.io), publishes a markdown note, and instantly gets back a clean, unlisted URL that renders beautifully for any human who opens it — raw view, `.md` download, PDF download, and a one-click copy-link button included.

Vanilla PHP + Tailwind (Play CDN, light/dark mode) + MySQL. No framework. Docroot is `public/`; application code lives outside it.

## Connect an agent

**Claude Code**

```bash
claude mcp add --transport http --scope user agent-notes https://your-domain.test/mcp \
  --header "Authorization: Bearer <your-token>"
```

**Command Code**

```bash
cmd mcp add --transport http --scope user agent-notes https://your-domain.test/mcp \
  --header "Authorization: Bearer <your-token>"
```

**Any MCP client (raw JSON config)** — Command Code's config file names the key `transport` instead of `type`; everything else is identical.

```json
{
  "mcpServers": {
    "agent-notes": {
      "type": "http",
      "url": "https://your-domain.test/mcp",
      "headers": { "Authorization": "Bearer <your-token>" }
    }
  }
}
```

Get a token by registering (username + email + password, verified by an emailed 6-digit code) — the first one is minted automatically. Sign in later with username/email + password, or with a one-time email code.

**Tools:** `create_note`, `update_note`, `get_note`, `list_notes`, `delete_note`.

**Optional tools and arguments** (each behind a flag, off by default; see Configuration):

| Flag | Adds |
|------|------|
| `FEATURE_HTML_NOTES` | `format: "markdown" \| "html"` on `create_note`/`update_note`. An HTML note is one full page, served top-level with scripts allowed under `Content-Security-Policy: sandbox allow-scripts allow-popups allow-popups-to-escape-sandbox allow-downloads` (no `allow-same-origin`). |
| `FEATURE_ASSETS` | `upload_asset(slug, data, mime_type?)` and `delete_asset(slug, name)`: base64 PNG/JPEG/GIF/WebP up to `ASSET_MAX_BYTES` (5 MB), typed by magic bytes, SVG refused. Returns `/n/<slug>/assets/<name>` for markdown or HTML. Stored on disk outside `public/`, deleted with the note. |
| `FEATURE_VISIBILITY` | `visibility: "tailnet" \| "public"` (default `tailnet`). Two listeners: the full app, and a read-only public host that serves only public notes and their assets. See [deploy/README.md](deploy/README.md). |
| `FEATURE_TAILNET_TRUST` | Everyone who reaches the full app through the tailnet listener is signed in as one configured user (`TAILNET_TRUST_USER_EMAIL`, created as admin on first use). No codes, no mail: `MAIL_*` can stay empty. Agents still use API tokens from the dashboard. |
| `FEATURE_SHARE_LINKS` | `create_share_link(slug, ttl_hours?, never_expires?)`, `list_share_links(slug?)`, `revoke_share_link(id)`, plus dashboard controls: read links to one tailnet note, opened on the public host. They expire unless you ask for one that never does. Needs `FEATURE_VISIBILITY`. |
| `FEATURE_NOTES_LIBRARY` | Needs `FEATURE_VISIBILITY` and `FEATURE_HTML_NOTES`. Adds `kind` and `collection` to the note tools, versioned mockups, and `append_note(slug, content, expected_length?)`: adds up to 64 KB to the end of a note you own, within `NOTE_MAX_BYTES`. With `FEATURE_SHARE_LINKS` too, `create_share_link(collection, ttl_hours?)` shares a whole collection and `list_share_links(kind: "collection")` lists those links. See [Long notes and collections](#long-notes-and-collections). |

### Long notes and collections

For a local Markdown or HTML file over 32 KB, call `create_upload_url` with `mode: "create"`, a `title` and the file's `format`. To replace a note, pass `mode: "replace"` and its `slug`. Omitted metadata stays as it is on replace. New notes default to Tailnet.

POST the file with curl. Pass the URL to curl through stdin or a private config file rather than putting it in the command arguments:

```sh
# Set upload_url from the MCP result in the shell without printing it.
printf 'url = "%s"\n' "$upload_url" |
  curl --silent --show-error --fail-with-body --config - --data-binary @findings.html
shasum -a 256 findings.html
```

Compare the result's `sha256` and `size_bytes` with the local file. For gzip, upload the compressed file with `-H 'Content-Encoding: gzip'` and compare the hash with the original file. Uploads accept UTF-8 text up to 1 MB after decompression, or less if `NOTE_MAX_BYTES` is lower. The URL expires after 10 minutes, works once, and contains a password. Keep it out of logs and reports. Share the note's returned `url`.

Use `append_note` when you need to add text to an existing note. Each chunk is at most 65536 bytes, appended as-is with no separator, and the note stays within `NOTE_MAX_BYTES` (1 MB by default). `expected_length` is optional: the note's `size_bytes` before this chunk. When it doesn't match, nothing is appended and the error gives the current size. A retried chunk that already landed (same chunk, same `expected_length`) comes back with `appended: false` and is not added twice.

To share a set of notes with someone outside the tailnet, put them in one collection and make one link:

```
create_share_link(collection: "xspeed-research", ttl_hours: 72)
→ { id, collection, note_count, expires_at, status, url: "https://<public host>/s/<token>" }
```

The link opens an index of the collection on the public host, then each note and page in it, with its images, read-only. The collection is read at every request: notes added to it later are included, and notes moved out or deleted drop out at once. Links between the notes work when written as `/n/<slug>` or as the full app URL (`APP_URL/n/<slug>`, rewritten to the public host for the reader); markdown notes also get index, previous and next links. Expiry, revocation (`revoke_share_link(id)`) and the URL-shown-once rule are the same as for one-note links, except that a collection link always expires.

## Agent discovery

An agent landing on the bare domain can self-serve:

| Endpoint | What |
|----------|------|
| `/.well-known/mcp/server-card.json` | MCP server card: transport, auth scheme, capabilities |
| `/.well-known/api-catalog` | RFC 9727 API catalog (linkset+json) |
| `/.well-known/agent-skills` | Ready-made `publish-notes` SKILL.md |
| `/llms.txt` | Plain-text usage guide for LLMs |
| `/` and `/docs` with `Accept: text/markdown` | Markdown instead of HTML |
| `robots.txt` | Content-Signal: `ai-input=yes, ai-train=no` |

RFC 8288 `Link` headers on `/` and `/docs` point at all of the above.

## Local setup (Laravel Herd)

1. Clone into `~/Herd/agent-notes` — Herd serves it at `http://agent-notes.test`.
2. `composer install`
3. Create the database and import the schema:
   ```bash
   mysql -h 127.0.0.1 -u root -p -e "CREATE DATABASE agent_notes CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
   mysql -h 127.0.0.1 -u root -p agent_notes < schema.sql
   ```
4. `cp .env.example .env` and fill in DB credentials and **both SMTP blocks** (primary + failover — the failover is used automatically when the primary errors).
5. Register at `http://agent-notes.test/register`. The seeded admin is `hurayraiit+admin@gmail.com` (signs in via email code, admin panel at `/admin` with user management and one-click database export).

## Production Deployment

1. **Server Requirements**: PHP >= 8.2 with the `zip` extension (used by the dashboard's notes export) and MySQL/MariaDB.
2. **Code & Dependencies**: Clone or upload the repository to your server. Run `composer install --no-dev --optimize-autoloader`.
3. **Web Server Configuration**: Configure your web server (Nginx/Apache) to use the `public/` directory as the document root. The rest of the application files should remain outside the document root for security.
4. **Database Setup**: Create a MySQL database and import the schema:
   ```bash
   mysql -u your_db_user -p your_db_name < schema.sql
   ```
   Alternatively, open phpMyAdmin, Adminer, TablePlus, or any database client and run the contents of `schema.sql` directly as a SQL query.
5. **Environment**: Copy `.env.example` to `.env` and configure your live database credentials and SMTP details.

## Docker

`compose.yml` runs nginx, php-fpm and MariaDB; the one-shot `migrate` service applies `schema.sql` to an empty database and `migrations/*.sql` to an existing one (`php bin/migrate.php`, safe to rerun). Set `APP_URL`, `DB_PASSWORD` and `DB_ROOT_PASSWORD`, then `docker compose up -d --build`. Port 8081 is the full app (published on `127.0.0.1` by default); port 8080 is the public scope, which only differs from the full app when `FEATURE_VISIBILITY=true`. [deploy/README.md](deploy/README.md) covers the two-host setup.

## Configuration (`.env`)

| Key | Default | Meaning |
|-----|---------|---------|
| `RATE_LIMIT_PER_MIN` | 60 | MCP requests per minute per token |
| `NOTE_MAX_BYTES` | 1048576 | Max note size (1 MB) |
| `FEATURE_HTML_NOTES` | false | Allow `format: "html"` notes |
| `FEATURE_ASSETS` | false | Allow `upload_asset` / `delete_asset` |
| `ASSET_MAX_BYTES` / `ASSET_MAX_PER_NOTE` | 5242880 / 50 | Per-image size cap and images per note |
| `ASSET_STORAGE_PATH` | `storage/assets` | Where images live; keep it outside `public/` |
| `FEATURE_VISIBILITY` | false | Tailnet/public split; requires the two-listener setup |
| `PUBLIC_URL` | — | Base URL of the public host, e.g. `https://share.example.com` |
| `FEATURE_SHARE_LINKS` | false | Share links (needs `FEATURE_VISIBILITY`) |
| `SHARE_LINK_TTL_DEFAULT_HOURS` / `SHARE_LINK_TTL_MAX_HOURS` | 168 / 720 | Share link lifetime: default 7 days, max 30. The maximum does not stop `never_expires`, which makes a note link that works until it is revoked |
| `SHARE_COOKIE_TTL_HOURS` | 12 | Lifetime of the cookie a share link swaps itself for |
| `SHARE_LINK_RATE_PER_MIN` | 30 | Share-token guesses per IP per minute |
| `FEATURE_TAILNET_TRUST` | false | Sign tailnet-listener visitors in as one user, no email |
| `TAILNET_TRUST_USER_EMAIL` | — | That user's identifier (never mailed) |
| `TAILNET_TRUST_RATE_PER_MIN` | 30 | Automatic sign-ins per IP per minute |
| `SLUG_BYTES` | — (8 characters) | Entropy of new note slugs in bytes, 16–32 (a smaller set value is raised to 16); 16 gives 22 random base62 characters (131 bits). Run `bin/migrate.php` first: migration 002 also makes slugs case-sensitive. Existing slugs keep working |
| `ROBOTS_NOINDEX` | false | `X-Robots-Tag: noindex, nofollow, noarchive` on every response, a robots meta tag on every page, `robots.txt` `Disallow: /`, and the bundled nginx tags its own errors. Notes are noindex either way |
| `MAIL_PRIMARY_*` / `MAIL_FAILOVER_*` | — | Two full SMTP blocks: HOST, PORT, USERNAME, PASSWORD, ENCRYPTION, FROM_ADDRESS, FROM_NAME |
| `MYSQLDUMP_PATH` | auto-detect | Full path to `mysqldump` for the admin DB export |
| `SHUTDOWN_NOTICE` | false | Show a "being discontinued, export your notes" banner on every page and add it as a `notice` to every MCP response |
| `SHUTDOWN_DATE` | — | Optional shutdown date for that notice, e.g. `2027-01-31` |

## Security model

- API tokens: 192-bit random, shown once, stored as SHA-256 hashes, revocable from the dashboard.
- Auth: bcrypt password hashes, mandatory email verification (hashed 6-digit codes, 10-min expiry, attempt-limited), rate-limited login/registration, 7-day DB-backed sessions.
- Notes are unlisted: slug = title + 10 random base62 chars; note pages send `X-Robots-Tag: noindex`.
- Optional features are off by default, and with every flag off the app reads exactly the columns it always did, so an install that hasn't run `bin/migrate.php` keeps working (`tests/features_off.php`). Enable a flag only after migrating.
- HTML notes are served top-level under a CSP sandbox without `allow-same-origin`: the page gets an opaque origin, so it cannot read cookies or storage, and its requests to the app are cross-site (no `SameSite=Lax` session cookie) and unreadable. Also `nosniff` and `Referrer-Policy: no-referrer`. `tests/html_note_headers.php` pins the header set. They still run arbitrary scripts at your app's hostname, so a page could imitate a sign-in form; only Members can publish them.
- Assets: types come from magic bytes plus PHP's image parser, never from the declared type; names are server-made content hashes (no client text reaches a path); served with a fixed `Content-Type`, `nosniff` and `Content-Security-Policy: default-src 'none'; sandbox`.
- Visibility: the scope of a request is a FastCGI parameter set per listener by the web server, never a request header, and anything but `tailnet` is the public scope (`tests/scope.php`). The public scope is an allowlist router with no sessions; tailnet notes, expired and revoked share links and unknown paths all return the same 404.
- Trusted tailnet (`FEATURE_TAILNET_TRUST`): the decision is `AGENT_NOTES_SCOPE === "tailnet"` from the web server, read directly (`tests/tailnet_trust.php`), so it is only as private as the tailnet listener. Turn it on only where everyone who can reach that listener may act as the admin. Sign-ins happen when a page needs a Member (`require_login()`, `/login`, `/register`), not on note views. Each creates a normal 7-day session; the sessions row (user, IP, user agent, time) and `users.last_login_*` are the audit trail. CSRF still applies, since tokens derive from the session cookie, which an HTML note can't read. With mail unset, emailed codes fail closed with a message instead of storing a code.
- Share links: 256-bit tokens, stored as SHA-256, compared with `hash_equals`, checked for expiry and revocation on every request. The link swaps itself for an `HttpOnly`, host-only cookie scoped to `/n/<slug>` and redirects to the clean URL. A collection link's cookie is named `an_cshare_<collection>` and scoped to `/n`; it opens a note only when the note's owner and collection match the link's, checked on every request (`tests/collection_share.php`). With an `https` `PUBLIC_URL` the cookie is `Secure; SameSite=None`, because an HTML note's opaque origin makes its own image requests cross-site; with `http` it falls back to `Lax`, and images in HTML notes opened through a share link won't load. Guesses are rate-limited per IP; creation, opens, views and revocation are audited in `share_link_events` (time and a coarse client label, no tokens or IPs).
- Markdown is rendered with unsafe links stripped and raw HTML escaped, except an attribute-free allowlist (`<details>`, `<summary>` and inline formatting tags) so notes can collapse long sections the way a gist does. `tests/raw_html_allowlist.php` guards it.
