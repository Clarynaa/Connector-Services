"""Exercise the real client against a disposable loopback Ice server."""
import importlib
import json
import os
from pathlib import Path
import shlex
import subprocess
import sys
import Ice

slice_file = Path(sys.argv[1]).resolve()
include = os.getenv("ICE_SLICE_DIR") or Ice.getSliceDir()
Ice.loadSlice("-I" + shlex.quote(include) + " " + shlex.quote(str(slice_file)))
api = importlib.import_module(slice_file.stem)


class Voice(api.Server):
    users = {}
    kicked = []
    groups = [api.Group(name="scouts", add=[5]), api.Group(name="other", add=[9])]

    def getRegisteredUsers(self, name, current=None):
        return self.users

    def registerUser(self, info, current=None):
        assert not self.users and info[api.UserInfo.UserPassword] == "test-password"
        self.users[10] = info[api.UserInfo.UserName]
        return 10

    def getRegistration(self, uid, current=None):
        if uid not in self.users:
            raise api.InvalidUserException()
        return {api.UserInfo.UserName: self.users[uid]}

    def verifyPassword(self, name, password, current=None):
        return 10 if password == "test-password" and self.users.get(10) == name else -1

    def updateRegistration(self, uid, info, current=None):
        assert uid == 10 and list(info) == [api.UserInfo.UserName]
        self.users[uid] = info[api.UserInfo.UserName]

    def getACL(self, channel, current=None):
        return [], self.groups, True

    def setACL(self, channel, acls, groups, inherit, current=None):
        assert channel == 0 and inherit
        self.groups = groups

    def getUsers(self, current=None):
        return {s: api.User(session=s, userid=uid, name="Pilot", address=(0,)*16)
                for s, uid in [(42, 10), (43, 20)]}

    def kickUser(self, session, reason, current=None):
        assert session == 42 and reason == "SeAT"
        self.kicked.append(session)

    def unregisterUser(self, uid, current=None):
        del self.users[uid]


class Meta(api.Meta):
    def getServer(self, number, current=None):
        assert number == 1 and current.ctx["secret"] == "ice-test"
        return remote


def run(remove, reject=False, legacy=False, **extra):
    data = {
        "slice": str(slice_file), "proxy": str(proxy), "token": "ice-test",
        "server": 1, "name": "seat-10", "password": "test-password",
        "managed": ["scouts"], "roles": [] if remove else ["scouts"], "remove": remove,
    }
    data.update(extra)
    if legacy or "--legacy" in sys.argv:
        command = [sys.executable, Path(__file__).resolve().parents[1]/"bin/mumble.py"]
    else:
        data["proxy"] = "Meta:tcp -h 127.0.0.1 -p " + str(proxy.ice_getEndpoints()[0].getInfo().port)
        command = ["php", Path(__file__).resolve().with_name("mumble-client.php")]
    proc = subprocess.run(command,
                   input=json.dumps(data), text=True, capture_output=True, timeout=10)
    if reject:
        assert proc.returncode != 0
        return
    assert proc.returncode == 0, proc.stderr
    return json.loads(proc.stdout)


with Ice.initialize() as ice:
    adapter = ice.createObjectAdapterWithEndpoints("Test", "tcp -h 127.0.0.1 -p 0")
    voice = Voice()
    remote = api.ServerPrx.uncheckedCast(adapter.addWithUUID(voice))
    proxy = adapter.add(Meta(), Ice.stringToIdentity("Meta"))
    adapter.activate()
    assert "seat_7_scouts" not in run(False, groups=True)
    run(False, reject=True, create_group="admin")
    assert run(False, create_group="seat_7_scouts") == {"name": "seat_7_scouts"}
    run(False, reject=True, create_group="seat_7_scouts")
    assert not voice.users and len(voice.groups) == 3 and voice.groups[-1].inheritable
    run(False, legacy=True, roles=["seat_7_scouts"], managed=["seat_7_scouts"])
    assert voice.groups[-1].add == [10]
    assert run(False, roster=True) == [{"id": 10, "name": "seat-10", "roles": ["seat_7_scouts"]}]
    run(False, uid=10, name="wrong", unassign="seat_7_scouts", reject=True)
    assert voice.groups[-1].add == [10]
    run(False, uid=10, unassign="seat_7_scouts")
    assert not voice.groups[-1].add and not voice.kicked and voice.users[10] == "seat-10"
    run(False, roles=["seat_7_scouts"], managed=["seat_7_scouts"])
    run(False, roles=[], managed=["seat_7_scouts"])
    assert not voice.groups[-1].add
    assert voice.users == {10: "seat-10"}  # reused the Python-created registration
    run(False)
    run(False)
    assert voice.users == {10: "seat-10"}
    assert voice.groups[0].add == [5, 10] and voice.groups[1].add == [9]
    voice.users[20] = "[XYZ] Taken"
    run(False, uid=10, rename="[XYZ] Taken", reject=True)
    run(False, uid=10, rename="[XYZ] Pilot", password="wrong", reject=True)
    assert voice.users == {10: "seat-10", 20: "[XYZ] Taken"}
    del voice.users[20]
    expected = {"uid": 10, "name": "[XYZ] Pilot"}
    assert run(False, uid=10, rename=expected["name"]) == expected
    assert run(False, uid=10) == expected  # stale local login after interrupted write
    assert voice.groups[0].add == [5, 10]
    run(True, uid=10)
    run(True, uid=10)
    assert not voice.users and voice.groups[0].add == [5]
    assert voice.kicked == [42]
    assert run(False) == {"uid": 10, "name": "seat-10"}
    voice.groups[1].add = list(range(300))
    run(False, uid=10, roles=[])
    assert voice.groups[1].add == list(range(300))
    run(True, uid=10)
    print("PASS", slice_file.name, "registration, role sync, safe rename, collision, reset and retry")
