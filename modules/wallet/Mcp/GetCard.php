<?php

namespace Modules\Wallet\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetCard extends Tool
{
    protected string $module = 'wallet';

    protected string $name = 'wallet_get';

    protected string $description = 'Use this when the user wants to read one wallet card they can see, including its number. Read-only.';

    protected string $title = 'Get wallet card';

    public function schema(JsonSchema $schema): array
    {
        return ['card_id' => $schema->integer()->description('Card id, from wallet_list or wallet_search.')->required()];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $card = CardData::card($this->user(), $request->get('card_id'));

        return $card ? Response::structured(CardData::payload($card, true)) : $this->notFound('Card');
    }
}
