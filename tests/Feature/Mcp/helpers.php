<?php

// Helpers shared by several test files. In their own file (require_once) so a parallel run (pest --parallel),
// where a worker may never load the file that used to hold them, still finds them.

// A connected shopping token for the first member of a family with the module enabled.
function shoppingToken(int $members = 2): array
{
    [$family, $users] = mcpFamily(['shopping'], $members);
    $token = mcpConnect($users[0], $family->id, ['shopping' => 'write'])['access_token'];

    return [$family, $users, $token];
}
