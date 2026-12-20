# Introducing Connector Services to an existing community

Version 1.5.0 adds independent controls for each Discord guild, Slack workspace, QQ group and Mumble virtual server. Version 1.5.1 adds optional automatic cleanup for unlinked Discord members. Version 1.5.2 can also remove unmapped Discord roles on servers where you explicitly enable it. New servers default to **Normal**, zero minutes of grace, notices off and unlinked cleanup off. This preserves the earlier behavior. Choose protection before you add bindings or give new users access.

## Upgrade an existing SeAT 5 Docker installation

Back up your database and .env. Keep APP_KEY, SEAT_PLUGINS, Mumble settings and any existing links. Upgrading from v1.5.1 needs no new database migration. From v1.5.0 there is one new migration. It records which removals were discovered automatically and preserves existing manual approvals. Wait until Composer shows v1.5.2 or later among the available versions.

~~~sh
cd /opt/seat-docker
docker compose exec -T front composer show --all clarynaa/connector-services
~~~

During a maintenance window, stop background work while the front service installs the package and runs migrations.

~~~sh
docker compose stop -t 120 scheduler worker
docker compose up -d --no-deps --force-recreate front
docker compose logs --tail=40 front
~~~

After startup, verify the installed version and check that the migration ending in connector_automatic_cleanup is marked Ran.

~~~sh
docker compose exec -T front composer show clarynaa/connector-services
docker compose exec -T front php artisan migrate:status --path=vendor/clarynaa/connector-services/database/migrations
~~~

If protecting existing linked accounts from the first scheduled pass, configure the mode in the web UI now. Then restart the background services with the same release.

~~~sh
docker compose up -d --no-deps --force-recreate worker scheduler
docker compose exec -T scheduler php artisan schedule:list | grep connector-services
~~~

The dashboard and Force Sync require **Manage communication servers**. Keep this permission restricted to trusted administrators. Standard SeAT uses the high queue for the manual job. Check Horizon if the job does not start. No new worker, custom Docker image or Mumble changes are required.

## Recommended rollout

1. Go to **Communications → Communication Settings → Configure**. On a new connector you can choose the mode before the first save. Choose **Preview only** to review the configuration with no changes to the platform. Existing linked accounts remain linked. New joins, Reset, nickname writes and automatic provisioning are blocked. Saving an existing Discord role by name can read its ID. Create if missing is blocked.
2. Open **Migration dashboard**. Review the linked pilots, applicable roles and planned removals. Pending removals count affected links plus scheduled unlinked actions. The plan comes from SeAT, so it can show planned removals for grants already removed manually. Automatic roles without remote IDs appear as squad targets. Use **Read platform members** for a live, read-only list of unlinked members.
3. Choose **Grant only** to let pilots link and receive eligible roles. Pick an optional UTC deadline, for example 30 days from today, and set the grace period to 7 days. Enable SeAT notices. Keep both unlinked cleanup switches off until you review the roster. Save the server.
4. Use **Force Sync** to queue an immediate pass for just that server. It respects the mode and grace period. It cannot accelerate a grace timer or bypass permission checks. In Preview it opens the report instead. Refresh the dashboard to see the last manual run status. The five-minute schedule continues independently.
5. When the UTC deadline arrives the effective mode becomes Normal. A blank deadline keeps Grant only active until you change it. Check the dashboard before the transition. A newly detected loss starts its grace period on the first Normal pass. With a seven-day grace period, an ineligible grant remains for at least those seven days. Restore the person's eligibility before the next enforcement pass to cancel the pending removal.

## Timing and exceptions

- Use a preset or enter a whole number of minutes from 0 to 525600. Zero means the next successful pass. The dashboard displays UTC and time remaining. Before the first live observation, the date is a projection. Changing grace also affects pending timers.
- Each lost grant is tracked separately. Another valid binding retains the same role. Loss of effective View or Join, a disabled connector, or an inactive or deleted SeAT account starts an account-level grace period. No new grants or nickname updates are applied to an ineligible account while it waits.
- Grant only keeps existing managed grants in the local record without re-adding a lost entitlement. It suspends nickname updates, role renaming and unlinking. Preview only blocks provider changes. In both modes user Reset is blocked. In Normal, deliberate Reset immediately unlinks the account. Cleanup already committed to an external service cannot be undone by changing modes.
- Once an account unlink is enforced, managed roles are revoked. Discord members stay in their guild. A plug-in-created Mumble registration may be disconnected and deleted. Slack users may lose access to mapped channels. A transient provider error leaves cleanup pending for retry.
- **Show migration and removal notices in SeAT** displays an in-app notice when an eligible unlinked pilot visits SeAT during Grant only or a linked pilot has an upcoming removal. A grace period gives people time to see a warning. No email, direct message or public announcement is sent. People without a SeAT account cannot see SeAT notices.
- For a read-only CLI plan, replace 3 with the local connector ID and run `docker compose exec -T front php artisan connector-services:sync --server=3 --preview`. Omitting --preview starts a live pass subject to the selected policy.

## Unlinked accounts

Normal mode alone reconciles linked accounts and processes approved removals. **Read platform members** is always read-only.

### Automatic Discord cleanup

1. In the [Discord Developer Portal](https://discord.com/developers/applications), open the bot application and enable **Bot → Privileged Gateway Intents → Server Members Intent**. Give the bot Manage Roles and position it above every mapped role.
2. Use **Migration dashboard → Read platform members**. Review every unlinked member with mapped roles. A dash indicates no mapped roles. A separate unmapped guest role is preserved only when the extra unmapped-role switch stays off.
3. In **Configure**, enable **Automatically remove all mapped roles from unlinked Discord members** for that server. The manual removal switch is independent and can remain off. In **Normal**, choose the server grace period and save. **Immediate** applies to all affected members, including linked accounts with pending access losses.
4. Use **Force Sync** or wait for the five-minute schedule. The first successful Normal scan starts a separate timer for each member and role. With zero grace the same run attempts removal. With a positive grace period the dashboard shows automatic jobs and their deadlines. Force Sync respects the timers.
5. With the default mapped-only scope, verify a test member loses mapped roles, keeps unrelated roles and stays in Discord. A new link cancels that account’s automatic removals. The regular linked-account rules then apply.

This setting covers **all** current mappings, including baseline and provisioned squad roles, even if another bot or a person granted them. The guild owner, bots, system accounts, pending members, @everyone and integration-managed roles are excluded. New mappings become eligible on later scans. Changes to nicknames do not restart timers. A missing role or member at a successful scan cancels the corresponding timer. A failed roster read prevents removals for unlinked accounts on that pass. Discord permission failures remain pending for retry.

Saving with automatic cleanup off, disabling the connector or switching to Grant only or Preview cancels automatic timers. A return to Normal starts fresh timers on the next scan if automatic cleanup is enabled. Separately approved manual actions remain subject to the manual switch. To stop both types of unlinked removal, turn off both switches and save. Disabling an entire connector also affects linked accounts.

### Removing unmapped Discord roles

**This includes guests and moderators.** For a Discord server that should require a SeAT link for every removable role, turn on both **Automatically remove all mapped roles from unlinked Discord members** and **Also remove unmapped Discord roles**. Existing installations stay mapped-only unless you enable the second switch. The manual removal setting is independent.

1. For a new rollout, choose **Preview only**, enable both switches and save. Preview pauses changes, including normal sync and new joins. Switching to Preview cancels any automatic timers on this connector.
2. Open **Migration dashboard → Read platform members**. Check unlinked accounts and the Discord role names and IDs. The linked-account table flags full access loss. The bot fetches the exact live roles for departing accounts at enforcement time.
3. Choose **Normal**, set the grace period and save. With zero grace, the next sync can remove roles from every eligible unlinked member in this guild. With a positive grace period each newly discovered unlinked role gets its own timer. A linked account losing View, Join or active status uses the existing account grace period, including time already elapsed. Once that expires, the bot attempts to remove all eligible roles in the same pass, even when SeAT previously granted none.
4. Run **Force Sync** and review failures and pending removals. Losing a squad alone affects the applicable mapped roles. A voluntary Reset removes managed grants immediately and the resulting unlinked account is subject to subsequent scans. Disabling a connector does not trigger expanded removal.
5. To return to mapped-only cleanup, turn off **Also remove unmapped Discord roles** and save. This cancels unmapped automatic timers. Roles already removed by Discord are not restored automatically. A newly linked eligible member receives their current SeAT grants.

Members stay on Discord. The server owner, bots, system accounts, pending members, @everyone and integration-managed roles are excluded from expanded cleanup. The bot needs Manage Roles and a role above each role it must remove. Discord can deny removals even for an administrator bot. Failed attempts remain pending for retry. Check @everyone, direct channel permissions, protected roles and other bots separately. Removing roles does not guarantee loss of every channel permission.

### Manual cleanup

With automatic cleanup off, enable **Allow manual removal of selected roles from unlinked members**. Select the exact member and role pairs on the dashboard, confirm and schedule. Only currently bound roles are offered. Up to 200 pairs can be scheduled per submission. Cancel pending items individually or switch off unlinked cleanup to cancel them all.

An approved removal waits for Normal and the applicable grace period. Before a write, the plug-in rechecks membership, name, active bindings and links. A changed identity or new link cancels that selection. Only the selected role membership is targeted. There is no Discord kick, deletion of an unlinked Mumble registration or group-wide purge. Review guests and service accounts manually before scheduling anything.

| Platform | Member list requirements |
|---|---|
| Discord | Enable Server Members Intent in the bot settings. The bot must read the guild and its roles. The owner, bots, system accounts, pending members and integration-managed roles are excluded. Manage Roles and hierarchy still apply. |
| Slack | Grant users:read, usergroups:read where applicable and access to read members of mapped channels. Owners, bots, apps and deactivated accounts are excluded. Existing group and channel write permissions apply. |
| QQ | The gateway must support get_group_member_list. Owners are excluded. Select only the matching title or explicit admin grant. |
| Mumble | The private Ice endpoint must allow reading registrations and root groups. Only explicit assignments to root groups are shown. SuperUser is excluded. Existing user accounts are never adopted by name. |

Member lists are private. A failed scan must be resolved before approving changes. The normal linked-account sync does not need member-list permissions. Keep the previous deployment and a verified backup until testing is complete. Downgrading to an older version bypasses migration protections.
