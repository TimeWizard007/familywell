<?php

namespace Modules\Wallet\Mcp;

use App\Mcp\Tool;
use App\Support\Search\SearchSources;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\Wallet\WalletCard;
use Modules\Wallet\WalletCardAccess;

#[IsReadOnly]
class Search extends Tool
{
    protected string $module = 'wallet';

    protected string $name = 'wallet_search';

    protected string $description = 'Use this when the user is looking for a wallet card by name, cardholder or notes they can see. Read-only.';

    protected string $title = 'Search wallet cards';

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description('Text to find in the card name, cardholder or notes.')->required(),
            ...$this->pageSchema($schema),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $q = trim((string) $request->validate(['query' => ['required', 'string', 'max:255']])['query']);
        $query = SearchSources::ilike(
            WalletCardAccess::visibleQuery($this->user())->with(['cardholder', 'owner']),
            ['name', 'cardholder_name', 'notes', 'provider_name'],
            $q
        )->orderBy('name')->orderBy('id');
        $page = $this->page($query, $request);

        return Response::structured([
            'cards' => $page['items']->map(fn (WalletCard $card) => CardData::payload($card))->values(),
            'next_cursor' => $page['next_cursor'],
        ]);
    }
}
