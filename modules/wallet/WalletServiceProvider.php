<?php

namespace Modules\Wallet;

use App\Models\User;
use App\Support\Add\AddKinds;
use App\Support\Dashboard\DashboardSummaries;
use App\Support\Engagement;
use App\Support\Mcp\McpTools;
use App\Support\Search\SearchSources;
use App\Support\Trash\Trash;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Notifications\NotificationCategories;
use Modules\Wallet\Console\NotifyWallet;

class WalletServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->commands([NotifyWallet::class]);
    }

    public function boot(): void
    {
        DashboardSummaries::register('wallet', function (int $userId) {
            $user = User::query()->find($userId);

            return ['key' => 'dashboard.sum_wallet', 'params' => ['count' => WalletCardAccess::visibleQuery($user)->count()]];
        });
        Engagement::track('wallet', WalletCard::class);
        AddKinds::last('wallet', fn (User $u) => WalletCardAccess::visibleQuery($u)->where('created_by', $u->id)->latest('id')->value('name'));

        McpTools::register('wallet', 'Wallet', [
            Mcp\ListCards::class, Mcp\GetCard::class, Mcp\Search::class,
        ]);

        Trash::source('wallet', WalletTrash::class);
        Trash::register(WalletCard::class);

        NotificationCategories::register('wallet', 'Wallet', 'wallet');
        WalletShopping::listen();

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('wallet:notify')->hourly()->withoutOverlapping();
            $schedule->command('wallet:notify --retry')->everyTenMinutes()->withoutOverlapping();
        });

        SearchSources::register('wallet', function (string $q, int $userId) {
            $user = User::query()->find($userId);
            $cards = SearchSources::ilike(
                WalletCardAccess::visibleQuery($user),
                ['name', 'cardholder_name', 'notes', 'provider_name'],
                $q
            )->orderBy('name')->orderByDesc('id')->limit(20)->get();

            return $cards->map(fn (WalletCard $card) => [
                'module' => 'wallet',
                'title' => $card->name,
                'meta' => $card->last4 ? '•••• '.$card->last4 : ($card->kind ?: $card->type),
                'href' => "/m/wallet/{$card->id}",
                'icon' => 'credit-card',
            ])->values()->all();
        });

        Route::middleware(['web', 'auth', 'family', 'module:wallet'])
            ->prefix('m/wallet')
            ->name('wallet.')
            ->group(function () {
                Route::get('/', [WalletCardsController::class, 'index'])->name('index');
                Route::patch('/appearance', [WalletCardsController::class, 'updateAppearance'])->name('appearance.update');
                Route::get('/new', [WalletCardsController::class, 'create'])->name('create');
                Route::post('/', [WalletCardsController::class, 'store'])->name('store');
                Route::get('/shopping/suggestions', [WalletShoppingController::class, 'suggestions'])->name('shopping.suggestions');
                Route::get('/shopping/redeemable', [WalletShoppingController::class, 'redeemable'])->name('shopping.redeemable');
                Route::post('/shopping/redeem', [WalletShoppingController::class, 'redeem'])->name('shopping.redeem');
                Route::get('/shopping/items/{card}', [WalletShoppingController::class, 'checkout'])->name('shopping.checkout')->whereNumber('card');
                Route::get('/{card}', [WalletCardsController::class, 'show'])->name('show')->whereNumber('card');
                Route::get('/{card}/present', [WalletCardsController::class, 'present'])->name('present')->whereNumber('card');
                Route::get('/{card}/edit', [WalletCardsController::class, 'edit'])->name('edit')->whereNumber('card');
                Route::patch('/{card}', [WalletCardsController::class, 'update'])->name('update')->whereNumber('card');
                Route::delete('/{card}', [WalletCardsController::class, 'destroy'])->name('destroy')->whereNumber('card');
                Route::post('/{card}/favorite', [WalletCardsController::class, 'favorite'])->name('favorite')->whereNumber('card');
                Route::post('/{card}/redeem', [WalletCardsController::class, 'redeem'])->name('redeem')->whereNumber('card');
                Route::post('/{card}/redemptions/{redemption}/correct', [WalletCardsController::class, 'correct'])->name('correct')->whereNumber('card')->whereNumber('redemption');
                Route::post('/{card}/photos/{side}', [WalletCardsController::class, 'uploadPhoto'])->name('photo.upload')->whereNumber('card')->whereIn('side', ['front', 'back']);
                Route::get('/{card}/photos/{side}', [WalletCardsController::class, 'photo'])->name('photo.show')->whereNumber('card')->whereIn('side', ['front', 'back']);
                Route::delete('/{card}/photos/{side}', [WalletCardsController::class, 'deletePhoto'])->name('photo.delete')->whereNumber('card')->whereIn('side', ['front', 'back']);
            });
    }
}
