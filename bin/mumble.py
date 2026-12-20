"""Local Ice client for Mumble. Read credentials from stdin only."""
import importlib
import json
import os
import re
import shlex
import sys


def synchronize(server, api, request):
    if request.get("roster"):
        groups = server.getACL(0)[1]
        return [{"id": uid, "name": name, "roles": [g.name for g in groups if uid in g.add]}
                for uid, name in server.getRegisteredUsers("").items()]
    if "unassign" in request:
        uid = request["uid"]
        if uid <= 0 or server.getRegistration(uid)[api.UserInfo.UserName] != request["name"]:
            raise ValueError("Mumble registration changed")
        acls, groups, inherit = server.getACL(0)
        for group in groups:
            if group.name == request["unassign"] and uid in group.add:
                group.add = [i for i in group.add if i != uid]
                server.setACL(0, acls, groups, inherit)
                break
        return
    if request.get("groups"):
        return [group.name for group in server.getACL(0)[1]]
    if "create_group" in request:
        target = request["create_group"]
        if not re.fullmatch(r"seat_[a-z0-9_-]{1,59}", target):
            raise ValueError("Invalid automatic group")
        acls, groups, inherit = server.getACL(0)
        if any(g.name.casefold() == target.casefold() for g in groups):
            raise ValueError("Group already exists")
        groups.append(api.Group(name=target, inherit=True, inheritable=True, add=[], remove=[]))
        server.setACL(0, acls, groups, inherit)
        if not any(g.name == target for g in server.getACL(0)[1]):
            raise ValueError("Group creation failed")
        return {"name": target}

    name = request["name"]
    info = api.UserInfo
    uid = request.get("uid")
    rename = request.get("rename")
    if uid is not None:
        try:
            name = server.getRegistration(uid)[info.UserName]
        except api.InvalidUserException:
            if request["remove"]:
                return
            raise
    else:
        # Only legacy links and new registrations use the generated login.
        if rename is not None:
            raise ValueError("Missing registration ID")
        registrations = server.getRegisteredUsers(name)
        uid = next((key for key, value in registrations.items() if value == name), None)
        if uid is None:
            if request["remove"]:
                return
            uid = server.registerUser({info.UserName: name, info.UserPassword: request["password"]})
    # A recycled ID or login must never grant access to a different account.
    if uid <= 0 or server.verifyPassword(name, request["password"]) != uid:
        raise ValueError("Invalid registration")

    if rename is not None:
        if request["remove"] or not rename.strip():
            raise ValueError("Invalid rename")
        if name != rename:
            if any(k != uid and v.casefold() == rename.casefold()
                   for k, v in server.getRegisteredUsers(rename).items()):
                raise ValueError("Login in use")
            server.updateRegistration(uid, {info.UserName: rename})
            name = server.getRegistration(uid)[info.UserName]
        return {"uid": uid, "name": name}

    acls, groups, inherit = server.getACL(0)
    wanted = set(request["roles"])
    managed = set(request["managed"])
    missing = wanted.difference(group.name for group in groups)
    changed = False
    for group in groups:
        if group.name not in managed:
            continue
        if group.name in wanted and uid not in group.add:
            group.add = list(group.add) + [uid]
            changed = True
        if group.name not in wanted and uid in group.add:
            group.add = [member for member in group.add if member != uid]
            changed = True
    if changed:
        server.setACL(0, acls, groups, inherit)
    if missing:
        raise ValueError("Missing root group")
    if request["remove"]:
        for user in server.getUsers().values():
            if user.userid == uid:
                server.kickUser(user.session, "SeAT")
        server.unregisterUser(uid)
        return
    return {"uid": uid, "name": name}


def main():
    import Ice
    request = json.load(sys.stdin)
    includes = os.getenv("ICE_SLICE_DIR") or Ice.getSliceDir()
    prefix = "-I" + shlex.quote(includes) + " " if includes else ""
    Ice.loadSlice(prefix + shlex.quote(request["slice"]))
    try:
        api = importlib.import_module("Murmur")
    except ModuleNotFoundError:
        api = importlib.import_module("MumbleServer")
    props = Ice.createProperties()
    props.setProperty("Ice.ImplicitContext", "Shared")
    init = Ice.InitializationData()
    init.properties = props
    with Ice.initialize(init) as ice:
        ice.getImplicitContext().put("secret", request["token"])
        meta = api.MetaPrx.checkedCast(ice.stringToProxy(request["proxy"]))
        print(json.dumps(synchronize(meta.getServer(request["server"]), api, request)))


if __name__ == "__main__":
    main()
