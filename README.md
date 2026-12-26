# Pelican Provisioner

Users can create, resize, and optionally delete their own servers. CPU, memory, disk, and server count stay inside limits an administrator sets. Subusers cannot spend or change someone else's quota.

The plugin loads on Pelican 1.0.0-rc.2 and later 1.x releases. The installed folder must be named `pelican-provisioner`.

Moving quotas from the official user-creatable-servers plugin, or upgrading from 0.3.0 or older: [MIGRATE.md](MIGRATE.md). Security reports: [SECURITY.md](SECURITY.md).

## Install

Import the zip from the [releases page](https://github.com/HttpRafa/pelican-provisioner/releases), or copy this directory to `plugins/pelican-provisioner`. Then install it from the plugin list or with `php artisan p:plugin:install`.

The panel finds new releases through the update manifest on that page and offers them in the plugin list. An update keeps overrides, bans, and settings. While it runs, pages can fail for a few seconds. If the plugin list shows the plugin as crashed afterwards, enable it again. To update by copying, delete the old folder first, copy the new one, and install it again. Files that a new version removed would otherwise stay. Uninstalling drops every override and ban. Versions up to 0.3.0 are not offered updates. Upgrade them as described in [MIGRATE.md](MIGRATE.md).

## Configure

Tag public nodes that should receive these servers with `user_creatable_servers`, or set another tag in the plugin settings. An empty tag list uses every public node. Nodes in maintenance are skipped.

No egg can be used until it is selected under Allowed eggs. An empty list means nobody can create a server. Allow every egg includes eggs added later. Anyone who runs a server can read that egg's hidden variables from inside it. Leave eggs with privileged install scripts off the list unless that is intentional.

A quota can change eggs and nodes for one user. Leave the mode unset to keep the global rule. Add includes eggs or nodes the global rule does not. Remove takes eggs or nodes away from that user only. Replace ignores the global rule and uses only the list on the quota. An empty replace list allows none. Replace can also allow every egg, including eggs added later.

An empty port list uses any free allocation on a matching node. Creation fails if none is free.

`true`, `false`, `null`, and `empty` cannot be the only node tag, because the environment file gives those words a meaning of their own.

A `PROVISIONER_*` variable set in the environment of the panel server or container overrides the value saved in the plugin settings. The settings form names such variables when you save.

Save a default CPU, memory, disk, and server limit, or leave all four empty. A partial default is invalid and grants nothing. CPU, memory, and disk must be above 0. A server limit of 0 means no cap. Every user without an override uses a valid default. That includes existing accounts, accounts that register themselves, and accounts the panel creates when someone invites a new email address as a subuser, even if registration is closed. A server owner can therefore get the default again with another address. With no valid default, those users cannot create servers.

A row in Quotas replaces the default for that user. Deleting the row returns them to the default. With no valid default saved, they cannot create servers.

Ban a user from their user page or the Bans list to stop them creating, resizing, and deleting, even when a default or an override exists. The override stays. Lifting the ban restores it. A ban applies to one account. While a default is saved, a banned user who still has a server can invite another address, and that new account gets the default. To rule this out, leave the default empty and give each user an override.

Root administrators can manage overrides and bans. Other roles need the Provisioner Quota and Provisioner Quota Ban permissions. They cannot manage a root administrator's override or ban, and they only see email addresses if they can also list users. A role limited to some nodes can only name those nodes in an override, and cannot delete an override that names another one or change its node access. It can still return any other override to the global rules, also a replace list that leaves out nodes it cannot access. To keep a user off such a node, use Remove and name it.

The override form starts empty, so every limit is a choice.

- `0` on CPU, memory, or disk means that resource is unlimited. A server created with `0` does not count against the node's capacity. A finite quota cannot create an unlimited server.
- `0` on the server limit means there is no cap on how many servers the user can own.

Databases, extra allocations, backups, and subdomains are separate limits in the plugin settings. They are copied onto each server a user creates. `0` means that server cannot add any of that feature. Subdomains appear only when the subdomains plugin is enabled. The panel counts a server's first port against its allocation limit, so 1 extra allocation is stored as a limit of 2. Versions up to 0.5.0 stored the setting unchanged, and 1 gave no extra port. If you entered one more than you wanted because of that, lower the setting by one. Existing servers keep the limit they have.

Resizing is on by default. Deleting stays off until it is enabled in the plugin settings. Only the server owner can open the resources page or delete from it. A suspended server, one that is still installing, or one that is being transferred cannot be resized or deleted here. A server whose installation failed cannot be resized, but its owner can still delete it when deleting is enabled. With resizing switched off and deleting on, the page only offers the delete button. Keeping or reducing a size is allowed even when the owner is over quota. A resize cannot grow past what the node allows.

That does not cover a size of `0` under a finite quota. A server that is unlimited on such a resource can only be resized if that resource gets a size that fits the quota in the same change. Other unlimited servers do not prevent this, so several can be limited one after the other.

Creating is limited to 10 attempts per user in 10 minutes. Resizing and deleting share a limit of 30. If the panel runs on more than one machine, use Redis for the cache so that limit is shared. If the panel sends webhooks, do not use the `sync` queue: a slow webhook would hold up other users who create or resize at the same time.

Locks stop two changes at the same time from both using the last of a quota, a port, or the room on a node. With MySQL or MariaDB they are held in the database. With any other database they are held in the cache, so several web servers need a shared one such as Redis. SQLite is fine for small panels, but busy panels should use MariaDB or MySQL, because SQLite allows only one writer at a time, and creating a server can then fail and has to be repeated. Database clusters such as Galera or Percona XtraDB are not supported, because these locks (`GET_LOCK`) only work inside one database server.

If a node accepts a new server but answers too late, and the panel then cannot reach it to delete that server again, the server may keep running there and block its port. The panel log then names the server, the node, and the port, so you can remove it on the node.

## Local panel

`docker/compose.yml` runs the panel on SQLite with Wings beside it, for local testing only. Published ports listen on this machine only. From `docker/`:

```bash
./bootstrap.sh
```

The panel is at [http://127.0.0.1:8088](http://127.0.0.1:8088). The script seeds the panel, installs the plugin, and creates a node, the Redis 7 egg, and two accounts. It prints new passwords each time and can be run again on an existing stack. `admin@example.com` is a root admin. `friend@example.com` has an override and can open Create server.

To open a server console, add `127.0.0.1 wings` to your hosts file. `PANEL_PORT` (`8088`), `WINGS_PORT` (`18080`), `WINGS_SFTP_PORT` (`2022`), `WINGS_SUBNET` (`10.213.0.0/16`), and `EGG_URL` change the defaults. The Wings subnet must not overlap an existing Docker network.

`./teardown.sh` from `docker/` removes the stack, including the server containers Wings started. Server files stay in `docker/wings/volumes`. The plugin directory is mounted into the container, so the panel can write its install state into `plugin.json`.

## Development

PHP 8.4 or 8.5, Composer, Laravel Pint, Pest, and PHPStan with Larastan.

```bash
composer install
composer check
```

`composer check` covers `src/Domain`. `composer build` writes the install zip to `dist/`. That archive is not committed. The integration suite installs it into a panel image with MariaDB and a stand-in for Wings. It needs Docker and does not publish ports on the host.

```bash
sh tests/Integration/run.sh
```

- `src/Domain` holds the rules in plain PHP, without the panel, Laravel, or Filament. `src/Services` connects them to the panel, and `src/Filament` holds the pages.
- The browser can submit anything, so `ServerProvisioner` checks every rule again. `EligibleNodes` and `QuotaAllowlist::eggsFor()` decide which nodes and eggs a user may use, for the forms and for that check.
- A released migration is never edited. Add a new one instead.

## Release

`plugin.json` on main says `0.0.0-nightly`. Tag the commit on main and push the tag:

```bash
git tag v1.2.3
git push origin v1.2.3
```

The release workflow runs the checks, creates `release/v1.2.3` with the version set, builds the zip and `update.json`, and opens a draft release. A tag with a suffix, such as `v1.2.3-rc.1`, becomes a prerelease. Panels only offer the update after the draft is published, and never offer a prerelease.
