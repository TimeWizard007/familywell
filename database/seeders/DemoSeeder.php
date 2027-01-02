<?php

namespace Database\Seeders;

use App\Models\Family;
use App\Models\User;
use App\Support\Demo\DemoFamily;
use App\Support\Media\StoredImage;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Calendar\CalendarEvent;
use Modules\Calendar\CalendarReminders;
use Modules\Calendar\CalendarReminderSettings;
use Modules\Calendar\CalendarSubscription;
use Modules\Calendar\CalendarSubscriptionEvent;
use Modules\Contacts\Person;
use Modules\Days\Day;
use Modules\ExpenseImport\ImportBatch;
use Modules\ExpenseImport\Importer;
use Modules\ExpenseImport\ImportSetting;
use Modules\ImportantTodos\ImportantFlag;
use Modules\Inventory\InventoryAsset;
use Modules\Inventory\InventoryAssetCare;
use Modules\Inventory\InventoryAssets;
use Modules\Inventory\InventoryBarcodes;
use Modules\Inventory\InventoryCategory;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryMovement;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventorySetting;
use Modules\Inventory\InventoryStock;
use Modules\Inventory\ProductCategoryMemory;
use Modules\Notes\Folder;
use Modules\Notes\Note;
use Modules\Notifications\NotificationCategories;
use Modules\Notifications\PushAlert;
use Modules\Projects\Project;
use Modules\Projects\ProjectLink;
use Modules\Recipes\Recipe;
use Modules\Shopping\DepartmentCatalog;
use Modules\Shopping\Quantity;
use Modules\Shopping\ShoppingItem;
use Modules\Shopping\ShoppingList;
use Modules\Shopping\ShoppingShop;
use Modules\Shopping\ShoppingUnit;
use Modules\Spending\Spend;
use Modules\Spending\SpendCategory;
use Modules\Spending\SpendEvent;
use Modules\Spending\SpendSetting;
use Modules\Tasks\Task;
use Modules\Tasks\TaskList;
use Modules\Vehicles\FuelCard;
use Modules\Vehicles\FuelCardPeriods;
use Modules\Vehicles\FuelCardUsageService;
use Modules\Vehicles\FuelRefuel;
use Modules\Vehicles\Vehicle;
use Modules\Vehicles\VehicleFuelEntry;
use Modules\Vehicles\VehicleSetting;
use Modules\Wallet\WalletCard;
use Modules\Wallet\WalletCardFavorite;
use Modules\Wallet\WalletCardMember;
use Modules\Wallet\WalletCardRedemption;

/**
 * The public demo family ("The Millers", a US household of 2 parents + 3 kids), filled across every
 * module. Idempotent and deterministic: running it again wipes the demo family's data (DemoFamily::wipe)
 * and rebuilds exactly the same rows, so the demo looks identical after every hourly `demo:reset`.
 * Dates are relative to today (so "this month" and "due" always mean something), which is the only
 * input — no randomness anywhere.
 *
 * First run creates the family (flagged is_demo) and its member users; later runs refresh them in place
 * (same family id, same user ids), so visitor sessions and the /demo entry keep working.
 */
class DemoSeeder extends Seeder
{
    // The demo family's zone (families.timezone): the lead picked Bucharest, the team's own zone.
    public const DEMO_TIMEZONE = 'Europe/Bucharest';

    public const FAMILY_NAME = 'The Millers';

    /** The account /demo signs visitors in as (the family owner). */
    public const OWNER_EMAIL = 'demo@familywell.co';

    /** @var list<array{name:string,email:string,role:string,birthday:string}> */
    public const MEMBERS = [
        ['name' => 'Sarah Miller', 'email' => self::OWNER_EMAIL, 'role' => 'admin', 'birthday' => '1984-03-14'],
        ['name' => 'David Miller', 'email' => 'demo-david@familywell.co', 'role' => 'admin', 'birthday' => '1982-07-22'],
        ['name' => 'Emma Miller', 'email' => 'demo-emma@familywell.co', 'role' => 'member', 'birthday' => '2012-05-09'],
        ['name' => 'Noah Miller', 'email' => 'demo-noah@familywell.co', 'role' => 'member', 'birthday' => '2016-10-30'],
        // A leap-day kid: guarantees Feb 29 is a birthday even before the generated contacts.
        ['name' => 'Lily Miller', 'email' => 'demo-lily@familywell.co', 'role' => 'member', 'birthday' => '2020-02-29'],
        ['name' => 'Maya Miller', 'email' => 'demo-maya@familywell.co', 'role' => 'teen', 'birthday' => '2011-08-18'],
    ];

    public const MODULES = [
        'shopping', 'spending', 'inventory', 'vehicles', 'tasks', 'notes', 'contacts', 'birthdays',
        'projects', 'notifications', 'important_todos', 'recurring_todos', 'task_reminders', 'calendar', 'recipes', 'expense_import', 'days', 'wallet',
    ];

    private Carbon $today;

    /**
     * Content language: 'en' for the public demo (always), or another locale for the localized familywell.org
     * screenshots, seeded on a local database only (DEMO_LOCALE=de, see config/familywell.php). Every visible
     * string goes through t(); currency, units and the generated contact names follow the locale too.
     */
    private string $locale = 'en';

    /** @var array{strings?: array<string,string>, first?: list<string>, last?: list<string>, holidays?: array{url:string,timezone:string}} */
    private array $lang = [];

    /** @var array<string, User> keyed by first name */
    private array $u = [];

    public function run(): void
    {
        // The demo family's own day (it lives in DEMO_TIMEZONE), so "due today" rows land on its Today.
        $this->today = Carbon::parse(now(self::DEMO_TIMEZONE)->toDateString());
        $this->locale = (string) config('familywell.demo_locale', 'en');
        $this->lang = $this->locale === 'en' ? [] : require database_path("seeders/demo/{$this->locale}.php");
        // Defaults the app names itself (e.g. the "Others" spending list) come from Translations::get() in the
        // app locale, which is 'en' in a console run. The German screenshot family needs them in German.
        app()->setLocale($this->locale);

        // The ONLY way the demo family is found. Throws on 2+ flagged rows; null means first run.
        $family = DemoFamily::locate();

        DB::transaction(function () use ($family) {
            $family = $this->family($family);
            CurrentFamily::set($family->id); // BelongsToFamily fills family_id / scopes queries below

            $this->modules($family);
            $this->shopping();
            $this->spending();
            $this->expenseImport();
            $this->inventory($family);
            $this->vehicles($family);
            $this->tasks();
            $this->notes();
            $this->projects();
            $this->calendar();
            $this->recipes();
            $this->people();
            $this->days();
            $this->wallet();
            $this->notifications();
        });

        CurrentFamily::forget();
    }

    // ---- Family + members ----------------------------------------------------------------------------

    private function family(?Family $family): Family
    {
        // Members are matched by email so their ids survive a reset (sessions, shares, /demo all keep
        // working). Passwords are random (the only way in is the /demo route), except the owner's when
        // familywell.demo_password is set: that's the app-directory reviewers' login.
        foreach (self::MEMBERS as $m) {
            $user = User::updateOrCreate(['email' => $m['email']], [
                'name' => $this->t($m['name']),
                'password' => ($m['email'] === self::OWNER_EMAIL ? config('familywell.demo_password') : null) ?: Str::random(40),
                'locale' => $this->locale,
                'theme' => null,
                'notification_prefs' => null,
            ]);
            // Not fillable on User, so updateOrCreate silently dropped it and demo@familywell.co stayed unverified,
            // which sent /demo visitors to the "Verify email" page. forceFill sets it on every reset.
            $user->forceFill(['email_verified_at' => $this->today])->save();
            $this->u[Str::before($m['name'], ' ')] = $user;
        }
        $owner = $this->u['Sarah'];

        if (! $family) {
            $family = new Family;
        } else {
            // Refresh: drop everything the family owns (scoped to its id, flag re-checked inside).
            DemoFamily::wipe($family);
        }

        $family->forceFill([
            'name' => $this->t(self::FAMILY_NAME),
            'description' => $this->t('Public demo household. Poke around, change anything: it resets every night.'),
            'color' => Family::COLORS[0],
            'emoji' => '🏡',
            'theme' => null,
            'owner_id' => $owner->id,
            'is_demo' => true,
            // Its days follow this zone (FamilyClock); Bucharest is the team's own, so the demo reads like home.
            'timezone' => self::DEMO_TIMEZONE,
        ])->save();

        $family->members()->sync(
            collect(self::MEMBERS)->mapWithKeys(fn ($m) => [$this->u[Str::before($m['name'], ' ')]->id => ['role' => $m['role']]])->all()
        );

        // Per-user residue from the previous day's visitors (not family-scoped, so not in wipe()).
        $ids = collect($this->u)->pluck('id')->all();
        // The demo accounts belong to the demo family only. Safety net for the 2026-11-06 incident (a visitor's demo
        // session accepted a real family's invite, see FamilyInviteController::blockedFor): drop any other membership.
        DB::table('family_user')->whereIn('user_id', $ids)->where('family_id', '!=', $family->id)->delete();
        DB::table('notifications')->where('notifiable_type', User::class)->whereIn('notifiable_id', $ids)->delete();
        DB::table('entity_visits')->whereIn('user_id', $ids)->delete();
        DB::table('push_subscriptions')->where('subscribable_type', User::class)->whereIn('subscribable_id', $ids)->delete();

        return $family;
    }

    private function modules(Family $family): void
    {
        $registry = app(ModuleRegistry::class);
        $known = array_map(fn ($m) => $m->id, $registry->discover());
        foreach (array_intersect(self::MODULES, $known) as $id) {
            $registry->enable($id, $family->id);
        }
    }

    // ---- Expense import --------------------------------------------------------------------------------

    // Both ways in switched on, plus a statement waiting for review and two Apple Pay payments in Sarah's queue.
    // The statement rows show every case on the review screen: categories learned from the spends above,
    // a possible duplicate (the coffee already in Spending today), income, a transfer, a refund, an unknown shop.
    private function expenseImport(): void
    {
        $sarah = $this->u['Sarah'];
        ImportSetting::current()->update(['statements_enabled' => true, 'shortcut_enabled' => true]);
        $day = fn (int $ago) => $this->today->copy()->subDays($ago)->toDateString();
        $tx = fn (int $ago, float $usd, string $merchant, string $kind = 'expense', ?string $ref = null) => [
            'date' => $day($ago), 'amount' => (int) round($usd * 100), 'currency' => $this->currency(), 'merchant' => $this->t($merchant), 'reference' => $ref, 'kind' => $kind,
        ];

        $statement = ImportBatch::create(['user_id' => $sarah->id, 'source' => 'statement', 'status' => ImportBatch::REVIEW, 'bank' => $this->t('Wise'), 'filename' => 'wise-statement.csv']);
        Importer::stage($statement, [
            $tx(0, -6.45, 'Starbucks', ref: 'CARD-9001'),
            $tx(1, -63.12, "Trader Joe's", ref: 'CARD-9002'),
            $tx(2, -48.90, 'Shell', ref: 'CARD-9003'),
            $tx(3, -15.49, 'Netflix', ref: 'CARD-9004'),
            $tx(3, 3200.00, 'Paycheck', 'income', 'TRANSFER-9005'),
            $tx(4, -500.00, 'To savings', 'transfer', 'BALANCE-9006'),
            $tx(5, -27.30, 'Target', ref: 'CARD-9007'),
            $tx(5, 19.99, 'Amazon refund', 'refund', 'CARD-9008'),
        ], $this->currency(), $sarah);

        $queue = ImportBatch::create(['user_id' => $sarah->id, 'source' => 'shortcut', 'status' => ImportBatch::REVIEW, 'bank' => $this->t('Apple Pay')]);
        Importer::stage($queue, [$tx(0, -5.75, 'Blue Bottle Coffee'), $tx(0, -18.40, 'Uber')], $this->currency(), $sarah);
    }

    // ---- Shopping ------------------------------------------------------------------------------------

    private function shopping(): void
    {
        foreach ([['Costco', 'amber'], ['Target', 'red'], ["Trader Joe's", 'green'], ['Walmart', 'blue'], ['Whole Foods', 'green'], ['Corner Bakery', 'amber'], ['Local Bookstore', 'green'], ['Household Pharmacy', 'rose'], ['Neighborhood Cinema', 'violet'], ['P1 Rename Shop', 'blue'], ['P1 Merge Keep', 'green'], ['P1 Merge Away', 'amber']] as $i => [$name, $color]) {
            ShoppingShop::create(['name' => $this->t($name), 'icon' => 'store', 'color' => $color, 'position' => $i]);
        }
        $bakery = ShoppingShop::query()->where('name', $this->t('Corner Bakery'))->first();
        if ($bakery) {
            $bakery->forceFill(['logo_path' => $this->demoShopLogo('shop-corner-bakery')])->save();
        }

        $lists = [
            ['Weekly groceries', "Trader Joe's", 'green', 'cart', 'Sarah', [
                ['Bananas', '1 bunch', 'produce', true], ['Avocados', '4', 'produce', true], ['Baby spinach', '1 bag', 'produce', false],
                ['Whole milk', '1 gal', 'dairy', true], ['Eggs', '1 dozen', 'dairy', false], ['Greek yogurt', '2', 'dairy', false],
                ['Sourdough loaf', '1', 'bakery', false], ['Chicken thighs', '2 lb', 'meat', false],
                ['Frozen mango', '1 bag', 'frozen', true], ['Sparkling water', '12-pack', 'beverages', false],
                ['Olive oil', '1', 'pantry', false], ['Peanut butter', '1 jar', 'pantry', false],
                ['Banana chips', '1 bag', 'sweets', false],
            ]],
            ['Costco run', 'Costco', 'amber', 'store', 'David', [
                ['Paper towels', '12-pack', 'supplies', false], ['Rotisserie chicken', '1', 'meat', false],
                ['Kirkland almonds', '1', 'pantry', true], ['Dish soap', '2', 'household', false],
                ['Blueberries', '2 lb', 'produce', false], ['String cheese', '1 box', 'dairy', true],
                ['Laundry pods', '1', 'household', false], ['Coffee beans', '2.5 lb', 'pantry', false],
            ]],
            ['Back to school', 'Target', 'blue', 'gift', 'Sarah', [
                ['Composition notebooks', '6', 'other', true], ['#2 pencils', '2 packs', 'other', true],
                ['Backpack for Lily', '1', 'other', false], ['Glue sticks', '4', 'other', true],
                ['Lunch box', '1', 'other', false], ['Crayons (24)', '2', 'other', false],
            ]],
            ['Saturday dinner party', 'Whole Foods', 'green', 'party', 'David', [
                ['Salmon fillet', '3 lb', 'meat', false], ['Asparagus', '2 bunches', 'produce', false],
                ['Lemons', '4', 'produce', false], ['Baguette', '2', 'bakery', false],
                ['Vanilla ice cream', '1', 'frozen', false], ['Sauvignon blanc', '2 bottles', 'beverages', false],
            ]],
            ['Household odds and ends', 'Walmart', 'amber', 'home', 'Sarah', [
                ['AA batteries', '1 pack', 'supplies', false], ['Light bulbs (60W LED)', '4', 'supplies', true],
                ['Trash bags', '1 box', 'supplies', false], ['Furnace filter 16x25', '2', 'supplies', false],
            ]],
            ['Bakery pickup', 'Corner Bakery', 'amber', 'cart', 'Sarah', [
                ['Sourdough loaf', '1', 'bakery', false], ['Butter croissants', '4', 'bakery', false],
                ['Cinnamon rolls', '2', 'bakery', false],
            ]],
            ['Bookstore visit', 'Local Bookstore', 'green', 'gift', 'Sarah', [
                ['Picture book', '1', 'other', false], ['Notebook', '1', 'other', false],
            ]],
        ];

        foreach ($lists as $li => [$name, $store, $color, $icon, $by, $items]) {
            $list = ShoppingList::create(['name' => $this->t($name), 'store' => $this->t($store), 'color' => $color, 'icon' => $icon, 'position' => $li, 'created_by' => $this->u[$by]->id]);
            foreach ($items as $ii => [$item, $qty, $dept, $bought]) {
                ShoppingItem::create([
                    'shopping_list_id' => $list->id, 'name' => $this->t($item), 'quantity' => $this->t($qty), 'department' => $dept,
                    'bought' => $bought, 'store' => $this->t($store), 'position' => $ii, 'created_by' => $this->u[$by]->id,
                ]);
            }
        }

        ShoppingUnit::place('Crate', false);
        DepartmentCatalog::ensureBuiltins((int) CurrentFamily::id());
    }

    // ---- Spending ------------------------------------------------------------------------------------

    private function spending(): void
    {
        SpendSetting::current()->forceFill(['default_currency' => $this->currency()])->save();
        SpendCategory::ensureDefaults();
        $sarah = $this->u['Sarah'];

        $lists = [
            'others' => SpendEvent::others($sarah),
            'groceries' => SpendEvent::createFor($sarah, ['name' => $this->t('Groceries & household'), 'currency' => $this->currency(), 'icon' => 'shopping-cart']),
            'kids' => SpendEvent::createFor($this->u['David'], ['name' => $this->t('Kids & school'), 'currency' => $this->currency(), 'icon' => 'backpack']),
            'trip' => SpendEvent::createFor($sarah, ['name' => $this->t('Fall road trip'), 'currency' => $this->currency(), 'icon' => 'car']),
        ];

        // [days ago, list, amount in dollars, category, shop, note, payer]. Days 0-6 always fall in the
        // current month, so the month-to-date widget and analytics never read zero.
        $spends = [
            [0, 'groceries', 142.37, 'food', "Trader Joe's", 'Weekly groceries', 'Sarah'],
            [3, 'groceries', 18.40, 'food', 'Farmers market', 'Bananas, local honey', 'Sarah'],
            [0, 'others', 6.45, 'food', 'Starbucks', 'Coffee on the way to work', 'David'],
            [1, 'kids', 38.00, 'education', 'Target', 'Composition notebooks + pencils', 'Sarah'],
            [1, 'others', 62.10, 'transport', 'Shell', 'Gas, Camry', 'David'],
            [2, 'groceries', 287.64, 'food', 'Costco', 'Big Costco run', 'David'],
            [2, 'others', 24.99, 'activities', 'AMC Theatres', 'Movie night with Emma', 'Sarah'],
            [3, 'others', 15.00, 'health', 'CVS Pharmacy', 'Allergy meds', 'Sarah'],
            [4, 'kids', 120.00, 'activities', 'YMCA', 'Noah swim lessons (Sept)', 'David'],
            [4, 'groceries', 54.20, 'food', 'Whole Foods', 'Salmon + veg for Saturday', 'Sarah'],
            [5, 'others', 89.99, 'shopping', 'Amazon', 'Desk lamp for Emma', 'David'],
            [6, 'groceries', 31.80, 'food', 'Walmart', 'Paper towels, batteries', 'Sarah'],
            [6, 'others', 45.00, 'health', 'Dr. Patel Pediatrics', 'Lily checkup copay', 'Sarah'],
            [7, 'others', 12.50, 'food', "Domino's", 'Pizza Friday', 'David'],
            [8, 'groceries', 118.42, 'food', "Trader Joe's", 'Weekly groceries', 'Sarah'],
            [9, 'others', 58.30, 'transport', 'Costco', 'Gas, CR-V', 'David'],
            [10, 'kids', 65.00, 'education', 'Scholastic', 'Book fair', 'Sarah'],
            [11, 'others', 210.00, 'other', 'Comcast', 'Internet + cable', 'David'],
            [12, 'others', 32.75, 'activities', 'Chuck E. Cheese', "Lily's friend's party", 'Sarah'],
            [13, 'groceries', 96.18, 'food', 'Target', 'Groceries + kitchen stuff', 'David'],
            [14, 'others', 140.00, 'health', 'Aetna', 'Dental cleaning x2', 'Sarah'],
            [15, 'groceries', 133.05, 'food', "Trader Joe's", 'Weekly groceries', 'Sarah'],
            [16, 'others', 60.00, 'transport', 'Shell', 'Gas, Camry', 'David'],
            [17, 'kids', 150.00, 'activities', 'Fairfax Soccer Club', 'Emma fall soccer fee', 'David'],
            [18, 'others', 27.40, 'food', 'Chipotle', 'Lunch out', 'Sarah'],
            [20, 'groceries', 302.11, 'food', 'Costco', 'Costco + gas station snacks', 'David'],
            [21, 'others', 49.99, 'shopping', 'Home Depot', 'Furnace filters', 'David'],
            [22, 'groceries', 121.90, 'food', "Trader Joe's", 'Weekly groceries', 'Sarah'],
            [24, 'others', 18.00, 'activities', 'Regal Cinemas', 'Matinee with the kids', 'Sarah'],
            [25, 'kids', 42.00, 'education', 'Amazon', 'Science kit for Noah', 'David'],
            [27, 'others', 55.60, 'transport', 'Costco', 'Gas, CR-V', 'David'],
            [29, 'groceries', 139.77, 'food', "Trader Joe's", 'Weekly groceries', 'Sarah'],
            [31, 'others', 95.00, 'health', 'Walgreens', 'Prescriptions', 'Sarah'],
            [33, 'others', 210.00, 'other', 'Comcast', 'Internet + cable', 'David'],
            [36, 'groceries', 265.30, 'food', 'Costco', 'Costco run', 'David'],
            [38, 'others', 22.15, 'food', 'Panera Bread', 'Breakfast after church', 'Sarah'],
            [41, 'kids', 80.00, 'shopping', 'Old Navy', 'School clothes', 'Sarah'],
            [43, 'groceries', 127.48, 'food', "Trader Joe's", 'Weekly groceries', 'Sarah'],
            [45, 'others', 61.20, 'transport', 'Shell', 'Gas, Camry', 'David'],
            [48, 'trip', 189.00, 'lodging', 'Hampton Inn', 'Night in Asheville', 'David'],
            [49, 'trip', 74.32, 'food', 'Cracker Barrel', 'Dinner on the road', 'Sarah'],
            [49, 'trip', 52.00, 'transport', 'Exxon', 'Gas near Roanoke', 'David'],
            [50, 'trip', 96.00, 'activities', 'Biltmore Estate', 'Tickets', 'Sarah'],
            [50, 'trip', 189.00, 'lodging', 'Hampton Inn', 'Night in Asheville', 'David'],
            [51, 'trip', 38.90, 'food', 'Waffle House', 'Breakfast', 'David'],
            [51, 'trip', 58.40, 'transport', 'BP', 'Gas heading home', 'Sarah'],
            [55, 'groceries', 144.60, 'food', "Trader Joe's", 'Weekly groceries', 'Sarah'],
        ];

        foreach ($spends as [$ago, $list, $dollars, $category, $shop, $note, $payer]) {
            $cents = (int) round($dollars * 100);
            Spend::create([
                'spend_event_id' => $lists[$list]->id, 'payer_id' => $this->u[$payer]->id, 'created_by' => $this->u[$payer]->id,
                'amount' => $cents, 'currency' => $this->currency(), 'base_amount' => $cents, 'rate' => 1,
                'category' => $category, 'store' => $this->t($shop), 'note' => $this->t($note), 'spent_at' => $this->today->copy()->subDays($ago),
            ]);
        }

        $weekly = ShoppingList::query()->where('name', $this->t('Weekly groceries'))->first();
        $trader = ShoppingShop::query()->where('name', $this->t("Trader Joe's"))->first();
        if ($weekly && $trader) {
            Spend::query()->where('store', $this->t("Trader Joe's"))->where('note', $this->t('Weekly groceries'))->update([
                'shopping_list_id' => $weekly->id,
                'shopping_list_name' => $weekly->name,
                'shopping_shop_id' => $trader->id,
                'shopping_shop_name' => $trader->name,
            ]);
            Spend::create([
                'spend_event_id' => $lists['groceries']->id, 'payer_id' => $sarah->id, 'created_by' => $sarah->id,
                'amount' => 1860, 'currency' => $this->currency(), 'base_amount' => 1860, 'rate' => 1,
                'category' => 'food', 'store' => $this->t("Trader Joe's"), 'note' => $this->t('Second grocery run'),
                'spent_at' => $this->today->copy()->subDays(2),
                'shopping_list_id' => $weekly->id, 'shopping_list_name' => $weekly->name,
                'shopping_shop_id' => $trader->id, 'shopping_shop_name' => $trader->name,
            ]);
            $sarah->forceFill([
                'spending_ui' => [...(is_array($sarah->spending_ui) ? $sarah->spending_ui : []), 'shopping_event_id' => $lists['groceries']->id],
            ])->save();
        }
    }

    // ---- Inventory -----------------------------------------------------------------------------------

    private function inventory(Family $family): void
    {
        InventoryCategory::ensureDefaults($family->id);
        InventoryLocation::ensureDefaults($family->id);
        InventorySetting::current($family->id)->forceFill(['unit_system' => $this->units()])->save();

        // [name, qty (null = not counted), unit, category, location, min, target, shop, expires in days]
        $items = [
            ['Paper towels', 1, 'packs', 'supplies', 'garage', 2, 6, 'Costco', null],          // low
            ['Dish soap', 0, 'bottles', 'household', 'kitchen', 1, 2, 'Costco', null],            // empty
            ['Laundry pods', 4, 'pieces', 'household', 'other', 10, 60, 'Costco', null],           // low
            ['Toilet paper', 18, 'pieces', 'personal-care', 'bathroom', 6, 30, 'Costco', null],
            ['Coffee beans', 0.5, 'kg', 'coffee', 'pantry', 0.5, 2, 'Costco', null],               // low
            ['Peanut butter', 1, 'pieces', 'pantry', 'pantry', 1, 2, "Trader Joe's", 120],          // low
            ['Whole milk', 1, 'bottles', 'dairy', 'fridge', 1, 2, "Trader Joe's", 3],            // low + expiring
            ['Eggs', 0, 'pieces', 'dairy', 'fridge', 6, 24, "Trader Joe's", null],                // empty
            ['Greek yogurt', 3, 'pieces', 'dairy', 'fridge', 2, 6, "Trader Joe's", -2],             // expired
            ['Frozen mango', 2, 'packs', 'frozen', 'freezer', 1, 3, "Trader Joe's", 200],
            ['Chicken thighs', 2, 'kg', 'meat', 'freezer', 1, 3, 'Costco', 90],
            ['Sparkling water', 8, 'pieces', 'beverages', 'pantry', 6, 24, 'Costco', null],
            ['Olive oil', 1, 'bottles', 'pantry', 'pantry', 1, 2, 'Whole Foods', 300],
            ['Pasta', 4, 'boxes', 'pantry', 'pantry', 2, 6, 'Walmart', 400],
            ['Rice (jasmine)', 3, 'kg', 'pantry', 'pantry', 1, 5, 'Costco', 500],
            ['Hand soap refill', 1, 'bottles', 'personal-care', 'bathroom', 1, 2, 'Target', null],    // low
            ['Shampoo', 2, 'bottles', 'personal-care', 'bathroom', 1, 3, 'Target', null],
            ['All-purpose cleaner', 1, 'bottles', 'household', 'kitchen', 1, 2, 'Walmart', null], // low
            ['Trash bags (13 gal)', 40, 'pieces', 'supplies', 'garage', 20, 100, 'Costco', null],
            ['AA batteries', 6, 'pieces', 'supplies', 'other', 8, 24, 'Walmart', null],         // low
            ['Furnace filter 16x25', 0, 'pieces', 'supplies', 'garage', 1, 2, 'Home Depot', null], // empty
            ['Dog food', 1, 'packs', 'pet', 'garage', 1, 2, 'Costco', null],                   // low
            ['Ketchup', null, 'bottles', 'spices', 'fridge', 1, 2, 'Walmart', null],               // unknown
            ['Dishwasher tabs', 30, 'pieces', 'household', 'kitchen', 10, 60, 'Costco', null],
        ];

        foreach ($items as [$name, $qty, $unit, $cat, $loc, $min, $target, $shop, $expires]) {
            InventoryItem::create([
                'name' => $this->t($name), 'quantity' => $qty, 'unit' => $unit, 'category' => $cat, 'location' => $loc,
                'min_quantity' => $min, 'target_quantity' => $target, 'shop' => $this->t($shop),
                'expires_at' => $expires === null ? null : $this->today->copy()->addDays($expires),
                'auto_replenish' => true, 'created_by' => $this->u['Sarah']->id,
            ]);
        }

        $eggs = InventoryItem::query()->where('name', $this->t('Eggs'))->first();
        $product = $eggs ? InventoryProduct::query()->where('legacy_item_id', $eggs->id)->first() : null;
        if ($product && $product->barcodes()->doesntExist()) {
            InventoryBarcodes::register($product, '4006381333931', 'ean13');
        }
        $cord = InventoryItem::create([
            'name' => $this->t('Extension cord'), 'quantity' => 2, 'unit' => 'pieces', 'category' => 'supplies', 'location' => 'garage',
            'min_quantity' => 0, 'auto_replenish' => false, 'created_by' => $this->u['Sarah']->id,
        ]);
        $cordProduct = InventoryProduct::query()->where('legacy_item_id', $cord->id)->first();
        $cordProduct?->update(['tracking_mode' => 'durable', 'brand' => 'Brennenstuhl', 'model' => 'Premium 5m', 'auto_replenish' => false]);

        $laptop = InventoryItem::create([
            'name' => $this->t('Family laptop'), 'quantity' => null, 'unit' => 'pieces', 'category' => 'electronics', 'location' => 'office',
            'min_quantity' => 0, 'auto_replenish' => false, 'created_by' => $this->u['Sarah']->id,
        ]);
        $laptopProduct = InventoryProduct::query()->where('legacy_item_id', $laptop->id)->first();
        if ($laptopProduct) {
            $laptopProduct->update(['tracking_mode' => 'asset', 'brand' => 'Lenovo', 'model' => 'ThinkPad', 'auto_replenish' => false, 'stock_unit_id' => $laptopProduct->stock_unit_id]);
            $office = InventoryLocation::query()->where('key', 'office')->first() ?? InventoryLocation::query()->where('key', 'other')->first();
            if ($office) {
                InventoryAssets::register($laptopProduct->fresh(), [
                    'location_id' => $office->id,
                    'count' => 1,
                    'name' => $this->t('Work laptop'),
                    'serial_number' => 'FW-DEMO-001',
                    'condition' => 'good',
                    'idempotency_key' => 'demo-laptop-1',
                ], $this->u['Sarah']->id);
                $demoAsset = InventoryAsset::query()->where('serial_number', 'FW-DEMO-001')->first();
                if ($demoAsset && InventoryAssetCare::schemaReady()) {
                    InventoryAssetCare::savePurchase($demoAsset, [
                        'purchased_on' => '2025-03-12',
                        'purchase_amount' => '4299.00',
                        'purchase_currency' => 'PLN',
                        'seller' => 'MediaMarkt',
                        'invoice_number' => 'FV-DEMO-1',
                    ], $this->u['Sarah']->id);
                    InventoryAssetCare::saveWarranty($demoAsset->fresh(), [
                        'warranty_provider' => 'Lenovo',
                        'warranty_starts_on' => '2025-03-12',
                        'warranty_expires_on' => '2027-03-12',
                    ], $this->u['Sarah']->id);
                    InventoryAssetCare::addMaintenance($demoAsset->fresh(), [
                        'serviced_on' => '2026-01-08',
                        'type' => 'inspection',
                        'title' => 'Inspection',
                        'next_service_on' => '2027-01-08',
                    ], $this->u['Sarah']->id);
                }
            }
        }

        $ssd = InventoryItem::create([
            'name' => $this->t('Portable SSD'), 'quantity' => null, 'unit' => 'pieces', 'category' => 'electronics', 'location' => 'office',
            'min_quantity' => 0, 'auto_replenish' => false, 'created_by' => $this->u['Sarah']->id,
        ]);
        $ssdProduct = InventoryProduct::query()->where('legacy_item_id', $ssd->id)->first();
        $ssdProduct?->update(['tracking_mode' => 'asset', 'brand' => 'Samsung', 'model' => 'T7', 'auto_replenish' => false, 'stock_unit_id' => $ssdProduct->stock_unit_id]);

        $office = InventoryLocation::query()->where('key', 'office')->first() ?? InventoryLocation::query()->where('key', 'other')->first();
        $garage = InventoryLocation::query()->where('key', 'garage')->first() ?? InventoryLocation::query()->where('key', 'other')->first();
        $seedAssetProduct = function (string $name, string $brand, string $model) {
            $item = InventoryItem::create([
                'name' => $this->t($name), 'quantity' => null, 'unit' => 'pieces', 'category' => 'electronics', 'location' => 'office',
                'min_quantity' => 0, 'auto_replenish' => false, 'created_by' => $this->u['Sarah']->id,
            ]);
            $product = InventoryProduct::query()->where('legacy_item_id', $item->id)->first();
            $product?->update(['tracking_mode' => 'asset', 'brand' => $brand, 'model' => $model, 'auto_replenish' => false, 'stock_unit_id' => $product->stock_unit_id]);

            return $product?->fresh();
        };
        if ($office) {
            $phone = $seedAssetProduct('P1 correction phone', 'Google', 'Pixel');
            if ($phone) {
                InventoryAssets::register($phone, [
                    'location_id' => $office->id,
                    'count' => 1,
                    'name' => $this->t('P1 correction handset'),
                    'serial_number' => 'FW-P1-PHONE',
                    'condition' => 'good',
                    'idempotency_key' => 'demo-p1-phone',
                ], $this->u['Sarah']->id);
            }
            $tablet = $seedAssetProduct('P1 moved tablet', 'Apple', 'iPad');
            if ($tablet && $garage) {
                InventoryAssets::register($tablet, [
                    'location_id' => $office->id,
                    'count' => 1,
                    'name' => $this->t('P1 moved tablet unit'),
                    'serial_number' => 'FW-P1-TABLET',
                    'condition' => 'good',
                    'idempotency_key' => 'demo-p1-tablet',
                ], $this->u['Sarah']->id);
                $tabletAsset = InventoryAsset::query()->where('serial_number', 'FW-P1-TABLET')->first();
                if ($tabletAsset) {
                    InventoryAssets::transfer($tablet->fresh(), [
                        'asset_ids' => [$tabletAsset->id],
                        'to_location_id' => $garage->id,
                        'idempotency_key' => 'demo-p1-tablet-move',
                    ], $this->u['Sarah']->id);
                }
            }
            $camera = $seedAssetProduct('P1 historical camera', 'Sony', 'A7');
            if ($camera) {
                InventoryAssets::register($camera, [
                    'location_id' => $office->id,
                    'count' => 1,
                    'name' => $this->t('P1 historical camera unit'),
                    'serial_number' => 'FW-P1-CAMERA',
                    'condition' => 'good',
                    'idempotency_key' => 'demo-p1-camera',
                ], $this->u['Sarah']->id);
                $receiptId = InventoryMovement::query()->where('product_id', $camera->id)->where('type', 'receipt')->orderByDesc('id')->value('id');
                if ($receiptId) {
                    InventoryStock::operate($camera->fresh(), 'reverse', [
                        'movement_id' => $receiptId,
                        'idempotency_key' => 'demo-p1-camera-rev',
                    ], $this->u['Sarah']->id);
                    InventoryAsset::query()->where('serial_number', 'FW-P1-CAMERA')->update([
                        'archived_at' => $this->today->copy()->startOfDay(),
                    ]);
                }
            }
        }

        $pantry = DepartmentCatalog::provision($family->id, $this->t('P2 special pantry'), 'package', true);
        $pantry->renameTo($this->t('P2 family pantry'));
        $carrot = InventoryItem::create([
            'name' => $this->t('P2 known carrot'), 'quantity' => 4, 'unit' => 'pieces', 'category' => 'produce', 'location' => 'fridge',
            'min_quantity' => 1, 'auto_replenish' => true, 'created_by' => $this->u['Sarah']->id,
        ]);
        $carrotProduct = InventoryProduct::query()->where('legacy_item_id', $carrot->id)->first();
        if ($carrotProduct) {
            ProductCategoryMemory::confirm($carrotProduct->name, 'produce', $carrotProduct->id, false, $this->u['Sarah']);
        }
        $buckwheat = InventoryItem::create([
            'name' => $this->t('P2 buckwheat'), 'quantity' => 1, 'unit' => 'packs', 'category' => $pantry->slug, 'location' => 'pantry',
            'min_quantity' => 0, 'auto_replenish' => false, 'created_by' => $this->u['Sarah']->id,
        ]);
        $buckwheatProduct = InventoryProduct::query()->where('legacy_item_id', $buckwheat->id)->first();
        if ($buckwheatProduct) {
            ProductCategoryMemory::confirm($buckwheatProduct->name, $pantry->slug, $buckwheatProduct->id, false, $this->u['Sarah']);
        }

        $list = ShoppingList::query()->orderBy('id')->first();
        if ($carrotProduct && $list) {
            ShoppingItem::create([
                'shopping_list_id' => $list->id,
                'name' => $carrotProduct->name,
                'department' => 'produce',
                'created_by' => $this->u['Sarah']->id,
                'inventory_product_id' => $carrotProduct->id,
            ]);
        }
        if ($product && $list) {
            $row = ShoppingItem::create([
                'shopping_list_id' => $list->id,
                'name' => $eggs->name,
                'department' => 'dairy',
                'created_by' => $this->u['Sarah']->id,
                'inventory_product_id' => $product->id,
                'quantity_mode' => Quantity::STRUCTURED,
                'quantity_amount' => '6',
                'quantity_unit' => 'pcs',
                'quantity' => '6 pcs',
            ]);
            $row->quantityIntent = Quantity::STRUCTURED;
            $row->save();
            $row->update(['bought' => true]);
        }
        if ($ssdProduct && $list) {
            $pending = ShoppingItem::create([
                'shopping_list_id' => $list->id,
                'name' => $ssd->name,
                'department' => 'electronics',
                'created_by' => $this->u['Sarah']->id,
                'inventory_product_id' => $ssdProduct->id,
                'quantity_mode' => Quantity::STRUCTURED,
                'quantity_amount' => '2',
                'quantity_unit' => 'pcs',
                'quantity' => '2 pcs',
            ]);
            $pending->quantityIntent = Quantity::STRUCTURED;
            $pending->save();
            $pending->update(['bought' => true]);
        }

        $unused = DepartmentCatalog::provision($family->id, $this->t('P4 unused pantry') ?? 'P4 unused pantry', 'package', true);
        $archived = DepartmentCatalog::provision($family->id, $this->t('P4 archived unused') ?? 'P4 archived unused', 'box', true);
        $archived->archive();
        $archivedAt = $this->today->copy()->startOfDay();
        $archived->forceFill(['archived_at' => $archivedAt])->save();
        InventoryCategory::query()->where('key', $archived->slug)->update(['archived_at' => $archivedAt]);
        $referenced = DepartmentCatalog::provision($family->id, $this->t('P4 referenced sweets') ?? 'P4 referenced sweets', 'candy', true);
        ProductCategoryMemory::confirm($this->t('P4 candy') ?? 'P4 candy', $referenced->slug, null, false, $this->u['Sarah']);
        if ($list) {
            ShoppingItem::create([
                'shopping_list_id' => $list->id,
                'name' => $this->t('P4 candy') ?? 'P4 candy',
                'department' => $referenced->slug,
                'created_by' => $this->u['Sarah']->id,
            ]);
        }
        unset($unused);
    }

    // ---- Vehicles ------------------------------------------------------------------------------------

    private function vehicles(Family $family): void
    {
        VehicleSetting::current($family->id)->forceFill(['unit_system' => $this->units()])->save();
        $mi = fn (int $miles) => (int) round($miles * 1.609344); // stored metric, displayed in miles
        $gal = fn (float $g) => round($g * 3.78541, 2);
        $sarah = $this->u['Sarah'];
        $david = $this->u['David'];

        $crv = Vehicle::create([
            'make' => 'Honda', 'model' => 'CR-V', 'year' => 2019, 'version' => 'EX-L AWD', 'fuel_type' => 'petrol',
            'transmission' => 'automatic', 'color' => $this->t('Modern Steel'), 'license_plate' => $this->t('VA 7KL-2841'),
            'vin' => '2HKRW2H85KH612345', 'purchase_date' => '2019-06-15', 'purchase_price' => 31450,
            'insurance_company' => $this->t('State Farm'), 'owner_id' => $sarah->id, 'primary_driver_id' => $sarah->id,
            'current_mileage' => $mi(62410), 'created_by' => $sarah->id, 'notes' => $this->t('The family hauler. Roof box lives in the garage.'),
            'photo_path' => $this->demoImage('vehicle-crv'),
        ]);
        $camry = Vehicle::create([
            'make' => 'Toyota', 'model' => 'Camry', 'year' => 2016, 'version' => 'SE', 'fuel_type' => 'petrol',
            'transmission' => 'automatic', 'color' => $this->t('Blue Crush Metallic'), 'license_plate' => $this->t('VA 3XG-9027'),
            'vin' => '4T1BF1FK6GU123456', 'purchase_date' => '2018-03-02', 'purchase_price' => 17900,
            'insurance_company' => $this->t('State Farm'), 'owner_id' => $david->id, 'primary_driver_id' => $david->id,
            'current_mileage' => $mi(98230), 'created_by' => $david->id, 'notes' => $this->t("David's commuter."),
            'photo_path' => $this->demoImage('vehicle-camry'),
        ]);

        foreach ([[$crv, 62410, $sarah], [$camry, 98230, $david]] as [$v, $miles, $by]) {
            $v->mileageLogs()->create(['mileage' => $mi($miles - 600), 'recorded_by' => $by->id, 'recorded_at' => $this->today->copy()->subDays(30)]);
            $v->mileageLogs()->create(['mileage' => $mi($miles), 'recorded_by' => $by->id, 'recorded_at' => $this->today->copy()->subDays(2)]);
        }

        // [vehicle, name, template type, km interval (miles), months, last miles, last months ago, cost]
        // Mix of overdue / due soon / fine so the maintenance screen has something to say.
        $schedules = [
            [$crv, 'Oil change', 'oil_change', 5000, 6, 56200, 8, 79.95],        // overdue (miles + time)
            [$crv, 'Cabin air filter', 'cabin_filter', 15000, 12, 48900, 15, 34.00], // overdue (time)
            [$crv, 'Tire rotation', 'tires', 6000, null, 57100, 5, 25.00],          // due soon
            [$crv, 'Brake inspection', 'brake_inspection', 12000, 12, 58800, 4, 0], // fine
            [$crv, 'Wiper blades', 'wipers', null, 12, 51000, 11, 42.50],           // due soon
            [$camry, 'Oil change', 'oil_change', 5000, 6, 96100, 2, 74.99],         // fine
            [$camry, 'Tires', 'tires', 50000, null, 49200, 50, 612.00],             // due (miles)
            [$camry, 'Battery', 'battery', null, 48, 62000, 50, 189.00],            // overdue (time)
            [$camry, 'Transmission fluid', 'transmission_fluid', 40000, 48, 60200, 40, 160.00], // fine
            [$camry, 'Coolant flush', 'coolant', 40000, 36, 58000, 46, 129.00],     // overdue (time)
        ];
        foreach ($schedules as [$v, $name, $type, $intMiles, $months, $lastMiles, $lastAgo, $cost]) {
            $lastAt = $this->today->copy()->subMonths($lastAgo);
            $v->maintenanceSchedules()->create([
                'name' => $this->t($name), 'type' => $type, 'interval_km' => $intMiles ? $mi($intMiles) : null, 'interval_months' => $months,
                'last_performed_at' => $lastAt, 'last_performed_mileage' => $mi($lastMiles), 'active' => true, 'created_by' => $sarah->id,
            ]);
            $v->maintenanceHistory()->create([
                'name' => $this->t($name), 'performed_at' => $lastAt, 'mileage' => $mi($lastMiles), 'cost' => $cost ?: null,
                'provider' => $this->t($v->make === 'Honda' ? 'Honda of Fairfax' : 'Jiffy Lube'), 'created_by' => $sarah->id,
            ]);
        }

        // Fuel: [vehicle, days ago, gallons, cost, miles, station]
        $fuel = [
            [$crv, 27, 12.8, 44.67, 61080, 'Costco Gas'], [$crv, 16, 13.1, 45.85, 61540, 'Costco Gas'],
            [$crv, 9, 12.4, 43.40, 61960, 'Shell'], [$crv, 2, 13.0, 45.50, 62410, 'Costco Gas'],
            [$camry, 30, 11.9, 41.29, 97120, 'Shell'], [$camry, 20, 12.2, 42.33, 97490, 'Exxon'],
            [$camry, 11, 11.6, 40.25, 97850, 'Shell'], [$camry, 1, 12.0, 41.64, 98230, 'Shell'],
        ];
        foreach ($fuel as [$v, $ago, $gallons, $cost, $miles, $station]) {
            $v->fuelEntries()->create([
                'filled_on' => $this->today->copy()->subDays($ago), 'liters' => $gal($gallons), 'cost' => $cost,
                'mileage' => $mi($miles), 'is_full_tank' => true, 'station' => $this->t($station), 'created_by' => $v->owner_id,
            ]);
        }

        $crv->repairs()->create([
            'title' => $this->t('Rear brake pads + rotors'), 'occurred_on' => $this->today->copy()->subDays(95), 'mileage' => $mi(59900),
            'cost' => 412.80, 'provider' => $this->t('Midas'), 'notes' => $this->t('Grinding noise when braking. Pads were down to metal on the left rear.'),
            'created_by' => $sarah->id,
        ]);
        $camry->repairs()->create([
            'title' => $this->t('Replaced starter motor'), 'occurred_on' => $this->today->copy()->subDays(210), 'mileage' => $mi(94300),
            'cost' => 386.00, 'provider' => $this->t('Jiffy Lube'), 'notes' => $this->t('Intermittent no-start on cold mornings.'), 'created_by' => $david->id,
        ]);

        $this->fuelCards($family, $crv, $camry, $sarah, $david, $mi, $gal);
    }

    private function fuelCards(Family $family, Vehicle $crv, Vehicle $camry, $sarah, $david, $mi, $gal): void
    {
        $currency = $this->currency();
        $personal = FuelCard::create([
            'name' => $this->t('Household fuel card'),
            'description' => $this->t('Shared card for the family cars.'),
            'icon' => 'fuel', 'color' => '#2F6B44', 'assigned_user_id' => $sarah->id, 'vehicle_id' => $crv->id,
            'currency' => $currency, 'volume_unit' => $this->units() === 'imperial' ? 'us_gal' : 'l',
            'funding_source' => 'personal', 'billing_start_day' => 1,
            'money_limit_minor' => 25000, 'volume_limit_nl' => $this->units() === 'imperial' ? 151416471360 : 40000000000,
            'rollover_money' => false, 'rollover_volume' => false, 'created_by' => $sarah->id, 'visibility' => 'family',
        ]);
        $employer = FuelCard::create([
            'name' => $this->t('Employer fleet card with a very long display name for wrap checks'),
            'icon' => 'credit-card', 'color' => '#3E6E8E', 'assigned_user_id' => $david->id, 'vehicle_id' => $camry->id,
            'currency' => $currency, 'volume_unit' => $this->units() === 'imperial' ? 'us_gal' : 'l',
            'funding_source' => 'employer', 'billing_start_day' => 10,
            'money_limit_minor' => 8000, 'volume_limit_nl' => $this->units() === 'imperial' ? 45424941312 : 12000000000,
            'created_by' => $sarah->id, 'visibility' => 'family',
        ]);
        $unlimited = FuelCard::create([
            'name' => $this->t('Unlimited workshop card'),
            'icon' => 'fuel', 'color' => '#C99A3A', 'vehicle_id' => $crv->id,
            'currency' => $currency, 'volume_unit' => 'l',
            'funding_source' => 'personal', 'billing_start_day' => 1,
            'money_limit_minor' => null, 'volume_limit_nl' => null, 'created_by' => $sarah->id, 'visibility' => 'family',
        ]);
        $moneyOnly = FuelCard::create([
            'name' => $this->t('Personal cash card'),
            'icon' => 'fuel', 'color' => '#8A4B2F', 'assigned_user_id' => $sarah->id,
            'currency' => $currency, 'volume_unit' => 'l',
            'funding_source' => 'personal', 'billing_start_day' => 1,
            'money_limit_minor' => 15000, 'volume_limit_nl' => null,
            'created_by' => $sarah->id, 'visibility' => 'family',
        ]);
        $volumeOnly = FuelCard::create([
            'name' => $this->t('Volume allowance card'),
            'icon' => 'fuel', 'color' => '#4E6A3E',
            'currency' => $currency, 'volume_unit' => $this->units() === 'imperial' ? 'us_gal' : 'l',
            'funding_source' => 'personal', 'billing_start_day' => 1,
            'money_limit_minor' => null, 'volume_limit_nl' => $this->units() === 'imperial' ? 75708235680 : 30000000000,
            'created_by' => $sarah->id, 'visibility' => 'family',
        ]);
        FuelCardPeriods::ensureCurrent($personal);
        FuelCardPeriods::ensureCurrent($employer);
        FuelCardPeriods::ensureCurrent($unlimited);
        FuelCardPeriods::ensureCurrent($moneyOnly);
        FuelCardPeriods::ensureCurrent($volumeOnly);
        // On a billing-period start day, demo fills dated a few days earlier fall before the first
        // known period. Confirm the historical opening so the demo still seeds on the 1st.
        FuelCardPeriods::ensureContaining($personal, $this->today->copy()->subDays(3)->toDateString(), true);
        FuelCardPeriods::ensureContaining($employer, $this->today->copy()->subDays(2)->toDateString(), true);
        FuelCardPeriods::ensureContaining($unlimited, $this->today->copy()->subDay()->toDateString(), true);
        FuelCardPeriods::ensureContaining($moneyOnly, $this->today->copy()->subDay()->toDateString(), true);
        FuelCardPeriods::ensureContaining($volumeOnly, $this->today->copy()->subDays(2)->toDateString(), true);

        $unit = $personal->volume_unit;
        FuelRefuel::create($crv, [
            'filled_on' => $this->today->copy()->subDays(3)->toDateString(),
            'volume_quantity' => $unit === 'us_gal' ? '11.2' : '42.4',
            'volume_unit' => $unit, 'liters' => $gal(11.2),
            'cost' => 48.90, 'currency' => $currency, 'mileage' => $mi(62380),
            'is_full_tank' => true, 'station' => $this->t('Costco Gas'),
            'fuel_card_id' => $personal->id, 'create_expense' => true,
        ], $sarah);
        FuelRefuel::create($camry, [
            'filled_on' => $this->today->copy()->subDays(2)->toDateString(),
            'volume_quantity' => $unit === 'us_gal' ? '14.5' : '54.9',
            'volume_unit' => $unit, 'liters' => $gal(14.5),
            'cost' => 92.40, 'currency' => $currency, 'mileage' => $mi(98190),
            'is_full_tank' => true, 'station' => $this->t('Shell'),
            'fuel_card_id' => $employer->id,
        ], $david);
        FuelRefuel::create($crv, [
            'filled_on' => $this->today->copy()->subDay()->toDateString(),
            'volume_quantity' => '18', 'volume_unit' => 'l', 'liters' => 18,
            'cost' => 22.00, 'currency' => $currency === 'USD' ? 'EUR' : 'USD',
            'settled_amount' => 22.00, 'mileage' => $mi(62400),
            'fuel_card_id' => $unlimited->id, 'create_expense' => false,
        ], $sarah);
        $orphan = VehicleFuelEntry::query()->where('fuel_card_id', $unlimited->id)->latest('id')->first();
        $orphan?->forceFill(['operating_fx_status' => 'unresolved', 'operating_minor' => null])->save();
        FuelCardUsageService::create($moneyOnly, [
            'used_on' => $this->today->copy()->subDays(1)->toDateString(),
            'cost' => '28.40',
            'station' => $this->t('Neighbourhood station'),
        ], $sarah);
        FuelCardUsageService::create($volumeOnly, [
            'used_on' => $this->today->copy()->subDays(2)->toDateString(),
            'volume_quantity' => $unit === 'us_gal' ? '6.5' : '18',
            'volume_unit' => $unit,
        ], $sarah);
        FuelCardUsageService::create($personal, [
            'used_on' => $this->today->toDateString(),
            'cost' => '19.80',
            'volume_quantity' => $unit === 'us_gal' ? '4.2' : '12',
            'volume_unit' => $unit,
            'vehicle_id' => $camry->id,
        ], $sarah);
    }

    // ---- Tasks ---------------------------------------------------------------------------------------

    private function tasks(): void
    {
        $sarah = $this->u['Sarah'];
        $d = fn (int $offset) => $this->today->copy()->addDays($offset);

        // [list name, color, icon, tasks: [title, assignee, done, due offset days (null = none), subtasks]]
        $lists = [
            ['Household', 'green', 'home', [
                ['Replace furnace filter', 'David', false, -3, []],
                ['Call the plumber about the upstairs faucet', 'Sarah', false, 0, []],
                ['Rake the leaves', 'Noah', false, 2, []],
                ['Schedule chimney sweep', 'David', false, 6, []],
                ['Clean out the garage', 'David', false, 12, [['Sort camping gear', false], ['Drop donations at Goodwill', false], ['Sell the old bikes', false]]],
                ['Pay water bill', 'Sarah', true, -5, []],
                ['Return Amazon package', 'Sarah', true, -1, []],
            ]],
            ['Kids & school', 'amber', 'star', [
                ["Sign Emma's field trip permission slip", 'Sarah', false, 1, []],
                ['Noah: science fair project', 'Noah', false, 9, [['Pick a topic', true], ['Buy poster board', false], ['Run the experiment', false]]],
                ["Lily's dentist appointment 3:30pm", 'David', false, 4, []],
                ['Order Halloween costumes', 'Sarah', false, 14, []],
                ['Book parent-teacher conferences', 'Sarah', true, -4, []],
            ]],
            ['Weekend projects', 'blue', 'work', [
                ['Build raised garden beds', 'David', false, 20, [['Buy cedar boards', true], ['Cut + assemble', false], ['Fill with soil', false]]],
                ['Hang the new shelves in the den', 'David', false, 5, []],
                ['Frame vacation photos', 'Emma', false, null, []],
                ['Fix the wobbly deck step', 'David', true, -10, []],
            ]],
        ];

        foreach ($lists as $li => [$name, $color, $icon, $tasks]) {
            $list = TaskList::create(['name' => $this->t($name), 'color' => $color, 'icon' => $icon, 'position' => $li, 'created_by' => $sarah->id]);
            foreach ($tasks as $ti => [$title, $who, $done, $due, $subs]) {
                $task = Task::create([
                    'task_list_id' => $list->id, 'title' => $this->t($title), 'assigned_to' => $this->u[$who]->id, 'done' => $done,
                    'due_date' => $due === null ? null : $d($due), 'position' => $ti, 'created_by' => $sarah->id,
                ]);
                foreach ($subs as $si => [$sub, $subDone]) {
                    Task::create(['task_list_id' => $list->id, 'parent_id' => $task->id, 'title' => $this->t($sub), 'done' => $subDone, 'position' => $si, 'created_by' => $sarah->id]);
                }
                // Home's "Your important" card in its full state (design H1): three of Sarah's (the demo login) and
                // a few of David's and Noah's for the folded family row. Owner = assignee (ImportantCard).
                if (in_array($title, self::IMPORTANT, true)) {
                    ImportantFlag::create(['task_id' => $task->id, 'important' => true, 'starred_by' => $sarah->id]);
                }
            }
        }
    }

    // The starred to-dos (English titles from tasks() above), at most 3 open per person like the app allows.
    private const IMPORTANT = [
        'Call the plumber about the upstairs faucet', "Sign Emma's field trip permission slip", 'Order Halloween costumes', // Sarah
        'Replace furnace filter', 'Hang the new shelves in the den', // David
        'Rake the leaves', // Noah
    ];

    // ---- Notes ---------------------------------------------------------------------------------------

    private function notes(): void
    {
        $sarah = $this->u['Sarah'];
        $david = $this->u['David'];
        $home = Folder::create(['name' => $this->t('Home'), 'color' => 'green', 'position' => 0, 'created_by' => $sarah->id]);
        $recipes = Folder::create(['name' => $this->t('Recipes'), 'color' => 'yellow', 'position' => 1, 'created_by' => $sarah->id]);
        $trips = Folder::create(['name' => $this->t('Trips'), 'color' => 'blue', 'position' => 2, 'created_by' => $david->id]);

        $notes = [
            [$home, 'House info & wifi', "**Wifi:** MillerHouse / password on the fridge\n**Trash:** Tuesday (recycling every other week)\n**HVAC:** Comfort Air, 703-555-0142\n**Water shutoff:** basement, behind the stairs", 'yellow', true, $sarah],
            [$home, 'Babysitter notes', "- Lily: bed by 7:30, one story, night light on\n- Noah: no screens after 8\n- Emma can stay up till 9:30 on weekends\n- Pediatrician: Dr. Patel 703-555-0199\n- We're usually back by 11", 'default', true, $sarah],
            [$recipes, "Grandma Jo's chili", "1 lb ground beef, 1 onion, 2 cans kidney beans, 1 can crushed tomatoes, 2 tbsp chili powder, 1 tsp cumin, salt.\n\nBrown the beef with the onion, add everything else, simmer 45 min. Serve with cornbread. Doubles well for the freezer.", 'default', false, $sarah],
            [$recipes, 'Sunday pancakes', "2 cups flour, 2 tbsp sugar, 2 tsp baking powder, 1/2 tsp salt, 2 eggs, 1 3/4 cups milk, 4 tbsp melted butter.\n\nKids like blueberries in Noah's, chocolate chips in Lily's.", 'yellow', false, $david],
            [$trips, 'Spring break ideas', "- Outer Banks (again?)\n- Great Smoky Mountains: cabin near Gatlinburg\n- Washington DC museums day trips\n- Check Southwest points balance before booking", 'blue', false, $david],
            [$home, 'Gift ideas', "**Emma:** drawing tablet, concert tickets\n**Noah:** telescope, Lego Technic\n**Lily:** scooter, the big dollhouse\n**David:** smoker (the pellet one)", 'green', false, $sarah],
            [$home, 'Lunchbox ideas', "- Frozen banana bites\n- Yogurt tubes\n- Pretzels + hummus\n- Apple slices\n- Cheese + crackers", 'default', false, $sarah],
        ];
        foreach ($notes as $i => [$folder, $title, $body, $color, $pinned, $by]) {
            Note::create(['folder_id' => $folder->id, 'title' => $this->t($title), 'body' => $this->t($body), 'color' => $color, 'pinned' => $pinned, 'position' => $i, 'created_by' => $by->id]);
        }
    }

    // ---- Contacts + birthdays ------------------------------------------------------------------------

    private const FIRST = [
        'James', 'Mary', 'Robert', 'Patricia', 'John', 'Jennifer', 'Michael', 'Linda', 'William', 'Elizabeth',
        'Richard', 'Barbara', 'Joseph', 'Susan', 'Thomas', 'Jessica', 'Charles', 'Karen', 'Christopher', 'Nancy',
        'Daniel', 'Lisa', 'Matthew', 'Betty', 'Anthony', 'Margaret', 'Mark', 'Sandra', 'Donald', 'Ashley',
        'Steven', 'Kimberly', 'Paul', 'Emily', 'Andrew', 'Donna', 'Joshua', 'Michelle', 'Kenneth', 'Carol',
        'Kevin', 'Amanda', 'Brian', 'Dorothy', 'George', 'Melissa', 'Timothy', 'Deborah', 'Ronald', 'Stephanie',
        'Edward', 'Rebecca', 'Jason', 'Sharon', 'Jeffrey', 'Laura', 'Ryan', 'Cynthia', 'Jacob', 'Kathleen',
        'Gary', 'Amy', 'Nicholas', 'Angela', 'Eric', 'Shirley', 'Jonathan', 'Anna', 'Stephen', 'Brenda',
        'Larry', 'Pamela', 'Justin', 'Nicole', 'Scott', 'Samantha', 'Brandon', 'Katherine', 'Benjamin', 'Christine',
        'Samuel', 'Helen', 'Gregory', 'Debra', 'Alexander', 'Rachel', 'Frank', 'Carolyn', 'Patrick', 'Janet',
        'Raymond', 'Maria', 'Jack', 'Olivia', 'Dennis', 'Heather', 'Jerry', 'Diane', 'Tyler', 'Julie',
        'Aaron', 'Joyce', 'Jose', 'Victoria', 'Adam', 'Ruth', 'Nathan', 'Virginia', 'Henry', 'Lauren',
        'Zachary', 'Kelly', 'Douglas', 'Christina', 'Peter', 'Joan', 'Kyle', 'Evelyn', 'Ethan', 'Judith',
    ];

    private const LAST = [
        'Johnson', 'Williams', 'Brown', 'Jones', 'Garcia', 'Davis', 'Rodriguez', 'Martinez', 'Hernandez', 'Lopez',
        'Gonzalez', 'Wilson', 'Anderson', 'Thomas', 'Taylor', 'Moore', 'Jackson', 'Martin', 'Lee', 'Perez',
        'Thompson', 'White', 'Harris', 'Sanchez', 'Clark', 'Ramirez', 'Lewis', 'Robinson', 'Walker', 'Young',
        'Allen', 'King', 'Wright', 'Scott', 'Torres', 'Nguyen', 'Hill', 'Flores', 'Green', 'Adams',
        'Nelson', 'Baker', 'Hall', 'Rivera', 'Campbell', 'Mitchell', 'Carter', 'Roberts', 'Gomez', 'Phillips',
        'Evans', 'Turner', 'Diaz', 'Parker', 'Cruz', 'Edwards', 'Collins', 'Reyes', 'Stewart', 'Morris',
        'Murphy',
    ];

    /**
     * The five Millers plus 366 generated contacts, one per calendar day of a leap year, so the birthdays
     * list has someone on every single day, Feb 29 included. Names are picked by index from two lists
     * whose sizes are coprime with 7, so the 366 (first, last) pairs never repeat (and never collide with
     * the Millers). Ages spread 16-78 from the same index.
     */
    // ---- Projects, calendar, recipes (added for the public README screenshots and the live demo) -----
    // Rows are created directly (not through createFor/addTask) where those would push notifications:
    // seeding must not ring the demo members' bells. Dates are relative to today so the demo stays current.

    private function projects(): void
    {
        $sarah = $this->u['Sarah'];
        $david = $this->u['David'];
        // [name, cover image, owner, status, progress, color, target start offset days, description, tasks: [title, assignee, done]]
        $projects = [
            ['Kitchen refresh', 'project-kitchen', $sarah, 'in_progress', 40, 'amber', -14, 'New paint, open shelves and a brighter light over the sink.', [
                ['Pick a paint color', 'Sarah', true], ['Buy brushes and drop cloths', 'David', true],
                ['Paint the walls', 'David', false], ['Install the open shelves', 'David', false], ['Swap the sink light', 'Sarah', false],
            ]],
            ['Backyard vegetable garden', 'project-garden', $david, 'planning', 10, 'green', 21, 'Three raised beds: tomatoes, herbs and strawberries for the kids.', [
                ['Sketch the bed layout', 'Emma', true], ['Order cedar boards', 'David', false], ['Buy soil and compost', 'David', false],
            ]],
        ];
        foreach ($projects as [$name, $cover, $owner, $status, $progress, $color, $start, $desc, $tasks]) {
            $project = Project::create([
                'name' => $this->t($name), 'description' => $this->t($desc), 'status' => $status, 'progress' => $progress, 'color' => $color,
                'owner_id' => $owner->id, 'target_start' => $this->today->copy()->addDays($start), 'created_by' => $owner->id,
                'cover_path' => $this->demoImage($cover),
            ]);
            $project->shares()->create(['user_id' => $owner->id, 'role' => 'owner']);
            foreach ($tasks as $i => [$title, $who, $done]) {
                // Project tasks are listless tasks-module tasks linked to the project (see the projects module).
                $task = Task::create(['task_list_id' => null, 'title' => $this->t($title), 'assigned_to' => $this->u[$who]->id, 'done' => $done, 'position' => $i, 'created_by' => $owner->id]);
                ProjectLink::create(['project_id' => $project->id, 'linkable_type' => 'task', 'linkable_id' => $task->id]);
            }
        }
    }

    private function calendar(): void
    {
        $sarah = $this->u['Sarah'];
        $day = fn (int $offset) => $this->today->copy()->addDays($offset)->toDateString();
        $users = fn (string ...$names) => array_map(fn ($n) => ['type' => 'user', 'id' => $this->u[$n]->id], $names);
        if (CalendarReminders::schemaReady()) {
            CalendarReminderSettings::query()->updateOrCreate(
                ['family_id' => CurrentFamily::id(), 'user_id' => $sarah->id],
                ['all_day_hour' => 9, 'default_offsets' => [60], 'muted' => false],
            );
            CalendarReminderSettings::query()->updateOrCreate(
                ['family_id' => CurrentFamily::id(), 'user_id' => $this->u['David']->id],
                ['all_day_hour' => 8, 'default_offsets' => [], 'muted' => false],
            );
        }

        // A trip happening now (shows on the home screen's Now & next card and the timeline).
        $trip = CalendarEvent::createFor($sarah, CalendarEvent::validated([
            'title' => $this->t('Lake Tahoe trip'), 'icon' => 'tent', 'color' => 'blue', 'category' => 'trips', 'start_date' => $day(-2), 'end_date' => $day(5),
            'notes' => $this->t('Cabin check-in after 3pm. Bring the kayak paddles.'), 'people' => $users('Sarah', 'David', 'Emma', 'Noah', 'Lily'),
        ]));
        foreach (['Pack the kayak paddles', 'Download offline maps', 'Book the boat tour'] as $i => $title) {
            $t = Task::create(['task_list_id' => null, 'title' => $this->t($title), 'done' => $i === 0, 'position' => $i, 'created_by' => $sarah->id]);
            $trip->links()->create(['linkable_type' => 'task', 'linkable_id' => $t->id]);
        }
        $events = [
            ['Swim practice', 'waves', 'green', $day(1), $day(1), '17:00', '18:00', 'weekly', $users('Noah'), 'school'],
            ["Emma's piano recital", 'music', 'purple', $day(9), $day(9), '18:30', '20:00', 'none', $users('Emma', 'Sarah', 'David'), 'family'],
            ['Grandma visits', 'heart', 'red', $day(16), $day(20), null, null, 'none', $users('Sarah', 'Lily'), 'family'],
            ['Parent-teacher conferences', 'school', 'amber', $day(12), $day(12), '15:30', '16:30', 'none', $users('Sarah'), 'school'],
            ['Anniversary dinner', 'utensils', 'red', $day(25), $day(25), '19:30', '22:00', 'yearly', $users('Sarah', 'David'), null],
        ];
        foreach ($events as [$title, $icon, $color, $start, $end, $from, $to, $repeat, $people, $category]) {
            CalendarEvent::createFor($sarah, CalendarEvent::validated([
                'title' => $this->t($title), 'icon' => $icon, 'color' => $color, 'category' => $category, 'start_date' => $start, 'end_date' => $end,
                'start_time' => $from, 'end_time' => $to, 'repeat' => $repeat, 'people' => $people,
            ]));
        }

        // Days inside an event (design C15-C17): the trip has a mark and a day note; a 40-day fast has fish days (Wed + Fri,
        // stored by day index like the app does) and a note + to-do today, so the event page's grid, legend and the
        // day-list card all have something to show.
        $trip->marks()->create(['name' => $this->t('Boat day'), 'icon' => 'sailboat', 'days' => [3, 4]]);
        $trip->dayNotes()->create(['date' => $day(0), 'body' => $this->t('Pancakes at the lodge before the hike.')]);
        $fast = CalendarEvent::createFor($sarah, CalendarEvent::validated([
            'title' => $this->t('Lent'), 'icon' => 'church', 'color' => 'amber', 'category' => 'faith', 'start_date' => $day(-4), 'end_date' => $day(35),
            'people' => $users('Sarah', 'David', 'Emma', 'Noah', 'Lily'),
        ]));
        $fishDays = array_values(array_filter(range(0, 39), fn (int $i) => in_array($this->today->copy()->addDays($i - 4)->dayOfWeekIso, [3, 5], true)));
        $fast->marks()->create(['name' => $this->t('Fish allowed'), 'icon' => 'fish', 'days' => $fishDays]);
        $fast->dayNotes()->create(['date' => $day(0), 'body' => $this->t("Noah's birthday cake: coconut cream, no eggs.")]);
        $fast->addTask($sarah, ['title' => $this->t('Order the coconut cream'), 'due_date' => $day(0)]);

        // An "other calendar" (ICS subscription, issue #222) Sarah shared with the family. Its rows are written here
        // so seeding never needs the network; the hourly calendar:sync-subscriptions swaps in the real US holidays.
        $holidays = CalendarSubscription::create([
            'user_id' => $sarah->id, 'name' => $this->t('US holidays'), 'color' => 'amber', 'shared' => true,
            'timezone' => $this->lang['holidays']['timezone'] ?? 'America/Los_Angeles',
            'url' => $this->lang['holidays']['url'] ?? 'https://calendar.google.com/calendar/ical/en.usa%23holiday%40group.v.calendar.google.com/public/basic.ics',
        ]);
        CalendarSubscriptionEvent::insert(array_map(fn (array $e) => ['subscription_id' => $holidays->id, 'title' => $this->t($e[0]), 'notes' => $this->t('Public holiday'),
            'location' => null, 'start_date' => $e[1], 'end_date' => $e[1], 'start_time' => null, 'end_time' => null], [['Bank holiday', $day(3)], ['School holiday', $day(19)]]));

        if (CalendarReminders::schemaReady()) {
            $swim = CalendarEvent::query()->where('title', $this->t('Swim practice'))->first();
            $grandma = CalendarEvent::query()->where('title', $this->t('Grandma visits'))->first();
            if ($swim) {
                CalendarReminders::replace($swim, $this->u['David'], [15, 1440], false);
            }
            if ($grandma) {
                CalendarReminders::replace($grandma, $sarah, [0, 1440], false);
            }
        }
    }

    private function recipes(): void
    {
        $sarah = $this->u['Sarah'];
        $recipe = fn (array $r) => Recipe::createFor($sarah, $this->localizeRecipe($r));
        $recipe([
            'title' => 'Sunday pancakes', 'description' => 'Fluffy buttermilk pancakes, the kids\' weekend favourite.',
            'servings' => 4, 'prep_minutes' => 10, 'cook_minutes' => 20, 'tags' => ['breakfast', 'kids'],
            'ingredients' => [
                ['name' => 'flour', 'qty' => 250, 'unit' => 'g'], ['name' => 'buttermilk', 'qty' => 500, 'unit' => 'ml'],
                ['name' => 'eggs', 'qty' => 2, 'unit' => 'pcs'], ['name' => 'sugar', 'qty' => 2, 'unit' => 'tbsp'],
                ['name' => 'baking powder', 'qty' => 2, 'unit' => 'tsp'], ['name' => 'salt', 'qty' => null, 'unit' => null, 'scalable' => false],
            ],
            'steps' => ['Whisk the dry ingredients.', 'Beat the eggs into the buttermilk, then fold into the flour. Leave a few lumps.', 'Cook on a hot buttered pan until bubbles pop, flip once.'],
        ]);
        $recipe([
            'title' => 'Weeknight tomato soup', 'description' => 'Ready in 30 minutes, great with grilled cheese.',
            'servings' => 6, 'prep_minutes' => 10, 'cook_minutes' => 20, 'tags' => ['dinner', 'vegetarian'],
            'ingredients' => [
                ['name' => 'canned tomatoes', 'qty' => 800, 'unit' => 'g'], ['name' => 'onion', 'qty' => 1, 'unit' => 'pcs'],
                ['name' => 'garlic cloves', 'qty' => 3, 'unit' => 'pcs'], ['name' => 'vegetable stock', 'qty' => 500, 'unit' => 'ml'],
                ['name' => 'cream', 'qty' => 100, 'unit' => 'ml', 'note' => 'optional'],
            ],
            'steps' => ['Soften the onion and garlic in olive oil.', 'Add tomatoes and stock, simmer 15 minutes.', 'Blend smooth and stir in the cream.'],
        ]);
        $recipe([
            'title' => 'Banana bread', 'description' => "Grandma's recipe, the one that never lasts a day.",
            'servings' => 8, 'prep_minutes' => 10, 'cook_minutes' => 60, 'tags' => ['baking', 'kids'],
            'ingredients' => [
                ['name' => 'ripe bananas', 'qty' => 3, 'unit' => 'pcs'], ['name' => 'flour', 'qty' => 250, 'unit' => 'g'],
                ['name' => 'sugar', 'qty' => 150, 'unit' => 'g'], ['name' => 'butter', 'qty' => 100, 'unit' => 'g'],
                ['name' => 'eggs', 'qty' => 2, 'unit' => 'pcs'], ['name' => 'baking soda', 'qty' => 1, 'unit' => 'tsp'],
            ],
            'steps' => ['Mash the bananas and mix with the melted butter.', 'Beat in the sugar and eggs.', 'Fold in the flour and baking soda, pour into a loaf tin and bake 60 min at 180°C.'],
        ]);
    }

    private function wallet(): void
    {
        $sarah = $this->u['Sarah'];
        $david = $this->u['David'];
        $emma = $this->u['Emma'];
        $maya = $this->u['Maya'];

        $library = WalletCard::create([
            'owner_user_id' => $sarah->id, 'created_by' => $sarah->id, 'type' => 'loyalty',
            'name' => $this->t('Library card'), 'card_number' => 'LIB-204418', 'code_payload' => 'LIB-204418',
            'last4' => '4418', 'barcode_format' => 'code128', 'cardholder_user_id' => $sarah->id, 'visibility' => 'private', 'color' => 'blue',
            'notes' => $this->t('Sarah only. Keep this card private.'),
            'photo_path' => $this->demoWalletPhoto('wallet-library-front'),
            'photo_back_path' => $this->demoWalletPhoto('wallet-library-back'),
        ]);
        WalletCardFavorite::create(['wallet_card_id' => $library->id, 'user_id' => $sarah->id]);

        WalletCard::create([
            'owner_user_id' => $sarah->id, 'created_by' => $sarah->id, 'type' => 'membership',
            'name' => $this->t('Family gym pass'), 'card_number' => 'GYM-778821', 'code_payload' => 'GYM-778821',
            'last4' => '8821', 'barcode_format' => 'code128', 'visibility' => 'family', 'color' => 'green',
            'notes' => $this->t('Shared with the whole family.'),
            'provider_url' => 'https://gym.example/members',
        ]);
        WalletCard::create([
            'owner_user_id' => $david->id, 'created_by' => $david->id, 'type' => 'named',
            'name' => $this->t('David work badge'), 'card_number' => 'WRK-330019', 'code_payload' => 'WRK330019',
            'last4' => '0019', 'barcode_format' => 'code39', 'cardholder_user_id' => $david->id, 'visibility' => 'adults', 'color' => 'slate',
            'expires_on' => $this->today->copy()->addYear()->toDateString(),
        ]);
        $emmaCard = WalletCard::create([
            'owner_user_id' => $emma->id, 'created_by' => $emma->id, 'type' => 'loyalty',
            'name' => $this->t('Emma bookstore card'), 'card_number' => 'BK-551102', 'code_payload' => 'BK-551102',
            'last4' => '1102', 'barcode_format' => 'qr', 'cardholder_user_id' => $emma->id, 'visibility' => 'members', 'color' => 'amber',
        ]);
        WalletCardMember::create(['wallet_card_id' => $emmaCard->id, 'user_id' => $sarah->id]);
        WalletCard::create([
            'owner_user_id' => $david->id, 'created_by' => $david->id, 'type' => 'custom',
            'name' => $this->t('David private parking card'), 'card_number' => 'PK-909033', 'code_payload' => 'PK-909033',
            'last4' => '9033', 'barcode_format' => 'code128', 'visibility' => 'private', 'color' => 'violet',
            'notes' => $this->t('David only. Other administrators cannot open this card.'),
        ]);
        WalletCard::create([
            'owner_user_id' => $sarah->id, 'created_by' => $sarah->id, 'type' => 'family',
            'name' => $this->t('Household pharmacy card'), 'card_number' => '4006381333931', 'code_payload' => '4006381333931',
            'last4' => '3931', 'barcode_format' => 'ean13', 'visibility' => 'family', 'color' => 'rose',
        ]);

        $formats = [
            ['EAN-8 demo card', '96385074', 'ean8', '5074'],
            ['UPC-A demo card', '036000291452', 'upca', '1452'],
            ['UPC-E demo card', '01234565', 'upce', '4565'],
            ['Data Matrix demo card', 'DM-WALLET-001', 'datamatrix', null],
            ['Aztec demo card', 'AZTEC-WALLET-001', 'aztec', null],
            ['PDF417 demo card', 'PDF417-WALLET-001', 'pdf417', null],
            ['QR demo card', 'QR-WALLET-001', 'qr', null],
            ['Code 128 demo card', 'C128-204418', 'code128', '4418'],
            ['Code 39 demo card', 'CODE39DEMO', 'code39', null],
            ['EAN-13 demo card', '5901234123457', 'ean13', '3457'],
        ];
        foreach ($formats as [$name, $payload, $format, $last4]) {
            WalletCard::create([
                'owner_user_id' => $sarah->id, 'created_by' => $sarah->id, 'type' => 'custom',
                'name' => $this->t($name), 'card_number' => $payload, 'code_payload' => $payload,
                'last4' => $last4 ?? WalletCard::last4($payload), 'barcode_format' => $format,
                'visibility' => 'family', 'color' => 'slate',
            ]);
        }

        $currency = $this->currency();
        WalletCard::create([
            'owner_user_id' => $sarah->id, 'created_by' => $sarah->id, 'type' => 'custom', 'kind' => 'coupon',
            'offer_type' => 'percent', 'usage' => 'single', 'status' => 'active',
            'name' => $this->t('Bakery 10% coupon'), 'redemption_code' => 'BAKE10',
            'code_payload' => 'BAKE10', 'barcode_format' => 'code128', 'discount_percent' => '10.00',
            'provider_name' => $this->t('Corner bakery'), 'visibility' => 'family', 'color' => 'amber',
            'expires_on' => $this->today->copy()->addDays(7)->toDateString(),
            'notes' => $this->t('Show the code at the till. One use.'),
        ]);
        WalletCard::create([
            'owner_user_id' => $david->id, 'created_by' => $david->id, 'type' => 'custom', 'kind' => 'coupon',
            'offer_type' => 'fixed', 'usage' => 'reusable', 'status' => 'active',
            'name' => $this->t('Cinema 5 off coupon'), 'redemption_code' => 'CINE5',
            'discount_amount' => '5.00', 'currency' => $currency,
            'provider_name' => $this->t('Neighborhood cinema'), 'visibility' => 'adults', 'color' => 'violet',
            'expires_on' => $this->today->copy()->addDays(20)->toDateString(),
        ]);
        $gift = WalletCard::create([
            'owner_user_id' => $sarah->id, 'created_by' => $sarah->id, 'type' => 'custom', 'kind' => 'voucher',
            'status' => 'active', 'name' => $this->t('Bookstore gift card'),
            'redemption_code' => 'GIFT-2044', 'code_payload' => 'GIFT-2044', 'barcode_format' => 'qr',
            'initial_value' => '50.00', 'remaining_value' => '32.50', 'currency' => $currency,
            'provider_name' => $this->t('Local bookstore'), 'visibility' => 'family', 'color' => 'green',
            'expires_on' => $this->today->copy()->addDays(1)->toDateString(),
            'notes' => $this->t('Balance is updated by hand after each shop visit.'),
        ]);
        WalletCardRedemption::create([
            'wallet_card_id' => $gift->id, 'user_id' => $sarah->id, 'action' => 'redeem',
            'amount' => '12.50', 'remaining_after' => '37.50', 'idempotency_key' => 'demo-gift-1',
            'note' => $this->t('Picture books'),
        ]);
        WalletCardRedemption::create([
            'wallet_card_id' => $gift->id, 'user_id' => $sarah->id, 'action' => 'redeem',
            'amount' => '5.00', 'remaining_after' => '32.50', 'idempotency_key' => 'demo-gift-2',
            'note' => $this->t('Bookmark and tea'),
        ]);
        WalletCard::create([
            'owner_user_id' => $sarah->id, 'created_by' => $sarah->id, 'type' => 'custom', 'kind' => 'coupon',
            'offer_type' => 'promo', 'usage' => 'single', 'status' => 'redeemed',
            'name' => $this->t('Used pharmacy coupon'), 'redemption_code' => 'RXUSED',
            'provider_name' => $this->t('Household pharmacy'), 'visibility' => 'family', 'color' => 'rose',
            'expires_on' => $this->today->copy()->addMonth()->toDateString(),
        ]);
        WalletCard::create([
            'owner_user_id' => $david->id, 'created_by' => $david->id, 'type' => 'custom', 'kind' => 'coupon',
            'offer_type' => 'percent', 'usage' => 'single', 'status' => 'active',
            'name' => $this->t('Expired shoe coupon'), 'discount_percent' => '15.00',
            'redemption_code' => 'SHOE15', 'visibility' => 'adults', 'color' => 'slate',
            'expires_on' => $this->today->copy()->subDays(3)->toDateString(),
        ]);
        WalletCard::create([
            'owner_user_id' => $maya->id, 'created_by' => $maya->id, 'type' => 'loyalty', 'kind' => 'card',
            'name' => $this->t('Maya transit card'), 'card_number' => 'TR-778800', 'code_payload' => 'TR-778800',
            'last4' => '8800', 'barcode_format' => 'code128', 'cardholder_user_id' => $maya->id,
            'visibility' => 'private', 'color' => 'blue',
            'notes' => $this->t('Maya only. Other family members cannot open this card.'),
        ]);
        $shared = WalletCard::create([
            'owner_user_id' => $sarah->id, 'created_by' => $sarah->id, 'type' => 'custom', 'kind' => 'coupon',
            'offer_type' => 'promo', 'usage' => 'reusable', 'status' => 'active',
            'name' => $this->t('Shared with Maya coupon'), 'redemption_code' => 'MAYAOK',
            'visibility' => 'members', 'color' => 'amber',
            'notes' => $this->t('Maya can see this coupon. She cannot edit or redeem it.'),
        ]);
        WalletCardMember::create(['wallet_card_id' => $shared->id, 'user_id' => $maya->id]);
        WalletCard::create([
            'owner_user_id' => $sarah->id, 'created_by' => $sarah->id, 'type' => 'custom', 'kind' => 'voucher',
            'status' => 'depleted', 'name' => $this->t('Depleted cafe voucher'),
            'initial_value' => '20.00', 'remaining_value' => '0.00', 'currency' => $currency,
            'visibility' => 'family', 'color' => 'rose',
        ]);

        $link = function (string $item, string $shop): void {
            $card = WalletCard::query()->where('name', $this->t($item))->first();
            $store = ShoppingShop::query()->where('name', $this->t($shop))->first();
            if ($card && $store) {
                $card->forceFill(['shopping_shop_id' => $store->id, 'shopping_shop_name' => $store->name])->save();
            }
        };
        $link('Bakery 10% coupon', 'Corner Bakery');
        $link('Shared with Maya coupon', 'Corner Bakery');
        $link('Bookstore gift card', 'Local Bookstore');
        $link('Emma bookstore card', 'Local Bookstore');
        $link('Household pharmacy card', 'Household Pharmacy');
        $link('Used pharmacy coupon', 'Household Pharmacy');
        $link('Cinema 5 off coupon', 'Neighborhood Cinema');
        $link('Maya transit card', 'Target');
        $link('Library card', 'Local Bookstore');
        $link('Family gym pass', 'Costco');
    }

    private function demoWalletPhoto(string $name): ?string
    {
        $path = "demo/{$name}.png";
        try {
            $disk = Storage::disk(StoredImage::disk());
            if (! $disk->exists($path)) {
                $disk->put($path, (string) file_get_contents(database_path("seeders/demo-images/{$name}.png")));
            }
            $thumb = StoredImage::thumbPath($path);
            if (! $disk->exists($thumb)) {
                $disk->put($thumb, (string) file_get_contents(database_path("seeders/demo-images/{$name}.png")));
            }

            return $path;
        } catch (\Throwable $e) {
            Log::warning('demo wallet photo skipped', ['image' => $name, 'error' => $e->getMessage()]);

            return null;
        }
    }

    private function demoShopLogo(string $name): ?string
    {
        $path = 'demo/'.$name.'.png';
        try {
            $disk = Storage::disk(StoredImage::disk());
            $file = database_path("seeders/demo-images/{$name}.png");
            $bytes = (string) file_get_contents($file);
            if (! $disk->exists($path)) {
                $disk->put($path, $bytes);
            }
            $thumb = StoredImage::thumbPath($path);
            if (! $disk->exists($thumb)) {
                $disk->put($thumb, $bytes);
            }

            return $path;
        } catch (\Throwable $e) {
            Log::warning('demo shop logo skipped', ['image' => $name, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** Title, description, tags, ingredient names/notes and steps through t(); quantities and unit codes stay. */
    private function localizeRecipe(array $r): array
    {
        foreach (['title', 'description'] as $k) {
            $r[$k] = $this->t($r[$k]);
        }
        $r['tags'] = array_map(fn ($tag) => $this->t($tag), $r['tags']);
        $r['steps'] = array_map(fn ($step) => $this->t($step), $r['steps']);
        $r['ingredients'] = array_map(fn ($i) => ['name' => $this->t($i['name'])] + (isset($i['note']) ? ['note' => $this->t($i['note'])] : []) + $i, $r['ingredients']);

        return $r;
    }

    /**
     * Text in the demo's language, looked up by its English original in database/seeders/demo/{locale}.php.
     * A missing translation throws: a half-English screenshot is worse than a failed seed. Text without
     * letters (quantities like "4", phone numbers) needs no entry.
     */
    private function t(?string $en): ?string
    {
        if ($en === null || $this->locale === 'en' || ! preg_match('/\p{L}/u', $en)) {
            return $en;
        }

        return $this->lang['strings'][$en]
            ?? throw new \LogicException("DemoSeeder: no {$this->locale} text for \"{$en}\" in database/seeders/demo/{$this->locale}.php");
    }

    private function currency(): string
    {
        return $this->locale === 'en' ? 'USD' : 'EUR';
    }

    private function units(): string
    {
        return $this->locale === 'en' ? 'imperial' : 'metric';
    }

    /**
     * A demo photo: shipped in the repo (database/seeders/demo-images/{name}.webp + .thumb.jpg) and copied
     * to a FIXED path on the media disk only when missing, so hourly resets don't re-upload, and a visitor who
     * deletes a demo photo just gets it back on the next reset. Decorative only: if storage is unreachable
     * the demo seeds without photos instead of failing the whole reset.
     */
    private function demoImage(string $name): ?string
    {
        $path = "demo/{$name}.webp";
        try {
            $disk = Storage::disk(StoredImage::disk());
            if (! $disk->exists($path)) {
                $disk->put($path, (string) file_get_contents(database_path("seeders/demo-images/{$name}.webp")));
                $disk->put(StoredImage::thumbPath($path), (string) file_get_contents(database_path("seeders/demo-images/{$name}.thumb.jpg")));
            }

            return $path;
        } catch (\Throwable $e) {
            Log::warning('demo image skipped', ['image' => $name, 'error' => $e->getMessage()]);

            return null;
        }
    }

    private function people(): void
    {
        $sarah = $this->u['Sarah'];
        $now = $this->today->copy()->startOfDay();
        // Localized name lists keep the English sizes (120 and 61), which the no-repeat argument above relies on.
        $first = $this->lang['first'] ?? self::FIRST;
        $last = $this->lang['last'] ?? self::LAST;
        $people = [];
        foreach (self::MEMBERS as $m) {
            $people[$this->t($m['name'])] = $m['birthday'];
        }
        $leap = Carbon::create(2024, 1, 1); // any leap year: only month/day are taken from it
        for ($d = 0; $d < 366; $d++) {
            $date = $leap->copy()->addDays($d);
            $name = $first[$d % count($first)].' '.$last[($d * 7) % count($last)];
            $year = 1948 + ($d * 17) % 62;
            if ($date->month === 2 && $date->day === 29) {
                $year -= $year % 4; // 1948..2008: every multiple of 4 in range is a leap year
            }
            $people[$name] = sprintf('%04d-%02d-%02d', $year, $date->month, $date->day);
        }

        $rows = [];
        foreach ($people as $name => $birthday) {
            $rows[] = ['family_id' => CurrentFamily::id(), 'name' => $name, 'created_by' => $sarah->id, 'created_at' => $now, 'updated_at' => $now];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            Person::insert($chunk);
        }
        $ids = Person::pluck('id', 'name');

        $dates = [];
        foreach ($people as $name => $birthday) {
            [$y, $m, $day] = array_map('intval', explode('-', $birthday));
            $dates[] = [
                'family_id' => CurrentFamily::id(), 'person_id' => $ids[$name], 'birthdate' => $birthday,
                'month' => $m, 'day' => $day, 'created_at' => $now, 'updated_at' => $now,
            ];
        }
        foreach (array_chunk($dates, 200) as $chunk) {
            DB::table('birthdays_dates')->insert($chunk);
        }

        // A few phone numbers on the grandparents so the contact cards aren't all bare.
        foreach ([['Grandma Jo (Josephine Miller)', '703-555-0117'], ['Grandpa Frank (Frank Miller)', '703-555-0118'], ['Nana Ruth (Ruth Callahan)', '804-555-0163']] as $i => [$name, $phone]) {
            // ponytail: phone numbers stay US-format in every locale; contact cards aren't in any screenshot.
            $person = Person::create(['name' => $this->t($name), 'created_by' => $sarah->id]);
            $person->contactMethods()->create(['family_id' => CurrentFamily::id(), 'type' => 'phone', 'label' => 'Mobile', 'value' => $phone, 'position' => 0]);
            DB::table('birthdays_dates')->insert([
                'family_id' => CurrentFamily::id(), 'person_id' => $person->id, 'birthdate' => ['1951-08-03', '1949-11-21', '1955-04-17'][$i],
                'month' => [8, 11, 4][$i], 'day' => [3, 21, 17][$i], 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    // ---- Days to remember ------------------------------------------------------------------------------

    // Relative to today so Home always has something: a Quiet day today (its note and Call family, linked to Nana
    // Ruth who has a phone), a Celebrate day coming up, and a few further out for the list's months.
    private function days(): void
    {
        $sarah = $this->u['Sarah'];
        $ruth = Person::where('name', $this->t('Nana Ruth (Ruth Callahan)'))->value('id');
        // [title, tone, icon, days from today, years ago (null = no year), note, linked person, remind days]
        $days = [
            ['Grandpa Walter', 'quiet', 'leaf', 0, 3, 'His stories at the kitchen table.', $ruth, 3],
            ["Biscuit's adoption day", 'celebrate', 'paw-print', 5, 3, null, null, null],
            ["Sarah & David's wedding", 'celebrate', 'heart', 18, 14, null, null, 7],
            ['Moved into our home', 'celebrate', 'house', 39, 6, null, null, null],
            ['Aunt Maria', 'quiet', 'flower-2', 75, 7, 'The roses in her garden.', null, 3],
        ];
        foreach ($days as [$title, $tone, $icon, $in, $ago, $note, $person, $remind]) {
            $date = $this->today->copy()->addDays($in);
            $day = Day::create([
                'title' => $this->t($title), 'tone' => $tone, 'icon' => $icon, 'month' => $date->month, 'day' => $date->day,
                'year' => $ago === null ? null : $date->year - $ago, 'note' => $this->t($note),
                'person_ids' => $person ? [$person] : null, 'remind_days' => $remind, 'created_by' => $sarah->id,
            ]);
            $day->shares()->create(['user_id' => $sarah->id, 'role' => 'owner']);
        }
    }

    // ---- Notifications ---------------------------------------------------------------------------------

    // A populated feed for Sarah (the /demo login), grouped today/yesterday with a read/unread mix, so the
    // notifications page (and its viewport screenshot) never shows the empty state. Written straight to the
    // `notifications` table (not Notify::toAccessOf / ->notify()) so each row gets an exact backdated
    // created_at/read_at instead of "now" for every row, and to avoid firing real web-push sends for demo data.
    private function notifications(): void
    {
        $sarah = $this->u['Sarah'];
        $groceries = ShoppingList::where('name', $this->t('Weekly groceries'))->first();
        $weekend = TaskList::where('name', $this->t('Weekend projects'))->first();
        $deckStep = Task::where('task_list_id', $weekend?->id)->where('title', $this->t('Fix the wobbly deck step'))->first();
        $others = SpendEvent::where('name', Translations::get('spending.others_list', $this->locale))->first();
        $trip = SpendEvent::where('name', $this->t('Fall road trip'))->first();
        $kitchen = Project::where('name', $this->t('Kitchen refresh'))->first();
        $sinkLight = Task::whereNull('task_list_id')->where('title', $this->t('Swap the sink light'))->first();

        $today = $this->today->copy();
        $yesterday = $this->today->copy()->subDay();
        $row = fn (string $category, string $title, string $body, string $url, Carbon $at, bool $read) => [
            'id' => (string) Str::uuid(), 'type' => PushAlert::class, 'notifiable_type' => User::class, 'notifiable_id' => $sarah->id,
            'data' => json_encode([
                'title' => $title, 'body' => $body, 'url' => $url, 'category' => $category, 'categoryLabel' => NotificationCategories::label($category),
            ]),
            'read_at' => $read ? $at : null, 'created_at' => $at, 'updated_at' => $at,
        ];

        $rows = [];
        if ($groceries) {
            $rows[] = $row('shopping', $groceries->name, "{$this->u['David']->name} added 3 items to {$groceries->name}", "/m/shopping/lists/{$groceries->id}", $today->copy()->setTime(9, 12), false);
        }
        if ($weekend && $deckStep) {
            $rows[] = $row('tasks', $weekend->name, "{$this->u['Emma']->name} finished \"{$deckStep->title}\"", "/m/tasks/lists/{$weekend->id}", $today->copy()->setTime(8, 40), false);
        }
        if ($others) {
            $rows[] = $row('spending', $others->name, "{$this->u['David']->name} paid \$62.10 for Gas, Camry", "/m/spending/events/{$others->id}", $today->copy()->setTime(7, 55), false);
        }
        if ($trip) {
            $rows[] = $row('spending', $trip->name, "{$this->u['David']->name} settled up \$120 with you", "/m/spending/events/{$trip->id}", $yesterday->copy()->setTime(18, 20), true);
        }
        if ($kitchen && $sinkLight) {
            $rows[] = $row('tasks', $kitchen->name, "{$this->u['David']->name} assigned you: {$sinkLight->title}", $kitchen->path(), $yesterday->copy()->setTime(14, 5), true);
        }
        DB::table('notifications')->insert($rows);
    }
}
