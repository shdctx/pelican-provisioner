# Migrate

## From 0.1.0, 0.2.0, or 0.3.0 of this plugin

Import the new version over the old one. This keeps every override. Do not uninstall the old version, because that deletes them.

1. Back up the panel database.
2. Disable the plugin in the plugin list. If it is marked as crashed, skip this step.
3. Import the new zip with **Import from File** in the plugin list.
4. Wait until the panel's notifications show "Plugin installed". "Plugin imported" appears earlier and is not enough. If you see "Could not install plugin", fix the cause and press **Install**. The overrides are still there.
5. Enable the plugin if it is still disabled or marked as crashed.

If you copy the files instead, replace steps 3 to 5: delete the folder `plugins/pelican-provisioner` on the server, copy the unpacked new one in its place, and run `php artisan p:plugin:install`. Do not copy over the old folder. Old migration files stay behind and can make a later uninstall fail after it has deleted the overrides.

The default quota from 0.3.0 is not used any more. If you save a new one:

- It applies to every user without an override. Until now those users could not create servers. Ban the ones who should stay out before you save it.
- Accounts created while 0.3.0 had a default got an override with its amounts. If they should follow the new default, save the default first and then delete their overrides.

All other settings stay in the environment file and keep working. Only the number of extra allocations means something else in versions after 0.5.0: `1` gave no extra port up to 0.5.0 and gives one now. If you had added one to make up for that, lower it by one, see [the README](README.md#configure).

## From user-creatable-servers

The steps below copy quotas from the official user-creatable-servers plugin onto a fresh install. Those copied rows are overrides. Users without a copied row use the saved default.

Copy the quotas before you uninstall the official plugin. Uninstalling it rolls back its migration, which deletes its table.

1. Disable the official plugin from the plugin list. Do not uninstall it yet. Both plugins use the same page address, so they cannot run at the same time.
2. Install this plugin.
3. Copy the quotas. The statement works on MySQL, MariaDB, and SQLite, and it skips users who already have a quota here.

   ```sql
   INSERT INTO provisioner_quotas (user_id, cpu, memory, disk, server_limit, created_at, updated_at)
   SELECT user_id, cpu, memory, disk, server_limit, created_at, updated_at
   FROM user_resource_limits
   WHERE user_id NOT IN (SELECT user_id FROM provisioner_quotas);
   ```

4. Check the quota list in the admin area. A server limit of `0` or empty means no cap in both plugins.
5. Uninstall the official plugin. If its table is still there, remove it.

   ```sql
   DROP TABLE IF EXISTS user_resource_limits;
   ```

6. Open this plugin's settings and enter your values again. The official plugin's `UCS_*` environment values are not read. An empty egg list allowed every egg in the official plugin and allows none here, so choose your eggs or turn on Allow every egg.
