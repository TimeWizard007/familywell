<?php

use App\Support\Tenancy\CurrentFamily;
use Modules\Wallet\WalletCard;

function walletToken(int $members = 2): array
{
    [$family, $users] = mcpFamily(['wallet'], $members);
    $token = mcpConnect($users[0], $family->id, ['wallet' => 'read'])['access_token'];

    return [$family, $users, $token];
}

it('lists and searches only wallet cards the token user can see', function () {
    [$family, $users, $token] = walletToken();
    CurrentFamily::set($family->id);

    $private = WalletCard::create([
        'owner_user_id' => $users[1]->id, 'created_by' => $users[1]->id, 'type' => 'loyalty',
        'name' => 'Hidden library', 'card_number' => 'HID-9999', 'code_payload' => 'HID-9999',
        'last4' => '9999', 'visibility' => 'private',
    ]);
    $shared = WalletCard::create([
        'owner_user_id' => $users[1]->id, 'created_by' => $users[1]->id, 'type' => 'membership',
        'name' => 'Family gym', 'card_number' => 'GYM-1111', 'code_payload' => 'GYM-1111',
        'last4' => '1111', 'visibility' => 'family',
    ]);

    $shared->update(['provider_url' => 'https://gym.example/members']);

    [, $list] = mcpTool($token, 'wallet_list');
    expect(collect($list['cards'])->pluck('name')->all())->toBe(['Family gym'])
        ->and($list['cards'][0])->not->toHaveKey('number')
        ->and($list['cards'][0])->not->toHaveKey('provider_url');

    expect(mcpTool($token, 'wallet_search', ['query' => 'Hidden'])[1]['cards'])->toBe([])
        ->and(mcpTool($token, 'wallet_get', ['card_id' => $private->id])[0])->toBeTrue()
        ->and(mcpTool($token, 'wallet_get', ['card_id' => $shared->id])[1]['number'])->toBe('GYM-1111')
        ->and(mcpTool($token, 'wallet_get', ['card_id' => $shared->id])[1]['provider_url'])->toBe('https://gym.example/members');
});
