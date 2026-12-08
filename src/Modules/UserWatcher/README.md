# User Watcher

Keeps a detailed audit log of everything **one chosen user account** does on the
site. It is meant for an account that is handed to an automated agent, where the
people responsible for the site want a record of what the agent did.

The module is **off by default** and records nothing until a user has been
chosen. It makes no request to anything outside the site: the log lives in a
table in the site's own database.

## Setting it up

In `Atlantis > Modules > User Watcher`:

1. Choose the account from **User to watch**.
2. Tick **Enabled** and save.

The module cannot be enabled without a user. The list shows the accounts that
can edit content, so that it stays short on sites with very many subscribers or
customers. Any other account can be chosen with WP-CLI.

Or with WP-CLI:

```sh
wp atlantis module user-watcher set-user agent@example.com
wp atlantis module activate user-watcher
wp atlantis module user-watcher status
```

## How the account is recognised

The module compares the watched user's ID with WordPress's current user. It does
not matter how the account got in: a browser session, the REST API with an
application password, XML-RPC, the Abilities API, or `wp --user=<user>`.

Requests by anybody else cost a handful of hook registrations, one comparison,
and a check that the log table and the scheduled clean-up are in place, which
reads options already in memory. The hooks that do the recording are only registered once the watched
user is seen in the request, and they ignore anything that happens while a
different user is the current user.

## What is recorded

Every entry has an event, the object it happened to, the ID of the request it
happened in, a UTC time and a JSON document with the detail.

| Event | Recorded |
| ----- | -------- |
| `request` | One per request: the URL and query, method, kind of request (admin, REST, AJAX, XML-RPC, front end, login, WP-CLI), response status, IP address, user agent, referring path, how the account authenticated (cookie, or which application password), the submitted form fields or JSON body, the names of uploaded file fields, the duration and how many other entries the request produced. For WP-CLI, the command line. |
| `auth.login`, `auth.login_failed`, `auth.logout` | Logging in to the watched account, failed attempts to, and logging out. |
| `watcher.settings_changed`, `watcher.settings_deleted`, `watcher.log_cleared`, `watcher.change_refused` | A change to this module's own settings, or the log being emptied, by anybody; the entry names the user who did it. And the watched account trying to change the settings, which is refused. |
| `option.added`, `option.updated`, `option.deleted` | The option name with the value before and after. |
| `post.created`, `post.updated`, `post.deleted` | Posts of every type: pages, media, menu items, templates, revisions. An update lists each field that changed, with the value before and after. Moving a post to the trash is an update of its status. |
| `meta.added`, `meta.updated`, `meta.deleted` | Post, user, term and comment meta, with the value before and after. |
| `term.created`, `term.updated`, `term.deleted`, `term.assigned` | Terms, and the terms set on a post. |
| `comment.created`, `comment.updated`, `comment.status_changed`, `comment.deleted` | Comments. |
| `user.created`, `user.updated`, `user.deleted`, `user.role_changed`, `user.role_added`, `user.role_removed`, `user.password_reset`, `user.application_password_created`, `user.application_password_deleted` | Changes to user accounts. |
| `plugin.activated`, `plugin.deactivated`, `plugin.deleted`, `theme.switched`, `theme.deleted`, `upgrader.completed` | Plugins and themes, and installs and updates of plugins, themes, translations and core. |
| `file.uploaded` | Uploaded and sideloaded files. |
| `mail.sent`, `mail.failed` | Emails the site sent during the account's requests: recipient and subject. |
| `export.started` | A content export from `Tools > Export`. |
| `ability.executed` | An Abilities API ability being run, with its input. |

### What is left out

- **Secrets, as far as they can be recognised.** A value is replaced with
  `[redacted]` when the name it is stored or sent under looks like a secret:
  `pass`, `pwd`, `secret`, `token`, `nonce`, `salt`, `signature`, `license`,
  `credential`, `cookie`, names ending in `api_key`, `auth_key`, `private_key`,
  `access_key` and the like, and card details. This applies at any depth inside
  arrays, inside text that is itself JSON (including a value given to a WP-CLI
  flag), and to a value sent beside its name
  (a custom field's `key` and `value`, for instance). A changed password is
  reported as `password_changed`, and an application password by its name.
  A secret that sits in free text under a name that gives nothing away is
  stored like any other text: redaction goes by names, not by guessing at
  values.
- **Long text.** A piece of text over 16 KB is stored as a preview of that
  length with the full length and a SHA-1 hash of the whole. Each piece is cut
  on its own and the name of every field of a request or a value is kept (up to
  2,000 of them), so one large field does not hide the others. About 64 KB of
  text and 500 nested items are kept per value in all; past that, text keeps
  its length and hash and loses its preview, and nested lists are marked as
  left out.
- **Request bodies that are neither form fields nor JSON**, and JSON bodies over
  256 KB: the size and content type are stored instead.
- **The request of somebody who fails to log in as the watched account.** Only
  the attempt, the IP address and the user agent are stored, and at most 20
  attempts an hour. The limit is approximate: attempts made at the same moment
  can each be counted before the others are written.
- **Browser heartbeat requests** that changed nothing.
- **The content of a revision**, which repeats the post's; its length and hash
  are stored.
- **Transients, the `cron` option and the `_edit_lock` post meta**, which
  WordPress rewrites constantly as a side effect.
- **Email bodies.**

### What it cannot see

- WP-CLI commands run without `--user=<user>`. Nothing ties those to the
  account, so they are not recorded.
- Code passed to `wp eval`, which is stored as typed and cannot be checked for
  secrets.
- Work that runs later without the account being the current user, such as a
  scheduled event or a background job the account queued. A background job that
  a browser session sets off with the account's cookies, as Action Scheduler
  does from wp-admin, runs as the account and is recorded as its own request.
- Changes a plugin writes straight to its own database tables, and files saved
  with the theme or plugin file editor. The request that caused them is still
  recorded, with what was submitted.
- Network options on multisite. An entry made while another site of the network
  is switched to carries that site's `blog_id`.
- Requests that never reach WordPress, such as static files, and requests that
  the server kills before WordPress finishes.

### When the watched user is only borrowed

Some code makes another user the current user for a moment, to send them an
email in their own language for instance. If that happens to the watched user
during a request made by somebody else, anything done meanwhile is recorded,
but the request entry says who made the request and leaves out that person's
IP address and what they sent. If nothing was done meanwhile, nothing is
recorded.

## Reading the log

`Atlantis > User Watcher` lists the entries, newest first. It can be filtered by
kind of event and searched, and clicking a request ID shows everything that
happened in that one request. The screen appears once the log table exists and
stays after the module is switched off.

```sh
# The newest entries.
wp atlantis module user-watcher log

# Every option change, as JSON with the values.
wp atlantis module user-watcher log --event=option. --format=json

# Everything from one request.
wp atlantis module user-watcher log --request=<request-id> --format=json
```

## Keeping and deleting entries

Entries are kept for 90 days unless **Keep entries for** says otherwise; `0`
keeps them forever. A daily scheduled event deletes older entries, a batch at a
time, and goes on doing so after the module is switched off.

`wp atlantis module user-watcher clear` deletes every entry and leaves one
behind saying how many went. There is no button for that in the admin on
purpose.

The table is `{$wpdb->prefix}a8csp_atlantis_user_watcher_log`. Nothing removes
it: drop it by hand when the log is no longer wanted.

### How much it writes

Every change is one entry, so bulk work by the watched account writes a lot: an
import of a few thousand products can add hundreds of thousands of entries in a
day. `wp atlantis module user-watcher status` shows how many entries there are
and roughly how much space the table takes. On a large table the search on the
log screen is slow, because it reads every entry, and every view counts the
entries it matches; filtering by kind of event or by request stays quick.

## Limits worth knowing

- The account being watched cannot change the module's settings or empty the
  log while the module is on: not from the settings screen, not with WP-CLI as
  that user, and not by updating or deleting the option. The attempt is recorded
  as `watcher.change_refused`. To switch the module off, choose somebody else
  or empty the log, use a different account, or WP-CLI without `--user`.
- That is a guard against an agent doing it in passing, not against a
  determined administrator. An administrator account can still deactivate the
  Atlantis plugin, which stops the recording (the deactivation is the last
  thing recorded), act through another administrator's account after creating
  an application password for it (the creation is recorded, what follows is
  not), or change the database through a plugin. The log is only as trustworthy
  as the watched account's permissions allow.
- A change to the module's own settings by anybody else is recorded as
  `watcher.settings_changed`, and so is emptying the log.
- If the watched user is deleted, the module forgets the user and switches
  itself off, whether it was on or off at the time, so that a new account given
  the same ID is not watched by mistake.
- The log holds IP addresses and a record of one person's or agent's activity,
  and the values of meta and options before they were changed, which can
  include other people's personal data. WordPress's personal data export and
  erasure tools do not cover it. Whoever enables the module is responsible for
  that being acceptable on the site.
