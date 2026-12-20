# Test pilot names

Nickname tests require Normal mode. From the SeAT Docker directory, run a read-only preview first.

~~~sh
docker compose exec -T front php artisan connector-services:sync --preview
~~~

## Check one pilot first

1. Use an ordinary, linked account with View and Join permission on a test server. Check the pilot’s main character and corporation in SeAT. For an unlinked pilot, use **Communications → Communication Platforms → Join** first. Leave automatic naming off during the initial test.
2. Review the preview locally. It lists the link ID, server ID, server name, SeAT user ID, automatic setting and proposed name. It makes no provider requests. It can show pilot identities, so keep it private. If the row says **ineligible**, check access and server status. If it reports missing data, select a main in SeAT and allow SeAT to fetch the character, affiliation and corporation details. The plug-in skips incomplete names.
3. Set the platform permissions below. Choose the **link** value for exactly one pilot on the intended server. Replace 17 in the following command. This is a **live write**. It runs the normal role sync for that link and applies its name once, even with automatic naming off. It leaves the server switch unchanged.

~~~sh
docker compose exec -T front php artisan connector-services:sync --link=17 --test-name
~~~

4. Check the result in the external service and verify the pilot’s mapped roles. Repeat the command. An unchanged name should require no second write. For Discord, check another guild linked to the same player to confirm its nickname stayed unchanged.
5. When ready for all eligible links on that server, go to **Communications → Communication Settings → Configure**. Turn on **Sync names as [CORP] Main Character** and save. Each server has its own switch. Names are enforced at join, on **Info → Sync now**, and during the existing five-minute scheduled sync. To check the schedule, change a test pilot’s nickname manually, then wait for a successful pass. If the change reverts again, check other bots and any overlapping nickname policy in other plug-ins.
6. To verify a main change, use a test account with another character. Change its main, run the preview again, then use **Info → Sync now**. Verify the new ticker and character. Restore the test account’s original main and sync again. Corporation changes appear after SeAT has updated its affiliation data.

Turning off **Sync names** stops future automatic writes. Previous names are not stored or restored. You can manually restore a test nickname. Keep the server itself enabled. Disabling the server or pressing **Reset** unlinks accounts and can delete Mumble registrations.

## Platform checks

- **Discord** — Grant the bot **Manage Nicknames**. Put its highest role above the test member’s highest role, including any roles the plug-in grants. Discord protects the guild owner and members at or above the bot. **Change Nickname** alone only covers the bot’s own nickname. Check the member’s nickname in that server. Global Discord usernames stay unchanged. Names longer than 32 characters are shortened at the end. A 403 displays permission guidance. The existing player OAuth scopes are sufficient.
- **Slack** — Check the **display name** in the selected workspace. Changing another member’s profile requires a paid workspace with API profile management enabled and a suitable higher-ranking Workspace Admin or Owner user token with **users.profile:read** and **users.profile:write**, in addition to the scopes needed for configured groups and channels. Use that token for management. Keep the Sign in with Slack flow separate. A standard bot token cannot edit other users’ profiles. Slack profile restrictions can prevent writes. The plug-in leaves the real name unchanged.
- **QQ** — Check the group-specific member card. The OneBot v11 gateway must allow **get_group_member_info** and **set_group_card** with authority to edit that member. Check that the existing special title and admin privileges match the configured bindings. They are independent of the card.
- **Mumble** — The registered login changes. Ensure the server’s username rules allow brackets, spaces and the characters in the ticker and pilot name. Use the built-in registration system and the Ice write secret. Check **Info** for the current login, reconnect with the existing password and check access to a protected channel. The plug-in keeps the numeric registration and refuses a conflicting login. An active session may show the old name until reconnect. Keep the registration ID and database intact across upgrades.

## Troubleshooting

If a role operation fails before nickname synchronization, correct its permissions or bindings and retry. If only a name fails, successful role changes are retained. Check **Info** or the one-link command. A normal scheduled pass retries names when automatic naming is enabled. For a one-off test with automatic naming off, rerun the test command after correcting the problem.

~~~sh
docker compose exec -T front php artisan migrate:status --path=vendor/clarynaa/connector-services/database/migrations
docker compose exec -T scheduler php artisan schedule:list | grep connector-services
~~~

Expect all five migrations to be applied and the sync scheduled every five minutes. If manual sync works but scheduled updates do not, check the scheduler’s Composer installation and provider registration. Avoid posting tokens, passwords or your full environment when reporting an error.
