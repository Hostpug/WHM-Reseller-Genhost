# GenHost Reseller Manager

A WHM plugin that adds two levels of reseller above WHM's own:

```
root
 └─ Alpha reseller      can create Master and WHM resellers
     └─ Master reseller  can create WHM resellers
         └─ WHM reseller  ordinary WHM reseller
             └─ cPanel accounts
```

It replaces the discontinued deasoft WHMreseller plugin. It is new code and shares nothing with that plugin.

## What it does

| Who | What they can do |
|---|---|
| root | Turn any cPanel account or existing reseller into an Alpha, Master or WHM reseller. Set its limits, ACL list and owner. Upgrade, downgrade, suspend, unsuspend and remove reseller rights. Move accounts and resellers. Grant each Alpha or Master the Backups and Transfers tools. Change settings. Read the activity log. |
| Alpha | The same for Master and WHM resellers below it, within its own limits. |
| Master | The same for WHM resellers below it, within its own limits. |

Each reseller can have these limits: number of Masters (Alpha only), number of WHM resellers, number of cPanel accounts, disk MB, bandwidth MB, and disk and bandwidth overselling.

### Limits on the whole tree
- The plugin checks every limit when a reseller is created, changed or moved through it, all the way up the tree.
- **WHM hooks** check the same totals when an account is created or changed anywhere in WHM (Create a New Account, Modify Account, Change Package, the API). An action that would break a limit of any Alpha or Master above the owner is refused with a clear message.
- If a hook hits an internal error it lets the action through and writes to `error.log`, so the plugin can never break WHM.

### Reseller settings in WHM's packages
WHM's **Add a Package** and **Edit a Package** pages get a "GenHost Reseller" section: tier, limits, overselling and ACL list. When root gives an account a package with these settings, the account becomes that kind of reseller. Resellers cannot set them.

### Dashboard and history
- A background job (cron, every 15 minutes) caches usage for every account and keeps history.
- root sees charts for server load, number of accounts, disk and bandwidth (1, 7, 30 or 90 days).
- Alpha and Master resellers see charts for their own branch (30 or 90 days).
- Charts are plain SVG drawn by the plugin; no outside chart library.

### Backups, restore and download
- Only for root, and for Alpha and Master resellers that root has given the **Backups** tool (Manage → Extra tools).
- A backup is a cPanel `pkgacct` archive kept in `/home/genhost-reseller-backups/` (root only). Its SHA-256 is recorded.
- Resellers can back up, download, restore and delete backups only for accounts in their own branch.
- Restore only accepts archives the plugin made, and only if the checksum still matches. Resellers restore in restricted mode.
- Settings → Backups sets how many days and how many backups per account are kept.

### Moving accounts
- root moves any account or reseller to a new owner.
- Alpha and Master resellers move accounts and resellers only inside their own branch, and only if the new owner has room.

### Transfers from another WHM server
- Only for root, and for Alpha and Master resellers that root has given the **Transfers** tool.
- Uses WHM's own transfer system. The remote password goes straight to WHM over the local loopback and is never saved or logged.
- Resellers cannot transfer from private or local addresses, and their transfers are restored in restricted mode.

## Install

You need cPanel & WHM (it uses cPanel's own PHP, version 7.4 or newer) and root SSH access.

```bash
# copy the folder to the server, then:
cd genhost-whm-reseller
bash install.sh
```

Open WHM and go to **Plugins → GenHost Reseller Manager**. Then:

1. Open **Settings** and tick the ACL lists Alpha and Master resellers may give out.
2. Create your first Alpha or Master reseller from an existing cPanel account.

Running `install.sh` again upgrades the code and keeps all data.

### Uninstall

```bash
bash uninstall.sh            # removes the plugin, keeps its data
bash uninstall.sh --purge    # also deletes the data
```

Resellers keep their WHM reseller rights, ACL lists, limits and accounts either way.

## Removing the old WHMreseller

Do this before installing on a server that ran the deasoft plugin.

1. Remove its cron jobs: run `crontab -e` and delete the `whmreseller/wdmonitor` and `whmreseller/versionupdate` lines.
2. Remove its hooks: run `/usr/local/cpanel/bin/manage_hooks list`, then use `manage_hooks delete` on each entry whose path contains `/whmreseller/`. You can also do this in WHM under **Manage Hooks**.
3. Revoke the API token it created: WHM → **Manage API Tokens**. Its `srdatafile.txt` stored a root token in plain text.
4. Remove its files: `rm -rf /usr/local/cpanel/whostmgr/docroot/cgi/whmreseller /var/cpanel/whmr.l`.

Its Alpha/Master structure cannot be imported automatically. Rebuild it with **Make Alpha** and **Make Master** on the dashboard; the accounts and their owners stay as they are.

## Where things are on the server

| Path | What | Permissions |
|---|---|---|
| `/usr/local/genhost-reseller/src/` | The code. It is kept outside the web folder, so no file can be requested directly. | root, 0700/0600 |
| `/usr/local/cpanel/whostmgr/docroot/cgi/genhost-reseller/` | `index.cgi` (WHM frame) and `app.cgi` (the plugin page) | root, 0755 |
| `/var/cpanel/genhost-reseller/state.json` | Hierarchy, limits, settings | root, 0600 |
| `/var/cpanel/genhost-reseller/backups/` | The last 20 versions of `state.json` | root, 0600 |
| `/var/cpanel/genhost-reseller/audit.log` | Activity log: who changed what, from which IP | root, 0600 |
| `/var/cpanel/genhost-reseller/error.log` | PHP errors | root, 0600 |
| `/var/cpanel/genhost-reseller/usage.json`, `history/` | Cached usage and chart history | root, 0600 |
| `/var/cpanel/genhost-reseller/jobs/` | Backup, restore and transfer jobs | root, 0600 |
| `/home/genhost-reseller-backups/` | Account backups | root, 0700/0600 |
| `/usr/local/cpanel/3rdparty/bin/genhost-reseller-hook` | The WHM hook script | root, 0755 |
| `/var/cpanel/packages/extensions/genhost_reseller*` | The package page section | root |
| `/etc/cron.d/genhost-reseller` | Usage collector (15 min) and job runner (1 min) | root |

## Security

WHM plugins run as root even when a reseller opens them. Every request is therefore treated as untrusted.

- **Who is asking.** The user comes from `REMOTE_USER`, which cpsrvd sets after WHM login. root, and resellers with the `all` privilege, act as root. Other users get in only if the plugin lists them as an Alpha or Master reseller. Suspended Alpha and Master resellers are turned away.
- **What they may touch.** Each action re-reads the state under a lock and checks that the target is below the user in the tree. Hiding links in the page is not relied on.
- **No shell.** WHM API calls run `whmapi1` with an argument array (`proc_open` with no shell). Form input never reaches a command line. Usernames, ACL names and numbers are also checked against strict patterns first.
- **No stored API token.** The plugin needs none, because it already runs as root inside WHM. Transfers create a short-lived token limited to 127.0.0.1 and revoke it straight after.
- **No privilege escalation through ACLs.**
  - Lists that grant `all` are refused while "Never give root access" is on (the default).
  - Alpha and Master resellers can only give lists that root has offered, and only if every privilege in the list is one they hold themselves.
- **Limits only flow down.** A reseller cannot give anyone more than its own limits, cannot offer "unlimited" while limited itself, and cannot allow overselling it is not allowed itself.
- **Forms.**
  - WHM's `/cpsess…/` URL token already protects against cross-site requests.
  - Each form also carries an HMAC token tied to the user and the WHM session. It is valid for the day it was made and the next day.
  - Every page is sent with strict security headers.
  - Every value shown in a page is HTML-escaped.
- **Damaged data.** The state file is written atomically, and the last 20 versions are kept.
- **Extra tools are opt-in.** Backups and Transfers are off for every reseller until root turns them on for that reseller.
- **Backups.**
  - Downloads, restores and deletes check the branch again when they run, not only when they are requested.
  - Archive paths are built by the plugin from a checked job id; a symlinked backup folder is refused.
  - At most 3 active jobs per user.
- **Transfers.** Resellers cannot point a transfer at private, loopback or reserved addresses; the host is resolved once and that IP is used, so DNS tricks do not help. Passwords are never written to disk or logs.
- **Hooks.** The hook script takes only JSON from WHM on STDIN, never runs a shell, and fails open.
- **No phoning home.** The plugin makes no outside connections of its own and has no licensing. The only outside connection is a transfer that a user starts.

Nothing is "100% secure". Test on a staging server first and keep WHM and cPanel updated.

### Still to check on a real server
These follow cPanel's documentation but have not yet run on a live server:
- The hook data keys for account create and modify. The hook writes the key names it receives (no values) to `hook-keys.log` in the data folder; check it after the first create.
- `restorepkg --force` and `--restricted` on your cPanel version.
- The parameter names for `create_remote_user_transfer_session`, `enqueue_transfer_item` and `api_token_revoke`.
- The package page section showing up in Add/Edit Package.

## Development

```bash
php tests/run.php
```

The tests run the real code against a fake `whmapi1` (`tests/fake_whmapi1.php`) and fake `/var/cpanel` files. They cover access rules, limits, ACL checks, rejected input, CSRF, hooks, history, moves, backups, transfers and page rendering. Set `GHR_DUMP_DIR=/some/dir` to also save sample pages.

Keep the code compatible with PHP 7.4: no `match`, no `str_contains`, no union types. Keep line endings LF; `.gitattributes` enforces this.
