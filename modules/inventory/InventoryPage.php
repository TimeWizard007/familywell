<?php

namespace Modules\Inventory;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Bounded list pagination. Search and filters apply to the full authorized query before a page is cut.
 */
final class InventoryPage
{
    public const DEFAULT = 50;

    public const MAX = 200;

    /**
     * @return array{items: Collection, page: array{page:int,perPage:int,total:int,hasMore:bool,nextPage:?int}}
     */
    public static function take(Builder $query, Request $request, int $default = self::DEFAULT, string $pageKey = 'page'): array
    {
        $per = max(1, min(self::MAX, (int) ($request->query('per_page') ?: $default)));
        $page = max(1, (int) ($request->query($pageKey) ?: 1));
        $total = (clone $query)->toBase()->getCountForPagination();
        $items = $query->forPage($page, $per)->get();

        return [
            'items' => $items,
            'page' => [
                'page' => $page,
                'perPage' => $per,
                'total' => $total,
                'hasMore' => ($page * $per) < $total,
                'nextPage' => ($page * $per) < $total ? $page + 1 : null,
            ],
        ];
    }

    /**
     * @param  Collection<int, mixed>|\Illuminate\Database\Eloquent\Collection<int, mixed>  $rows
     * @return array{items: list<mixed>, page: array{page:int,perPage:int,total:int,hasMore:bool,nextPage:?int}}
     */
    public static function slice($rows, Request $request, int $default = self::DEFAULT, string $pageKey = 'page'): array
    {
        $per = max(1, min(self::MAX, (int) ($request->query('per_page') ?: $default)));
        $page = max(1, (int) ($request->query($pageKey) ?: 1));
        $all = collect($rows)->values();
        $total = $all->count();
        $items = $all->forPage($page, $per)->values();

        return [
            'items' => $items->all(),
            'page' => [
                'page' => $page,
                'perPage' => $per,
                'total' => $total,
                'hasMore' => ($page * $per) < $total,
                'nextPage' => ($page * $per) < $total ? $page + 1 : null,
            ],
        ];
    }
}
