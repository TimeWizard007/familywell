<?php

namespace Modules\Wallet\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\Wallet\WalletCard;
use Modules\Wallet\WalletCardAccess;

#[IsReadOnly]
class ListCards extends Tool
{
    protected string $module = 'wallet';

    protected string $name = 'wallet_list';

    protected string $description = 'Use this when the user wants to browse family wallet cards they can see. Returns compact card tiles without full numbers. Read-only.';

    protected string $title = 'List wallet cards';

    public function schema(JsonSchema $schema): array
    {
        return $this->pageSchema($schema);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $query = WalletCardAccess::visibleQuery($this->user())->with(['cardholder', 'owner'])->orderBy('name')->orderBy('id');
        $page = $this->page($query, $request);

        return Response::structured([
            'cards' => $page['items']->map(fn (WalletCard $card) => CardData::payload($card))->values(),
            'next_cursor' => $page['next_cursor'],
        ]);
    }
}
