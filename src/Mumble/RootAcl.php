<?php

namespace SeatPlugins\ConnectorServices\Mumble;

use RuntimeException;

/** Parse only the parts of the root ACL that the connector may edit. */
final class RootAcl
{
    private string $rules;
    private array $groups = [];
    private string $inherit;

    public function __construct(private readonly IceConnection $ice)
    {
        $in = $ice->call('getACL', pack('V', 0));
        // ACLList: flags, user ID, group name, allow mask, deny mask.
        for ($n = $in->length(); $n > 0; $n--) {
            $in->take(7);
            $in->string();
            $in->take(8);
        }
        $this->rules = $in->since(0);
        for ($n = $in->length(); $n > 0; $n--) {
            $name = $in->string();
            $flags = $in->take(3);
            $add = $in->take(4 * $in->length());
            $start = $in->position();
            $in->take(4 * $in->length()); // exclusions
            $in->take(4 * $in->length()); // effective membership
            $tail = $in->since($start);
            $this->groups[] = compact('name', 'flags', 'add', 'tail');
        }
        $this->inherit = $in->take(1);
        $in->finish();
    }

    public function names(): array
    {
        return array_column($this->groups, 'name');
    }

    public function memberships(): array
    {
        $members = [];
        foreach ($this->groups as $group) {
            foreach (unpack('V*', $group['add']) as $uid) {
                $members[$uid][] = $group['name'];
            }
        }
        return $members;
    }

    public function create(string $name): void
    {
        if (!preg_match('/^seat_[a-z0-9_-]{1,59}$/D', $name)
            || in_array($name, array_map('strtolower', $this->names()), true)) {
            throw new RuntimeException('Invalid or existing Mumble group');
        }
        $this->groups[] = ['name' => $name, 'flags' => "\0\1\1", 'add' => '', 'tail' => "\0\0"];
        $this->save();
        if (!in_array($name, (new self($this->ice))->names(), true)) {
            throw new RuntimeException('Group creation failed');
        }
    }

    public function reconcile(int $uid, array $managed, array $wanted): void
    {
        $changed = false;
        foreach ($this->groups as &$group) {
            if (!in_array($group['name'], $managed, true)) {
                continue;
            }
            $grant = in_array($group['name'], $wanted, true);
            $before = $group['add'];
            $after = '';
            // IDs are fixed-width. Preserve other entries byte for byte.
            for ($offset = 0; $offset < strlen($before); $offset += 4) {
                $id = substr($before, $offset, 4);
                if ($id !== pack('V', $uid)) {
                    $after .= $id;
                } elseif ($grant) {
                    $after .= $id;
                    $grant = false;
                }
            }
            if ($grant) {
                $after .= pack('V', $uid);
            }
            if ($after !== $before) {
                $group['add'] = $after;
                $changed = true;
            }
        }
        unset($group);
        if ($changed) {
            $this->save();
        }
        if (array_diff($wanted, $this->names())) {
            throw new RuntimeException('Missing Mumble group');
        }
    }

    private function save(): void
    {
        $args = pack('V', 0).$this->rules.Buffer::size(count($this->groups));
        foreach ($this->groups as $group) {
            $args .= Buffer::text($group['name']).$group['flags']
                .Buffer::size(intdiv(strlen($group['add']), 4)).$group['add'].$group['tail'];
        }
        $this->ice->call('setACL', $args.$this->inherit)->finish();
    }
}
