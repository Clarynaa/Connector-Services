<?php

namespace SeatPlugins\ConnectorServices\Mumble;

use RuntimeException;

/** Mumble's built-in registration system and root groups over private TCP. */
final class NativeClient
{
    public function __construct(private readonly IceConnection $ice) {}

    public function request(array $input): ?array
    {
        if (isset($input['roster'])) {
            $groups = (new RootAcl($this->ice))->memberships();
            $rows = [];
            foreach ($this->matchingNames('') as $id => $name) {
                $rows[] = ['id' => $id, 'name' => $name, 'roles' => $groups[$id] ?? []];
            }
            return $rows;
        }
        if (isset($input['unassign'])) {
            $id = $input['uid'];
            if ($id <= 0 || $this->registration($id) !== $input['name']) {
                throw new RuntimeException('Mumble registration changed');
            }
            (new RootAcl($this->ice))->reconcile($id, [$input['unassign']], []);
            return null;
        }

        if (isset($input['groups'])) {
            return (new RootAcl($this->ice))->names();
        }
        if (isset($input['create_group'])) {
            (new RootAcl($this->ice))->create($input['create_group']);
            return ['name' => $input['create_group']];
        }

        $uid = $input['uid'] ?? null;
        $name = $input['name'];
        $password = $input['password'];
        if ($uid !== null) {
            try {
                $name = $this->registration($uid);
            } catch (InvalidUser $e) {
                if ($input['remove']) {
                    return null; // retry after an interrupted unlink
                }
                throw $e;
            }
        } else {
            if (isset($input['rename'])) {
                throw new RuntimeException('Missing registration ID');
            }
            // Recover an interrupted first join or an older link without a numeric ID.
            $uid = array_search($name, $this->matchingNames($name), true);
            if ($uid === false) {
                if ($input['remove']) {
                    return null;
                }
                // UserInfoMap: UserName = 0, UserPassword = 4.
                $args = "\2\0".Buffer::text($name)."\4".Buffer::text($password);
                $result = $this->ice->call('registerUser', $args, false);
                $uid = $result->int();
                $result->finish();
            }
        }
        $verify = $this->ice->call('verifyPassword', Buffer::text($name).Buffer::text($password));
        if ($uid <= 0 || $verify->int() !== $uid) {
            throw new RuntimeException('Invalid Mumble registration');
        }
        $verify->finish();

        if (isset($input['rename'])) {
            $target = $input['rename'];
            if ($input['remove'] || trim($target) === '') {
                throw new RuntimeException('Invalid Mumble rename');
            }
            if ($target !== $name) {
                foreach ($this->matchingNames($target) as $other => $existing) {
                    if ($other !== $uid && mb_strtolower($existing) === mb_strtolower($target)) {
                        throw new RuntimeException('Mumble name already in use');
                    }
                }
                $this->ice->call('updateRegistration', pack('V', $uid)."\1\0".Buffer::text($target))->finish();
                $name = $this->registration($uid);
            }
        } else {
            (new RootAcl($this->ice))->reconcile($uid, $input['managed'], $input['roles']);
            if ($input['remove']) {
                foreach ($this->sessions($uid) as $session) {
                    $this->ice->call('kickUser', pack('V', $session).Buffer::text('SeAT'), false)->finish();
                }
                $this->ice->call('unregisterUser', pack('V', $uid), false)->finish();
                return null;
            }
        }
        return compact('uid', 'name');
    }

    private function matchingNames(string $name): array
    {
        $in = $this->ice->call('getRegisteredUsers', Buffer::text($name));
        $result = [];
        for ($n = $in->length(); $n > 0; $n--) {
            $id = $in->int();
            $result[$id] = $in->string();
        }
        $in->finish();
        return $result;
    }

    private function registration(int $uid): string
    {
        $in = $this->ice->call('getRegistration', pack('V', $uid));
        for ($n = $in->length(); $n > 0; $n--) {
            $field = ord($in->take(1));
            $value = $in->string();
            if ($field === 0) {
                $name = $value;
            }
        }
        $in->finish();
        return $name ?? throw new RuntimeException('Invalid Mumble registration');
    }

    /** Validate the entire UserMap before acting on any session. */
    private function sessions(int $uid): array
    {
        $in = $this->ice->call('getUsers');
        $result = [];
        for ($n = $in->length(); $n > 0; $n--) {
            $key = $in->int();
            $session = $in->int();
            $id = $in->int();
            if ($session !== $key) {
                throw new RuntimeException('Invalid Mumble session');
            }
            $in->take(11); // seven flags and channel
            $in->string(); // name
            $in->take(20); // online seconds, bandwidth, version, version2
            for ($i = 0; $i < 7; $i++) {
                $in->string(); // release, OS, OS version, identity, context, comment, address
            }
            $in->take(13); // TCP only, idle seconds, UDP and TCP ping
            if ($id === $uid) {
                $result[] = $session;
            }
        }
        $in->finish();
        return $result;
    }
}
