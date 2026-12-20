# connector-services

A Composer plug-in for EVE Online SeAT 5. Players use **Communications → Communication Platforms** to link accounts, check their status, retry a sync or reset a link. Administrators configure each destination separately. The Blade views extend SeAT's layout and inherit its Bootstrap, AdminLTE, icons, custom CSS and selected skin.

The plug-in follows the language selected in each player's SeAT profile. It includes all nine languages in SeAT 5's language picker — Afrikaans, English, French, German, Japanese, Korean, Romanian, Russian and Simplified Chinese. This covers the player and administrator pages, dynamic permission labels, form validation and verification messages. Server names, descriptions and squad names stay as entered. SeAT displays the permission category as **Communications** in every language.

Use one connector per destination. You can run multiple servers of the same type with separate permissions, for example **Main Discord** and **FC Discord**. See [squad bindings and Discord role names](SQUAD-ROLES.md) and [testing pilot names](RETEST.md) for details. Optional name synchronization applies **[CORP] Main Character** to each eligible account on the selected server. It is off by default.

## Migrating an existing community

Read the [migration and Force Sync guide](MIGRATION.md) before rollout. Set Preview only or Grant only on the connector before adding live members. Version 1.5.2 adds opt-in removal of unmapped Discord roles and uses the existing 1.5.1 schema. Upgrades preserve existing modes, grace periods and manual approvals. Automatic removal from unlinked Discord members is off by default.

## Install on SeAT 5 with Docker

SeAT installs Composer packages from the comma-separated `SEAT_PLUGINS` setting when its containers start. Wait until [Packagist](https://packagist.org/packages/clarynaa/connector-services) lists **v1.5.2** or later. Back up your database and environment, then run the following in your SeAT Docker directory.

Before changing a working local installation, confirm the package source and available versions in a one-off container.

~~~sh
docker compose run --rm --no-deps --entrypoint composer front show --all clarynaa/connector-services
~~~

1. If you are using Mumble, check the [Mumble runtime](#mumble-runtime-for-docker) first. The stock SeAT 5 image supports direct Mumble sync over private Ice TCP.
2. If you have a local copy of this plug-in, follow [Switch from a local copy](#switch-from-a-local-copy) before recreating containers.
3. Append `,clarynaa/connector-services` to the existing `SEAT_PLUGINS` line in `.env`. Preserve other entries. If the list was empty, use `SEAT_PLUGINS=clarynaa/connector-services`.
4. Recreate the app services. Wait for startup and migrations to finish. This briefly interrupts SeAT.

~~~sh
docker compose config --services
docker compose up -d --no-deps --force-recreate front worker scheduler
docker compose logs --tail=40 front
~~~

Keep logs private. Once startup finishes, verify package discovery, routes, migrations and the five-minute schedule.

~~~sh
docker compose exec -T front composer show clarynaa/connector-services
docker compose exec -T worker composer show clarynaa/connector-services
docker compose exec -T scheduler composer show clarynaa/connector-services
docker compose exec -T front php artisan route:list --path=communications
docker compose exec -T front php artisan migrate:status --path=vendor/clarynaa/connector-services/database/migrations
docker compose exec -T scheduler php artisan schedule:list | grep connector-services
docker compose exec -T front php artisan connector-services:sync --preview
~~~

The preview prints private pilot details, eligibility, proposed names and automatic role targets. It makes no provider requests and cannot confirm which roles were removed. Normal scheduled sync resumes automatically. For a later release, confirm Packagist has indexed the tag, then recreate the same three services and verify their versions. The stock entrypoint resolves all listed plug-ins at startup, so review their updates as well.

### Switch from a local copy

Keep the existing database, APP_KEY, environment settings and Ice files. Back up `packages/override.json`. Remove only the `SeatPlugins\\ConnectorServices\\` mapping from its `autoload` object and `SeatPlugins\\ConnectorServices\\ServiceProvider` from its `providers` array. Preserve valid JSON, other local plug-ins and their mounts. If no local plug-ins remain, move the empty override file out of the packages directory and remove any development entrypoint override used exclusively for local plug-ins. Keep all files used by active Compose overlays. Do not reset accounts, disable servers or roll back migrations when changing installation methods.

After switching, check that the provider loads from the Composer directory.

~~~sh
docker compose exec -T front php -r 'require "vendor/autoload.php"; echo (new ReflectionClass(SeatPlugins\ConnectorServices\ServiceProvider::class))->getFileName(), PHP_EOL;'
~~~

Expect `vendor/clarynaa/connector-services/src/ServiceProvider.php` under the SeAT root. If the switch fails, restore the saved environment and override, then recreate the three services with your original local files. Retain your database.

### Mumble runtime for Docker

Starting with v1.4.0, the plug-in can connect from PHP directly to a native Mumble server. The standard SeAT 5 image already has the required PHP functions. Keep Mumble on its current host. No custom image, sidecar, Python packages, mounted Slice file or database migration is required for this transport.

See [switch to the stock SeAT image](MUMBLE.md) for migration, verification and rollback. Keep the Ice proxy in the Compose environment and the write secret in the existing server settings.

## Install without Docker

From the SeAT 5 application root, with a backup and v1.5.2 or later available on Packagist, run the following as the application user.

~~~sh
composer require clarynaa/connector-services
php artisan migrate --force
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan queue:restart
~~~

## Configure access

1. Sign in as a SeAT administrator. Under **Communications → Communication Settings**, choose **Add server**. Pick a platform, enter the display name, description, target and credentials, and save. For OAuth, copy the resulting redirect URL into the provider's application console.
2. Open **Configuration → Access Management**, edit a role and select **Communications**. Saving a server creates independent **View** and **Join** permissions. Grant both to eligible pilots. Grant View alone for a visible locked card. Without View the server is hidden. The same checks run on the server for joins and callbacks.
3. In the server editor add squad bindings. Select a SeAT squad and enter a Discord role name or provider role identifier, or check **Auto-create from squad** on supported platforms. **All linked members** supplies a baseline role. The union of all matching bindings applies. Up to 40 rows can be saved per server. Use the remove button to delete a binding and save.
4. Test with a regular pilot account. Superusers bypass SeAT role checks. The separate **Manage communication servers** permission is highly privileged. Its holders can change credentials, see all squad names, select managed roles and disconnect all users.
5. Repeat for each server. The platform and remote target are fixed after creation so changing a display name preserves grants without redirecting accounts to another server.

For example, add **Main Discord** and **FC Discord** with different guild IDs. Give Members View and Join for Main only. Give Fleet Commanders View and Join for FC. Bind the Scouts squad to the appropriate role ID on each server. A squad binding by itself does not give someone permission to join.

## Platform setup

### Discord

Create a [Discord application](https://discord.com/developers/applications) and install its bot in each managed guild. Give it Create Instant Invite for guild joins and Manage Roles for role synchronization. Put its highest role above every role it manages. For optional nickname sync, also grant Manage Nicknames and place the bot above the members it will rename. Kick Members and Ban Members are unnecessary. Use the application's client ID, client secret and raw bot token. Enable Developer Mode in Discord to copy guild and role IDs. Register each generated callback in the application's OAuth2 redirects.

For member lists and automatic cleanup, enable **Bot → Privileged Gateway Intents → Server Members Intent** in the Discord Developer Portal for each bot application. Administrator permission alone does not enable this API. In **Migration dashboard**, use **Read platform members** to check the list first. With **Automatically remove all mapped roles from unlinked Discord members** enabled, all mapped roles held by eligible unlinked members of this guild are subject to removal in Normal mode after grace. This includes guest roles assigned by hand. See [automatic cleanup](MIGRATION.md#automatic-discord-cleanup).

**Also remove unmapped Discord roles** extends automatic cleanup to every role the bot can remove. This affects all unlinked human members, including guests and moderators, and linked members who lose full connector access. It is off by default, even on servers already using mapped cleanup. Review [the rollout and limitations](MIGRATION.md#removing-unmapped-discord-roles) before enabling it.

The player authorizes **identify** and **guilds.join**. The bot adds the verified account to the guild, then adds or removes individual mapped roles. It leaves the Discord member in the guild on loss of access. Restrict private channels to mapped roles and check what @everyone and any independent roles can still see. The short-lived player access token is encrypted while the join is pending and discarded after the guild accepts the request. Discord membership screening may require another step in Discord. If a token expires during an outage, reset and authorize again after fixing the bot.

### Slack

Create and install a [Slack app](https://api.slack.com/apps) in the target workspace. Configure Sign in with Slack and register the redirect URL. Enter the workspace ID beginning with T, OAuth client ID and secret, and a separate installed access token for membership management. The player uses **openid profile**. Both the sign-in identity and the management token must belong to the configured workspace.

- For Slack user groups, enter the group ID beginning with S. Use a paid workspace and a token with usergroups:read and usergroups:write that can edit the group. Slack replaces the entire membership list. Keep one permanent unmanaged member in manual groups because Slack forbids an empty group. Auto-created groups are disabled when their last member leaves. Avoid other concurrent writers.
- For managed channels, use a C or G ID. Add the app or managing account to the channel. Configure the required [invite](https://docs.slack.dev/reference/methods/conversations.invite/) and [kick](https://docs.slack.dev/reference/methods/conversations.kick/) permissions for its channel type and token. Use a dedicated private channel and test removal. Slack restricts actions on default channels.

### QQ groups

Provide a trusted OneBot v11 HTTP endpoint with private messaging and group management. Set CONNECTORS_ONEBOT_URL in SeAT's environment to the API base URL using HTTPS or a loopback URL such as http://127.0.0.1:5700. Use a token-protected endpoint. The same gateway can manage multiple group numbers. Enter its access token and the QQ group number in each server's settings. Use a gateway permitted by the applicable QQ terms.

A group member enters their QQ number and verifies a single-use code sent privately by the bot. The code expires after ten minutes. The bot must be able to message that account. Group administration uses get_group_member_info, get_group_member_list, set_group_admin and set_group_special_title. The bot must have the necessary owner privileges. **admin** grants real group administrator rights. **title:FC** assigns a special title. QQ supports one title, so the first applicable title wins. A title is cosmetic.

Slack and QQ require existing workspace or group membership for verification. You can supply an optional HTTPS invitation URL for eligible users. A shared invitation can be forwarded outside SeAT. For sensitive groups, use provider-side approval or individual invitations.

### Mumble

Use the built-in Mumble registration system, root ACL groups and a protected Ice endpoint. Set the proxy in SeAT's environment. Replace the example address with the server's address on your trusted private network.

~~~ini
CONNECTORS_ICE_PROXY="Meta:tcp -h 192.0.2.1 -p 6502"
~~~

Restrict TCP access to the SeAT containers. Ice TCP carries secrets in plaintext. Use a private tunnel across hosts. Never publish the Ice port through a public firewall or reverse proxy. Enter the Ice write secret in Communication Settings. See [Mumble configuration](MUMBLE.md) for the read-only diagnostic and optional Python transport.

Configure one virtual server ID per entry on the Ice instance. Enter the client-facing host and optional port. Bind an existing root group by exact name or select automatic creation. Set channel ACLs in Mumble. Join creates a unique registration with a generated password visible to its owner under Info. The connector preserves unrelated groups and removes its registration on reset. Use a dedicated server without a competing external authenticator or concurrent ACL writer.

## Synchronization and removal

These defaults apply in Normal mode with zero grace. Join triggers an immediate sync. The scheduler runs every five minutes and rechecks linked accounts, permissions, squad membership and managed roles. Changes apply after SeAT reflects the new membership or access and a sync succeeds. Check the schedule on the scheduler container after upgrades. SeAT caches ACL decisions briefly. Run a manual pass after bulk changes or to diagnose a warning.

~~~sh
php artisan connector-services:sync
php artisan connector-services:sync --server=1
~~~

The number is the local server ID in its editor URL. Failures return a nonzero exit code and report link IDs. Check server credentials, API limits, role hierarchy, group names, permissions and the SeAT log. Failed operations retain their cleanup records and retry at the next pass. Settings shows the number of failed links. A full pass can take longer than five minutes on large installations or when a provider throttles requests.

### What happens when a pilot loses access

| Change in SeAT | Result after successful synchronization |
|---|---|
| Pilot leaves a squad or a binding is removed | Revoke the associated grant once no other binding supplies it. Keep the account linked and retain other applicable grants. |
| Pilot loses effective View or Join, becomes inactive or is deleted | Revoke managed grants (all removable Discord roles with expanded cleanup) and delete the link. Restoring access later requires linking again. |
| Pilot resets a link or an administrator disables a connector | Perform the same cleanup for the affected links. |

If Discord denies removal of one role with HTTP 403, other removals for that member still run. The link stays flagged for retry. Correct the bot permissions and hierarchy, then verify the member in Discord. Rate limits and service outages can delay cleanup. See [test access removal](SQUAD-ROLES.md#test-discord-access-removal).

**Reserve mapped roles for SeAT.** A matching grant already present on an external account is treated as managed once that binding applies. Removing the last matching binding removes the grant. Unmapped roles are preserved unless expanded Discord cleanup is enabled for that server. Unlinked cleanup is off by default. It requires manual approval per grant unless an administrator enables automatic cleanup on a Discord server. Discord, QQ and Slack accounts retain basic guild, group or workspace membership. Protect private content with mapped roles and channel ACLs. Mumble registrations created here are removed.

To retire a server, choose Normal, check your grace period, disable it, let synchronization finish and delete it once the link count reaches zero. Keep the credentials valid until cleanup succeeds. Before uninstalling, retire all servers this way. Rolling back the database migration destroys the local records and cannot perform remote cleanup.

## Verification

From an extracted package with Composer dependencies installed and PDO SQLite available, run **composer test**. Alternatively run the tests from the SeAT root using its installed autoloader.

~~~sh
TEST_AUTOLOAD="$PWD/vendor/autoload.php" php vendor/clarynaa/connector-services/tests/run.php
TEST_AUTOLOAD="$PWD/vendor/autoload.php" /usr/bin/python3 vendor/clarynaa/connector-services/tests/mumble.py /path/to/MumbleServer.ice
~~~

The PHP suite uses a disposable SQLite database, actual SeAT models, policy classes and role checkbox templates, isolated Blade layout and simulated provider responses. The optional integration test requires Python and ZeroC Ice on the test host. It creates a temporary loopback Ice server and tests migration from the original driver to PHP. Append `--legacy` to exercise only the original driver. Neither suite uses production credentials. Verify a join, a squad change and a reset in each real service before rolling out to the alliance.
