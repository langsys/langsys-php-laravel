<?php

namespace Langsys\Laravel\Tests\Contract;

use LogicException;

/**
 * One instance of a seeded world: what a contract test case needs to reach it, and to name itself
 * to the forwarder (CONF-2).
 *
 * Its projects and keys are named by role, as the seed module declares them. `declared` is what
 * the instance's seed holds, for the check that it landed before the case acts.
 */
final class World
{
    /**
     * @param  array<string, string>  $projects  project id by role
     * @param  array<string, string>  $keys  raw key by role
     * @param  array<string, string>  $keyIds  key id by role
     * @param  array<string, array{token: string, device_id: string}>  $users  the owner of each project, by the project's role
     * @param  array{projects: array, keys: array}  $declared
     */
    public function __construct(
        public readonly string $name,
        public readonly string $address,
        public readonly string $moved,
        private readonly array $projects,
        private readonly array $keys,
        private readonly array $keyIds,
        private readonly array $users,
        public readonly array $declared,
    ) {
    }

    public function project(string $role = 'p1'): string
    {
        return $this->_lookup($this->projects, 'project', $role);
    }

    public function key(string $role): string
    {
        return $this->_lookup($this->keys, 'key', $role);
    }

    public function keyId(string $role): string
    {
        return $this->_lookup($this->keyIds, 'key', $role);
    }

    /**
     * The seeded user who owns the project, as the user routes take them.
     *
     * @return array{token: string, device_id: string}
     */
    public function user(string $role = 'p1'): array
    {
        return $this->_lookup($this->users, 'user', $role);
    }

    /**
     * What names this case to the forwarder: its keys, projects and user tokens.
     *
     * @return array{keys: list<string>, projects: list<string>, tokens: list<string>}
     */
    public function names(): array
    {
        return [
            'keys'     => array_values($this->keys),
            'projects' => array_values($this->projects),
            'tokens'   => array_values(array_map(fn (array $user) => $user['token'], $this->users)),
        ];
    }

    private function _lookup(array $table, string $kind, string $role): mixed
    {
        if (!array_key_exists($role, $table)) {
            throw new LogicException("{$this->name} has no $kind $role");
        }

        return $table[$role];
    }
}
