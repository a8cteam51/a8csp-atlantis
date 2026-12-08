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

Requests by anybody else cost a handful of hook registrations and one
comparison. The hooks that do the recording are only registered once the watched
user is seen in the request, and they ignore anything that happens while a
different user is the current user.

## What is recorded

Every entry has an event, the object it happened to, the ID of the request it
happened in, a UTC time and a JSON document with the detail.

| Event | Recorded |
| ----- | -------- |
| `request` | One per request: the URL and query, method, kind of request (admin, REST, AJAX, XML-RPC, front end, login, WP-CLI), response status, IP address, user agent, referring path, how the account authenticated (cookie, or which application password), the submitted form fields or JSON body, the names of uploaded file fields, the duration and how many other entries the request produced. For WP-CLI, the command line. |
| `auth.login`, `auth.login_failed`, `auth.logout` | Logging in to the watched account, failed attempts to, and logging out. |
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

- **Secrets.** A value is replaced with `[redacted]` when its option name, meta
  key, form field or array key looks like a secret (`pass`, `pwd`, `secret`,
  `token`, `nonce`, `authorization`, `cookie`, `api_key`, `private_key`,
  `consumer_key`, `license_key`, `credential`, card details). This applies at
  any depth inside arrays. Passwords are never stored: a changed password is
  reported as `password_changed`, and an application password by its name.
- **Large values.** A value over 16 KB once encoded is stored as a preview of
  that length, with the full length and a SHA-1 hash.
- **Request bodies that are neither form fields nor JSON**, and bodies over
  256 KB: the size and content type are stored instead.
- **Transients, the `cron` option and the `_edit_lock` post meta**, which
  WordPress rewrites constantly as a side effect.
- **Email bodies.**

### What it cannot see

- Work that runs later without the account being the current user, such as a
  scheduled event or a background job the account queued.
- Changes a plugin writes straight to its own database tables. The request that
  caused them is still recorded, with what was submitted.
- Network options on multisite.
- Requests that never reach WordPress, such as static files.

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
keeps them forever. Old entries are deleted at most once a day, at the end of a
request by the watched account. Nothing is deleted while the module is off.

`wp atlantis module user-watcher clear` deletes every entry. There is no button
for that in the admin on purpose.

The table is `{$wpdb->prefix}a8csp_atlantis_user_watcher_log`.

## Limits worth knowing

- The log is only as trustworthy as the watched account's permissions allow. An
  administrator can switch the module off (where the site lets them manage
  Atlantis) or change the database through a plugin. Changing the module's own
  settings is recorded like any other option change, in the same request.
- If the watched user is deleted, nothing more is recorded. The settings screen
  and `wp atlantis module user-watcher status` say so.
- The log holds an IP address and a record of one person's or agent's activity.
  Whoever enables the module is responsible for that being acceptable on the
  site.
