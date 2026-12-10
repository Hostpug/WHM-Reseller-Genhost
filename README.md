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

## Stage 1 (this version)

| Who | What they can do |
|---|---|
| root | Turn any cPanel account or existing reseller into an Alpha, Master or WHM reseller. Set its limits, ACL list and owner. Upgrade, downgrade, suspend, unsuspend and remove reseller rights. Change settings. Read the activity log. |
| Alpha | The same for Master and WHM resellers below it, within its own limits. |
| Master | The same for WHM resellers below it, within its own limits. |

Each reseller can have these limits: number of Masters (Alpha only), number of WHM resellers, number of cPanel accounts, disk MB, bandwidth MB, and disk and bandwidth overselling.

- The plugin checks every limit when a reseller is created or changed through it, all the way up the tree.
- WHM itself also enforces the account, disk and bandwidth limits on each reseller's own accounts.
- Accounts created directly in WHM are not checked against the totals for the whole tree yet. Stage 2 adds that with WHM hooks.

### Still to come
2. WHM hooks that check the whole-tree limits on every account create, change and remove. Reseller settings inside WHM's Add/Edit Package page.
3. History charts and dashboards, and a background job that keeps usage figures cached.
4. Backup, restore and download for resellers. Moving accounts between resellers. Transfers from a remote WHM server.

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

## Security

WHM plugins run as root even when a reseller opens them. Every request is therefore treated as untrusted.

- **Who is asking.** The user comes from `REMOTE_USER`, which cpsrvd sets after WHM login. root, and resellers with the `all` privilege, act as root. Other users get in only if the plugin lists them as an Alpha or Master reseller. Suspended Alpha and Master resellers are turned away.
- **What they may touch.** Each action re-reads the state under a lock and checks that the target is below the user in the tree. Hiding links in the page is not relied on.
- **No shell.** WHM API calls run `whmapi1` with an argument array (`proc_open` with no shell). Form input never reaches a command line. Usernames, ACL names and numbers are also checked against strict patterns first.
- **No stored API token.** The plugin needs none, because it already runs as root inside WHM.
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
- **No phoning home.** The plugin makes no outside connections and has no licensing.

## Development

```bash
php tests/run.php
```

The tests run the real code against a fake `whmapi1` (`tests/fake_whmapi1.php`) and fake `/var/cpanel` files. They cover access rules, limits, ACL checks, rejected input, CSRF and page rendering. Set `GHR_DUMP_DIR=/some/dir` to also save sample pages.

Keep the code compatible with PHP 7.4: no `match`, no `str_contains`, no union types. Keep line endings LF; `.gitattributes` enforces this.
