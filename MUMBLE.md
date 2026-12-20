# Mumble on the stock SeAT 5 Docker image

Connector Services v1.4.0 includes a PHP client for Mumble's private Ice TCP API. It uses the existing server ID, encrypted write secret, user registrations, passwords, group bindings and stored registration IDs. The host Mumble daemon and its client-facing address stay in place.

## Switch an existing installation

1. Back up your database and SeAT environment. Keep APP_KEY unchanged. Wait until Composer lists v1.4.0 or later for `clarynaa/connector-services`. If needed, check from a stock container with `docker run --rm --entrypoint composer ghcr.io/eveseat/seat:5 show --all clarynaa/connector-services`.
2. Keep the plug-in in SEAT_PLUGINS. Confirm that `CONNECTORS_ICE_PROXY` is in the environment for front, worker and scheduler. If your old overlay supplied it, copy the value into the Compose directory's `.env` before removing the overlay. Use a proxy like `Meta:tcp -h 192.0.2.1 -p 6502`, substituting the actual private address. Inside a container, 127.0.0.1 points at that container.
3. Remove only the old Mumble image override from COMPOSE_FILE or your explicit Compose file list. Keep the existing database, proxy, network and project selection. If that overlay also declares an external bridge, retain its network declaration when the host depends on that bridge. Keep the gateway address stable. A Compose teardown that recreates a bridge can change the address or break the host listener. Use in-place upgrades.
4. Set `CONNECTORS_MUMBLE_DRIVER=php` in `.env` for an explicit choice. The old CONNECTORS_PYTHON and CONNECTORS_ICE_SLICE settings are ignored in this mode. Keep the original files until verification. Run these commands from the SeAT Docker directory.

~~~sh
docker compose config --images
docker compose up -d --no-deps --force-recreate front worker scheduler
~~~

Confirm the three application images are `ghcr.io/eveseat/seat:5` before recreating them. Wait for SeAT startup to finish. Leave existing connectors enabled. Disabling a connector or pressing Reset can revoke access and delete registrations.

## Verify

~~~sh
docker compose exec -T front composer show clarynaa/connector-services
docker compose exec -T front php artisan connector-services:mumble-check
docker compose exec -T scheduler php artisan connector-services:mumble-check
~~~

Expect version 1.4.0 or later and a `(php): read` result for each enabled Mumble connector. The check only reads root groups. It makes no registration or ACL changes and cannot prove write access. To check a disabled connector by its local SeAT ID, add `--server=ID`. Check one existing pilot with **Info → Sync now** and verify the same login and group access. The normal five-minute schedule also retries failed links.

On failure, verify the private host address, host firewall, listener, virtual server ID, write secret and active Compose configuration. The administrative port is separate from the client voice port. Keep Ice private. Plain TCP sends the Ice secret and registration passwords without transport encryption. Use a protected tunnel for cross-host traffic.

## Transports and rollback

- `auto` (default) uses PHP for a single `Meta:tcp -h HOST -p PORT` proxy with a hostname or IPv4 address. Other proxy formats use the original Python helper. Transport selection happens before a request. A failed write is never replayed through another driver.
- `php` requires that exact proxy format and working PHP TCP streams. The implementation supports the Mumble registration and root group operations used by this connector. It does not implement general Ice features such as TLS endpoints, compression or routing through a separate object adapter.
- `python` uses the previous local helper, Python 3, ZeroC Ice 3.7 bindings and the matching MumbleServer.ice or Murmur.ice file. This option supports installations with other proxy settings. Retain the custom runtime and configure CONNECTORS_PYTHON and CONNECTORS_ICE_SLICE for this mode.

To revert to a previously working Python deployment, restore the old Compose selection and runtime settings, set `CONNECTORS_MUMBLE_DRIVER=python` and recreate the same three app containers. Keep the database, APP_KEY and Mumble registrations. No plugin migration rollback is required.

For future updates on the PHP transport, use the standard SeAT image. Keep the host's private Ice endpoint reachable, then run the read-only check after each upgrade.
