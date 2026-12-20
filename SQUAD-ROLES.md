# Existing and automatic roles in connector-services

For a staged rollout read the [migration guide](MIGRATION.md). The live removal examples below assume Normal and zero grace.

Each binding links a SeAT squad to a role on one server. Existing manual bindings keep their original behavior.

## Discord roles by name

Use **Communications → Communication Settings → Configure → Squad bindings** on the intended Discord server. Add one row per binding. You can mix these choices in the same server.

| Desired behavior | Platform role field | Option |
|---|---|---|
| Use an existing role | Its full name, for example Fleet Command, or its Discord role ID | Leave both boxes unchecked |
| Reuse a named role or create it if absent | Your chosen name, for example Wing Leads | Create if missing on save |
| Create a role whose name follows the SeAT squad | Leave blank | Auto-create from squad |

**What SeAT manages.** For an existing role the plug-in manages membership for eligible linked pilots, including revoking that membership when the pilot no longer qualifies. It leaves the role definition, permissions and unrelated members alone. A previously assigned grant can be removed if the plug-in subsequently managed it. Use a dedicated role if other systems independently grant the same access. Review permissions before binding any privileged role.

**How names work.** Name lookup uses the configured guild and the full name, ignoring case and surrounding whitespace. Type the name as shown in Discord without adding an @ prefix. A unique match is pinned to its Discord ID. The small label records the original lookup name. A later Discord rename or reuse of the old name does not redirect the binding. When names collide, use the exact role ID from Discord Developer Mode. A 16–20 digit Discord ID is treated as an ID. Role IDs can also be pasted directly without a name lookup. Discord-managed roles and @everyone cannot be selected by name.

**When creation happens.** Custom role creation requires an enabled server and a specific squad. It runs on save and creates a role with zero additional permissions and mentionable off. The checkbox clears after saving. Membership sync runs at join, on manual sync and every five minutes. If a pinned role is deleted, explicitly bind its replacement. The separate squad-driven mode creates and repairs a role at sync time and will not take over an existing role with the same name. Use a named binding to choose an existing role instead.

The bot needs Manage Roles. Keep its highest role above the roles it assigns. A failed lookup does not save changed settings. If Discord fails partway through creating several roles, any roles already created may remain. Check Discord before retrying. Retrying reuses unique matches.

## Configure squad-driven creation

1. In **Communications → Communication Settings**, open **Configure** on the intended server. Note the local connector ID at the end of the settings URL. Discord guild IDs and Mumble virtual server IDs identify different things.
2. Under **Squad bindings**, add a row, choose a specific SeAT squad and check **Auto-create from squad**. Save. The setting is per row. It is unavailable for **All linked members**. Retain manual rows for existing roles. Switching an existing row from manual to automatic can remove that old grant on the next sync.
3. Creation occurs on the next scheduled pass, even before any players have linked. A join or **Info → Sync now** can also create the roles applicable to that pilot. Saving the setting opts the server into these writes immediately. Preview does not pause the scheduler.
4. The settings row displays the remote role ID or Mumble group name once provisioned. If a matching role already exists without a stored mapping, the plug-in refuses to take it over. To use that role, uncheck automatic creation and enter the verified Discord role name or ID, Slack group ID or Mumble root group name yourself.
5. Grant **View** and **Join** for this connector to the appropriate SeAT role in **Configuration → Access Management**. An eligible linked pilot receives the union of manual and automatic grants. Choose only squads whose names and membership may be visible on that platform.

## Verify a Discord name binding

Use a test squad and an existing low-privilege role. Save by name with both boxes off. Verify the saved ID in Configure. Add a second binding to a different squad using a new role name with **Create if missing on save** checked. Confirm Discord shows one new role with no extra permissions. Save again and confirm no duplicate appears. Sync one server as shown below and test membership with an eligible linked pilot. The preview lists squad-driven creation and nickname plans only. Names submitted on the settings form are resolved at save time.

## Verify membership

Replace 3 below with your local connector ID. The first command lists proposed names and automatic bindings using local data. It does not contact a provider. The second performs a live sync for that server, including normal membership changes, configured nickname updates and access cleanup.

~~~sh
docker compose exec -T front php artisan connector-services:sync --server=3 --preview
docker compose exec -T front php artisan connector-services:sync --server=3
~~~

- Check that the selected squad has one role on the chosen server. Run the second command again and check for duplicates.
- Using a linked regular pilot, join the squad, sync and verify the role appeared. Leave the squad, sync and confirm removal. If another binding grants the same role, it should remain.
- For a single eligible pilot, use **Info → Sync now**, or replace 17 with a link ID from preview and run the commands below. A live CLI sync of an ineligible link performs normal access revocation.

~~~sh
docker compose exec -T front php artisan connector-services:sync --link=17 --preview
docker compose exec -T front php artisan connector-services:sync --link=17
~~~

Removing a binding revokes its managed grants on the next successful sync. The remote role remains in place. Automatically created roles keep their saved mappings for reuse. Unrelated memberships are preserved during squad changes. [Expanded Discord cleanup](MIGRATION.md#removing-unmapped-discord-roles) can remove them on full access loss or from unlinked members. Reset unlinks a player and can delete a Mumble registration, so avoid using it to retry a sync.

## Test Discord access removal

1. Use a regular test pilot with View and Join. Give them an unrelated Discord role manually. Bind a low-privilege Discord role to a test squad, link the pilot and verify both roles are present.
2. Remove the pilot from the last squad granting the test role. Wait for SeAT membership to update and the next scheduled sync. Verify the test role disappears while the member, link and unrelated role remain.
3. Restore the squad membership and verify the role returns. Remove effective Join permission from all SeAT roles that grant it. Wait for the next pass or use the live single-link command above after the access cache expires.
4. Confirm that all connector-managed roles disappear, the link is removed, and the pilot remains a Discord member. The unrelated role stays by default and should be removed when expanded Discord cleanup is enabled and the bot can manage it. Restore Join and relink the pilot to resume synchronization.

Check the failed link count in Communication Settings if anything remains. A Discord permission failure can leave a role assigned until the bot can manage it. Fix the role hierarchy and Manage Roles permission, then rerun the sync. Verify actual access in Discord, including permissions inherited through @everyone. For urgent revocations, remove any blocked grant directly in Discord.

## Platform behavior

| Platform | Creation and permissions |
|---|---|
| Discord | Creates a guild role named after the squad with zero additional permissions and mentionable off. The bot needs Manage Roles and must outrank the managed role. Configure channel permissions separately. Renaming the squad updates only the managed role name. |
| Mumble | Creates an inheritable root group such as seat_7_fleet_command for squad 7, Fleet Command. It keeps this group name across squad renames so channel ACLs stay valid. Grant access to the group in the desired channel ACLs. The existing Ice write secret is used. |
| Slack | Creates a user group on a supported paid workspace. The management token needs usergroups:read and usergroups:write plus permission to manage user groups. The group name follows the squad. Slack forbids emptying a group, so the plug-in disables its own group when the last member leaves and re-enables it on a new grant. Manual groups should retain an unmanaged member. |
| QQ | OneBot v11 has no custom-role creation method. Existing explicit admin and title bindings still work. Automatic creation never grants QQ administrator privileges. |

A deleted automatic Discord role can be recreated with a new ID and zero additional permissions. Check provider permissions and channel rules after recreating any role. Provisioning errors appear in the affected settings row and are retried at the next sync. Avoid multiple systems writing to the same groups.

## Changing installation methods

Use the [migration guide](README.md#switch-from-a-local-copy) to switch to Composer. Preserve bindings and links during the switch. Removing bindings, disabling a connector or resetting accounts can revoke access on the next sync.
