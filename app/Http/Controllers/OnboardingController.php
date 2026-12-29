<?php

namespace App\Http\Controllers;

use App\Http\Middleware\TrackLastSeen;
use App\Mail\HandoffLinkMail;
use App\Models\Family;
use App\Models\User;
use App\Support\Analytics;
use App\Support\Auth\Handoff;
use App\Support\Billing\Billing;
use App\Support\Modules\Hooks;
use App\Support\Modules\ModuleRegistry;
use App\Support\NewUserList;
use App\Support\Region;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Theming\ThemeTokens;
use App\Support\Translations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Notifications\NotificationCategories;

class OnboardingController extends Controller
{
    // Once a user belongs to a family, onboarding is done: bounce them to the app instead of
    // letting them create a second family through the first-run flow.
    // `?preview=1` on a GET shows the screen anyway (the viewport checks run as the demo family, and it's how
    // to look at a step again). Only the page renders: every POST still goes through this guard.
    private function redirectIfOnboarded(Request $request): ?RedirectResponse
    {
        if ($request->isMethod('GET') && $request->boolean('preview')) {
            return null;
        }

        return $request->user()->families()->exists()
            ? to_route('dashboard')
            : null;
    }

    // "About you": the first step for every new account (RegisteredUserController::registered), and where
    // RequireName sends anyone still without a name. Language and colours save as they're picked, through the
    // same endpoints as Settings (so the page switches language / skin in place); the form saves the name.
    public function about(Request $request): Response
    {
        $user = $request->user();
        $browser = Translations::fromBrowser($request);
        // Prefer a language spoken near them; else the first of ours that isn't the one on screen.
        $near = array_diff(Translations::spokenIn(TrackLastSeen::country($request)), [app()->getLocale()]);
        $example = collect($near)->first() ?? collect(array_keys(Translations::LOCALES))->first(fn ($c) => $c !== app()->getLocale());

        return Inertia::render('onboarding/about-you', [
            'name' => $user->name,
            'locales' => Translations::options(),
            'currentLocale' => app()->getLocale(),
            // The language list: the browser's own on top (ticked at the start), then what's spoken where they are
            // (from their IP, Cloudflare's country), then the rest.
            'browser' => ['code' => $browser, 'tag' => Translations::browserTag($request, $browser)],
            'near' => array_values(array_diff(Translations::spokenIn(TrackLastSeen::country($request)), [$browser])),
            // The preview note's example: another language, "Pick Română and this card says “Bună dimineața, Ana.”".
            'example' => ['code' => $example, 'greeting' => Translations::get('onboarding.preview_greeting', $example)],
            'themes' => ThemeTokens::available(),
            'currentTheme' => $user->theme,
            'themeCss' => ThemeTokens::css(ThemeTokens::resolve($user, CurrentFamily::id())),
        ]);
    }

    public function saveAbout(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:255']]);
        $user = $request->user();
        $newAccount = blank($user->name); // email-code sign-ups get their name here, not at sign-up
        // The language they're looking at is theirs from now on, picked or not (it came from the browser).
        $user->update(['name' => trim($data['name']), 'locale' => $user->locale ?? app()->getLocale()]);
        if ($newAccount) {
            NewUserList::add($user);
        }

        // Arrived from an invitation: finish joining that family instead of creating one.
        if ($token = $request->session()->get('invite_token')) {
            return to_route('invite.show', $token);
        }

        // Back to wherever sign-in was heading (e.g. connecting Claude), else on through onboarding.
        return redirect()->intended(route($user->families()->exists() ? 'dashboard' : 'onboarding.index', absolute: false));
    }

    // Welcome: what the next four steps are and the no-card promise (design-app.pen "Onboarding · Flow", 00).
    public function index(Request $request): RedirectResponse|Response
    {
        return $this->redirectIfOnboarded($request)
            ?? Inertia::render('onboarding/welcome', [
                'firstName' => str($request->user()->name)->before(' ')->toString(),
            ]);
    }

    // Step 1, "What should we call your family?": name (with suggestions), colour + symbol, region & units.
    // Back from step 2 lands here again with the family already made: the form then edits it (`family` set).
    public function create(Request $request): RedirectResponse|Response
    {
        $family = $this->onboardingFamily($request);
        if (! $family && ($redirect = $this->redirectIfOnboarded($request))) {
            return $redirect;
        }

        return Inertia::render('onboarding/create-family', [
            'userName' => (string) $request->user()->name,
            'colors' => Family::ONBOARDING_COLORS,
            'region' => $this->region($request),
            'family' => $family?->only(['name', 'color', 'symbol']),
        ]);
    }

    /**
     * The "Region & units" row: the country Cloudflare saw this request come from, plus whatever the modules
     * derive from it (Spending: currency; Vehicles: km or miles) and the country list the shared sheet picks
     * from (App\Support\Region). Core doesn't know which modules care; store() hands what was sent back to
     * them through `family.region.save`.
     *
     * @return array<string, mixed>
     */
    private function region(Request $request): array
    {
        $country = TrackLastSeen::country($request);
        $name = $country ? \Locale::getDisplayRegion('-'.$country, app()->getLocale()) : null;

        return ['country' => $country, 'countryName' => $name ?: null, ...Region::derive($country), 'countries' => Region::countries(), 'timezones' => Region::timezones()];
    }

    public function store(Request $request): RedirectResponse
    {
        $editing = $this->onboardingFamily($request);
        if (! $editing && ($redirect = $this->redirectIfOnboarded($request))) {
            return $redirect;
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:255'],
            // Constrained to the palettes the pickers offer (the onboarding one, and the older settings one),
            // so a crafted request can't store arbitrary values that would later render as raw text in the UI.
            'color' => ['required', 'string', 'in:'.implode(',', [...Family::ONBOARDING_COLORS, ...Family::COLORS])],
            // The new onboarding picks a symbol; the emoji stays accepted (and defaults in the column) so a
            // family always has the older mark to fall back on.
            'symbol' => ['nullable', 'string', Family::SYMBOL_RULE],
            'emoji' => ['nullable', 'string', 'in:'.implode(',', Family::EMOJIS)],
        ]);

        $user = $request->user();

        // Came back to step 1 from step 2: rename / restyle the family made a moment ago, then carry on.
        if ($editing) {
            $editing->update(['name' => $data['name'], 'color' => $data['color'], 'symbol' => $data['symbol'] ?? null]);

            return $this->advance($user, 'invite');
        }

        $family = Family::create([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'color' => $data['color'],
            'emoji' => $data['emoji'] ?? '🏡',
            'symbol' => $data['symbol'] ?? null,
            'owner_id' => $user->id,
            // The skin they picked on About you becomes the family's: skins are per family (ThemeTokens::resolve).
            'theme' => $user->theme,
        ]);
        $family->members()->attach($user, ['role' => 'admin']);
        app(ModuleRegistry::class)->enableAll($family->id);
        // Modules set up their per-family defaults here (e.g. Spending's currency, Vehicles' units: from where the
        // person signs up, or what they changed in the "Region & units" row), with the request for context.
        // Core doesn't know which modules care.
        app(Hooks::class)->fire('family.created', $family, $request);
        // What the "Region & units" sheet sent (currency, units...), stored by the modules that own each value,
        // the same way Settings › Region & units saves. After family.created, so a pick beats the country guess.
        // `timezone` is the creator's browser zone (or their pick in the sheet). A zone this PHP doesn't know must
        // never block making the family: it's dropped, FamilyClock falls back to UTC and an admin's next visit or
        // Settings fills it (FillFamilyTimezone).
        $input = $request->all();
        if (Validator::make($input, ['timezone' => ['nullable', 'string', Region::TIMEZONE_RULE]])->fails()) {
            unset($input['timezone']);
        }
        Region::save($family, $input);
        Analytics::track($user, 'family_created', [], '/onboarding');
        // Onboarding funnel, browser side (docs/analytics.md): one `onboarding_<step>` per finished step.
        Analytics::queue('onboarding_family', ['symbol' => $family->symbol ?? 'emoji']);

        // Make it the active tenant immediately (SetActiveFamily reads this on the next request).
        $request->session()->put('active_family_id', $family->id);

        return $this->advance($user, 'invite');
    }

    // Step 2, "Who shares your home?": email invites with a role each, or the family's share link.
    public function invite(Request $request): RedirectResponse|Response
    {
        if (! $family = $this->onboardingFamily($request)) {
            return $this->leave($request);
        }

        return Inertia::render('onboarding/invite', [
            'link' => FamilyInviteController::link($family, $request->user()),
            'invited' => $family->invitations()->whereNotNull('email')->get()
                ->map(fn ($i) => ['email' => $i->email, 'role' => $i->role === 'teen' ? 'teen' : 'adult'])->values(),
        ]);
    }

    public function sendInvites(Request $request): RedirectResponse
    {
        if (! $family = $this->onboardingFamily($request)) {
            return $this->leave($request);
        }

        // Adult = admin (sees and edits everything, like the person inviting), Teen = teen (their lists, tasks,
        // calendar and Wallet, see Family::ROLES). Empty list = "I'll invite them later".
        $data = $request->validate([
            'invites' => ['array', 'max:20'],
            'invites.*.email' => ['required', 'email', 'max:255', 'distinct'],
            'invites.*.role' => ['required', 'in:adult,teen'],
        ]);
        $invites = collect($data['invites'] ?? [])
            ->reject(fn ($i) => $family->members()->where('email', $i['email'])->exists());

        foreach ($invites as $i) {
            FamilyInviteController::send($family, $i['email'], $i['role'] === 'adult' ? 'admin' : 'teen', $request->user());
        }
        Analytics::queue('onboarding_invites', ['count' => $invites->count()]);

        return $this->advance($request->user(), $this->next('invite'));
    }

    // The modules a family picks from in step 3 (design order). Add-ons that extend one of these (important /
    // recurring to-dos, expense import) and Notifications aren't choices: they stay on.
    private const PICKABLE = ['shopping', 'tasks', 'calendar', 'spending', 'notes', 'recipes', 'inventory', 'vehicles', 'projects', 'contacts', 'birthdays'];

    // Suggested when nothing's been picked yet: the four the design starts ticked.
    private const SUGGESTED = ['shopping', 'tasks', 'calendar', 'spending'];

    // Step 3, "Pin your top 4": every module is already on (enableAll when the family was made), so nothing is turned
    // on or off here. The four picks are only what sits on top of this person's dashboard and sidebar
    // (users.pinned_modules), changeable anytime.
    public function modules(Request $request): RedirectResponse|Response
    {
        if (! $family = $this->onboardingFamily($request)) {
            return $this->leave($request);
        }
        $registry = app(ModuleRegistry::class);
        $available = array_values(array_filter(self::PICKABLE, fn ($id) => $registry->isInstalled($id)));
        $pinned = array_values(array_intersect($request->user()->pinned_modules ?? [], $available));

        return Inertia::render('onboarding/modules', [
            'available' => $available,
            // Back from a later step: what they pinned. First time: the suggestion the design starts with.
            'picked' => $pinned ?: array_values(array_intersect(self::SUGGESTED, $available)),
            'requestsUrl' => config('familywell.requests_url') ?: null,
        ]);
    }

    public function saveModules(Request $request): RedirectResponse
    {
        if (! $family = $this->onboardingFamily($request)) {
            return $this->leave($request);
        }
        $registry = app(ModuleRegistry::class);
        $available = array_values(array_filter(self::PICKABLE, fn ($id) => $registry->isInstalled($id)));
        $data = $request->validate([
            'modules' => ['required', 'array', 'min:1', 'max:4'],
            'modules.*' => ['string', 'distinct', 'in:'.implode(',', $available)],
        ]);

        $request->user()->forceFill(['pinned_modules' => array_values($data['modules'])])->save();
        Analytics::queue('onboarding_modules', ['modules' => implode(',', $data['modules'])]);

        return $this->advance($request->user(), $this->next('modules'));
    }

    /**
     * Step 4: on a phone, "Put FamilyWell on your Home Screen" (required: it's the only way reminders reach an
     * iPhone). The page moves on by itself once it runs installed (display-mode: standalone), which is also
     * where RequireFamily brings someone who opens the new Home Screen icon. On a computer it's "Now take it to
     * your phone": a QR code / emailed link that signs the phone in (Handoff), or installing on the computer.
     */
    public function install(Request $request): RedirectResponse|Response
    {
        $setup = $this->setupMode($request);
        if (! $setup && ! $this->onboardingFamily($request)) {
            return $this->leave($request);
        }

        return Inertia::render('onboarding/install', [
            'email' => $request->user()->email,
            // Polled by the computer while the phone does this step: once the phone has moved on, so does it.
            'step' => fn () => $setup ? $request->user()->fresh()->setup_step : $request->user()->fresh()->onboarding_step,
            // Opened from the browser's "Install the app" nudge, not the onboarding: back leads Home (startSetup).
            'setup' => $setup,
            // ?preview=1 shows the screen without following anyone's progress.
            'preview' => $request->boolean('preview'),
        ]);
    }

    public function saveInstall(Request $request): RedirectResponse
    {
        $setup = $this->setupMode($request);
        if (! $setup && ! $this->onboardingFamily($request)) {
            return $this->leave($request);
        }
        // How they got past it, for the funnel: opened installed, installed on the computer, or the phone's
        // "continue in the browser" escape (shown only after a while, for browsers that can't install).
        $data = $request->validate(['via' => ['required', 'in:standalone,desktop,browser']]);
        Analytics::queue('onboarding_installed', ['via' => $data['via']]);
        // For the next screens: the "Opened from your Home Screen" pill and the recap's install line.
        $request->session()->put('onboarding.installed_via', $data['via']);
        if ($setup) {
            // The nudge's setup: installed, now the alerts (then Home, see saveNotifications).
            $request->user()->forceFill(['setup_step' => 'notifications'])->save();

            return to_route('onboarding.notifications');
        }

        return $this->advance($request->user(), $this->next('install'));
    }

    // A fresh sign-in link for the computer's QR code. JSON, so the page can renew it before it expires.
    public function handoff(Request $request): JsonResponse
    {
        // The nudge's setup uses the same install step, so its QR code too (setupMode).
        abort_unless($this->onboardingFamily($request) || $this->setupMode($request), 403);

        return response()->json(['url' => Handoff::create($request->user()), 'ttl' => Handoff::TTL_MINUTES * 60]);
    }

    // "No camera handy? We'll email you a sign-in link." Only ever to the account's own address: a link that
    // signs this account in must not be sendable to someone else's inbox.
    public function emailHandoff(Request $request): RedirectResponse
    {
        if (! $this->onboardingFamily($request) && ! $this->setupMode($request)) {
            return $this->leave($request);
        }
        Mail::to($request->user()->email)->send(new HandoffLinkMail(Handoff::create($request->user())));

        return back();
    }

    // GET /h/{token}: the phone end of the QR code / emailed link. Signs in, then the app resumes the onboarding.
    public function useHandoff(Request $request, string $token): RedirectResponse
    {
        $user = Handoff::consume($token);
        if (! $user) {
            return to_route('login')->with('status', __('That sign-in link has expired or was already used. Sign in to carry on.'));
        }
        Auth::login($user, remember: true);
        $request->session()->regenerate();

        // Signed in on the phone from the computer's setup step: carry on there (the onboarding resumes by itself).
        return $user->onboarding_step === null && $user->setup_step ? to_route("onboarding.{$user->setup_step}") : to_route('dashboard');
    }

    /**
     * Step 5 (design 05 / D05): what FamilyWell may notify about, with real-looking examples from the modules they
     * pinned. The toggles save through Settings' own endpoint (push.prefs) and the browser asks for permission;
     * this only records the answer and moves on.
     */
    public function notifications(Request $request): RedirectResponse|Response
    {
        $setup = $this->setupMode($request);
        if (! $family = ($setup ? Family::find(CurrentFamily::id()) : $this->onboardingFamily($request))) {
            return $this->leave($request);
        }
        // A toggle per PINNED module that has a push category (Calendar has none yet, so it isn't offered).
        $categories = array_values(array_intersect(self::PICKABLE, $this->pinned($request->user(), $family), NotificationCategories::ids()));

        return Inertia::render('onboarding/notifications', [
            'categories' => $categories,
            'names' => $this->invitedNames($family) ?: [str($request->user()->name)->before(' ')->toString()],
            'installedVia' => $request->session()->get('onboarding.installed_via'),
            'setup' => $setup,
        ]);
    }

    public function saveNotifications(Request $request): RedirectResponse
    {
        $setup = $this->setupMode($request);
        if (! $setup && ! $this->onboardingFamily($request)) {
            return $this->leave($request);
        }
        $data = $request->validate(['granted' => ['required', 'boolean']]);
        Analytics::queue('onboarding_notifications', ['granted' => $data['granted'] ? 'yes' : 'no']);
        if ($setup) {
            // The end of the nudge's setup: back to the app, not on to the plan / recap of an onboarding.
            $request->user()->forceFill(['setup_step' => null])->save();

            return to_route('dashboard');
        }

        return $this->advance($request->user(), $this->next('notifications'));
    }

    // Step 6, "Welcome to <family>" (design 06 / D06): the recap of what they built, then the tour or straight on.
    public function ready(Request $request): RedirectResponse|Response
    {
        if (! $family = $this->onboardingFamily($request)) {
            return $this->leave($request);
        }
        $user = $request->user();
        $pinned = $this->pinned($user, $family);
        $pushOn = $user->pushSubscriptions()->exists()
            ? count(array_filter(array_intersect_key($user->notification_prefs ?? [], array_flip($pinned)), fn ($on) => $on))
            : 0;

        return Inertia::render('onboarding/ready', [
            'family' => $family->only(['name', 'color', 'symbol', 'emoji']),
            'me' => str($user->name)->before(' ')->toString(),
            'invited' => $this->invitedNames($family),
            // "All 11 modules on", "Pinned: Shopping, Tasks, ...": every module is on, four are pinned.
            'moduleCount' => count(array_intersect(self::PICKABLE, app(ModuleRegistry::class)->enabledIds($family->id))),
            'pinned' => $pinned,
            'installedVia' => $request->session()->get('onboarding.installed_via'),
            'pushOn' => $pushOn,
            // The plan row of the recap: only where there's billing, and only once it's paid (the plan step comes first).
            'plan' => Billing::enabled() && Billing::isPaid($family) && $family->subscription_plan
                ? ['tier' => $family->subscription_tier ?? 'basic', 'cycle' => $family->subscription_plan, 'renews' => $family->subscription_period_end?->toIso8601String()]
                : null,
        ]);
    }

    // "Show me around" (tour = true) or "Skip the tour". The tour runs on the real dashboard (shared `tour` prop).
    public function saveReady(Request $request): RedirectResponse
    {
        if (! $this->onboardingFamily($request)) {
            return $this->leave($request);
        }
        $tour = $request->boolean('tour');
        Analytics::queue('onboarding_ready', ['tour' => $tour ? 'yes' : 'no']);
        if ($tour) {
            $request->user()->forceFill(['onboarding_step' => 'tour'])->save();

            return to_route('dashboard');
        }

        return $this->advance($request->user(), $this->next('tour'));
    }

    // End of the tour ("Let's go" or "Skip tour"), from the dashboard.
    public function finishTour(Request $request): RedirectResponse
    {
        if ($request->user()->onboarding_step !== 'tour') {
            return to_route('dashboard');
        }
        Analytics::queue('onboarding_toured');

        return $this->advance($request->user(), $this->next('tour'));
    }

    /**
     * Plan & pay (design 06 / T09 / D09): right after the notifications, before the "home is ready" recap and the
     * tour, and only where billing is on. Hard paywall: this is also where RequireFamily sends any locked family, so
     * there is no way into the app without paying here. One page, Basic or Pro (when Pro is on offer), yearly
     * preselected, the total in plain sight, paid right here with Stripe Elements (Apple Pay / Google Pay through the
     * Express Checkout Element, cards through the Payment Element). See subscribe() and paid().
     */
    public function plan(Request $request): RedirectResponse|Response
    {
        if (! Billing::enabled() || ! $family = $this->payingFamily($request)) {
            return $this->leave($request);
        }
        // Nothing to buy: the family is comped (VIP / lifetime, given from admin), already paying, or the demo. The
        // onboarding family is returned even when paid (payingFamily), so without this an admin's VIP grant left the
        // person on checkout (2026-11-01). Carry on where a payment would have led.
        if (Billing::isPaid($family) && ! $request->boolean('preview')) {
            $user = $request->user();
            $onboarding = $user->onboarding_step === 'plan';
            $user->forceFill(['onboarding_step' => $onboarding ? 'ready' : null])->save();

            return to_route($onboarding ? 'onboarding.ready' : 'dashboard');
        }

        return Inertia::render('onboarding/plan', [
            'family' => $family->only(['name']),
            'invited' => $this->invitedNames($family),
            'pricing' => Billing::pricing(),
            // The list prices, for the "Discount" line while the intro offer lasts; per tier.
            'standard' => [
                'basic' => $this->amounts('standard'),
                'pro' => config('familywell.pricing.pro.standard'),
            ],
            // What each tier says it includes ("1 GB · 30 AI points"): display copy, see config familywell.tiers.
            'tiers' => config('familywell.tiers'),
            // Publishable key only (it's meant for the browser); the secret never leaves the server.
            'stripeKey' => config('services.stripe.key'),
            // VAT / sales tax where they are (null = none to add): {country, percent}, added on top of the price.
            'tax' => Billing::taxRate(self::buyerIp($request)),
            // The promo code they applied (kept in the session until they pay or remove it), or null.
            'promo' => $request->session()->get('onboarding.promo'),
            'email' => $request->user()->email,
            'failed' => $request->boolean('failed'),
            'paid' => false,
            'next' => null,
            'selfHostingUrl' => config('familywell.self_hosting_url') ?: null,
            // Days of the free trial left (0 once it's over): while there are some, the step offers "Start my free
            // days" past the checkout (startTrial); after, it's the paywall and paying is the only way in.
            'trialDaysLeft' => Billing::trialDaysLeft($family),
            'trialDays' => Billing::TRIAL_DAYS,
            // Where "back" goes: the previous onboarding step, Settings > Family when they came from Billing during the
            // trial, or nowhere once the trial is over (every app page would bounce back here).
            'onboarding' => $onboarding = $request->user()->onboarding_step === 'plan',
            'back' => $onboarding ? route('onboarding.notifications') : (Billing::hasAccess($family) ? route('settings.family') : null),
            // Who the one price covers, payer first, for the "One price for the whole family" card (design 06).
            'members' => [str($request->user()->name)->before(' ')->toString(), ...$this->invitedNames($family)],
        ]);
    }

    /**
     * "Start my 5 free days": past the plan step with no card, on to the recap (or the app when a lapsed family is
     * here outside the onboarding). Only while the trial lasts; after it the plan step is the paywall.
     */
    public function startTrial(Request $request): RedirectResponse
    {
        abort_unless(Billing::enabled() && ($family = $this->payingFamily($request)) && ! Billing::paywallDue($family), 403);
        $user = $request->user();
        $onboarding = $user->onboarding_step === 'plan';
        $user->forceFill(['onboarding_step' => $onboarding ? 'ready' : null])->save();
        Analytics::queue('trial_started', ['days' => Billing::trialDaysLeft($family)]);

        return to_route($onboarding ? 'onboarding.ready' : 'dashboard');
    }

    // Apply a promo code (design 06a): checked against Stripe's promotion codes now, so a bad one is a line under
    // the field instead of a failed payment. Stored in the session; subscribe() puts it on the subscription.
    public function applyPromo(Request $request): JsonResponse
    {
        abort_unless(Billing::enabled() && $this->payingFamily($request), 403);
        $code = strtoupper(trim((string) $request->validate(['code' => ['required', 'string', 'max:64']])['code']));
        $promo = Billing::promoCode($code);
        if (! $promo) {
            return response()->json(['message' => Translations::get('onboarding.promo_invalid', $request->user()->locale ?? 'en')], 422);
        }
        $request->session()->put('onboarding.promo', $promo);

        return response()->json($promo);
    }

    public function removePromo(Request $request): \Illuminate\Http\Response
    {
        $request->session()->forget('onboarding.promo');

        return response()->noContent();
    }

    // The visitor's own IP for Stripe Tax: Cloudflare's header (dev and prod sit behind it), else the proxied IP.
    private static function buyerIp(Request $request): string
    {
        return (string) ($request->header('CF-Connecting-IP') ?: $request->ip());
    }

    /** @return array{monthly: int, yearly: int} */
    private function amounts(string $kind): array
    {
        $a = config("familywell.pricing.{$kind}");

        return ['monthly' => (int) $a['monthly'], 'yearly' => (int) $a['yearly']];
    }

    /**
     * Pay: the browser has collected the payment details (elements.submit()); create the incomplete subscription
     * and hand back the secret it confirms with. A plan switch after an abandoned attempt cancels that first one,
     * so a family never piles up incomplete subscriptions (Stripe would expire them after a day anyway).
     */
    public function subscribe(Request $request): JsonResponse
    {
        abort_unless(Billing::enabled() && ($family = $this->payingFamily($request)), 403);
        $this->authorize('manageBilling', $family);
        abort_if(Billing::isPaid($family), 409, 'Already subscribed.');
        $data = $request->validate(['plan' => ['required', 'in:monthly,yearly'], 'tier' => ['sometimes', 'in:basic,pro']]);

        if ($stale = $request->session()->pull('onboarding.pending_subscription')) {
            Billing::cancelIncomplete($stale);
        }
        $promo = $request->session()->get('onboarding.promo');
        $started = Billing::startSubscription($family, $request->user()->email, $data['plan'], $data['tier'] ?? 'basic', self::buyerIp($request), $promo['id'] ?? null);
        $request->session()->put('onboarding.pending_subscription', $started['subscription']);
        Analytics::queue('checkout_started', ['plan' => $data['plan'], 'tier' => $data['tier'] ?? 'basic']);

        return response()->json($started);
    }

    // Paid: sync the subscription now (the webhook stays the source of truth), then the win and on: into the "home is
    // ready" recap when this is the onboarding, straight into the app for a family paying again after a lapse. Also
    // Stripe's return_url when a card needs a 3-D Secure redirect.
    public function paid(Request $request): RedirectResponse|Response
    {
        if (! Billing::enabled() || ! $family = $this->payingFamily($request)) {
            return $this->leave($request);
        }
        $subscription = (string) $request->query('subscription', $request->session()->get('onboarding.pending_subscription', ''));
        if ($subscription !== '') {
            Billing::syncSubscription($family, $subscription);
        }
        if (! Billing::isPaid($family)) {
            return to_route('onboarding.plan', ['failed' => 1]);
        }
        $request->session()->forget(['onboarding.pending_subscription', 'onboarding.promo']);
        Analytics::queue('checkout_completed');
        $user = $request->user();
        $onboarding = $user->onboarding_step === 'plan';
        $user->forceFill(['onboarding_step' => $onboarding ? 'ready' : null])->save();

        // The page celebrates for a beat, then moves on.
        return Inertia::render('onboarding/plan', ['family' => $family->only(['name']), 'invited' => [], 'pricing' => Billing::pricing(), 'standard' => null, 'tiers' => null, 'stripeKey' => null, 'tax' => null, 'promo' => null, 'email' => '', 'failed' => false, 'paid' => true, 'next' => route($onboarding ? 'onboarding.ready' : 'dashboard'), 'selfHostingUrl' => null]);
    }

    /**
     * The family that is paying here: the one this person is onboarding, or any unpaid family of theirs they may
     * bill (a locked hard-paywall family sent back here, or Settings > Billing, which pays through this same
     * checkout since the settings redesign instead of Stripe's hosted Checkout). Paid / comped families never
     * get here: isPaid() covers lifetime, the demo and self-hosted, and subscribe() refuses them again.
     */
    private function payingFamily(Request $request): ?Family
    {
        if ($family = $this->onboardingFamily($request)) {
            return $family;
        }
        $family = Family::find(CurrentFamily::id());

        return $family && ! Billing::isPaid($family) && Gate::forUser($request->user())->allows('manageBilling', $family) ? $family : null;
    }

    /**
     * The modules this person pinned (in the order they chose), or every module on while they haven't chosen: what
     * the notification examples and the recap talk about.
     *
     * @return list<string>
     */
    private function pinned(User $user, Family $family): array
    {
        $on = array_intersect(self::PICKABLE, app(ModuleRegistry::class)->enabledIds($family->id));
        $pinned = array_values(array_intersect($user->pinned_modules ?? [], $on));

        return $pinned ?: array_values($on);
    }

    /** First names from the pending invites ("marco.rivera@..." -> "Marco"), for the examples and the recap. */
    private function invitedNames(Family $family): array
    {
        return $family->invitations()->whereNotNull('email')->orderBy('id')->pluck('email')
            ->map(fn ($e) => ucfirst(strtolower((string) preg_split('/[._+\-]/', explode('@', $e)[0])[0])))
            ->filter()->values()->all();
    }

    /**
     * The steps after the family exists, each pointing at the next (null = done, into the app). A step's GET
     * route is `onboarding.<step>` (the tour runs on the dashboard instead); `users.onboarding_step` remembers
     * where someone is, so RequireFamily can bring them back to it.
     */
    private const FLOW = ['invite' => 'modules', 'modules' => 'install', 'install' => 'notifications'];

    private function next(string $step): ?string
    {
        // Right after the notifications comes the plan, only where billing is on (hosted); self-hosted / dev go
        // straight to the recap. The tour is the last stop, then the app.
        return match ($step) {
            'notifications' => Billing::enabled() ? 'plan' : 'ready',
            'tour' => null,
            default => self::FLOW[$step],
        };
    }

    // Not (or no longer) in an onboarding they can do, e.g. they switched to a family they don't run: stop
    // remembering a step, or RequireFamily would send them straight back here in a loop.
    private function leave(Request $request): RedirectResponse
    {
        if (! $request->boolean('preview')) {
            $request->user()->forceFill(['onboarding_step' => null])->save();
        }

        return to_route('dashboard');
    }

    private function advance(User $user, ?string $step): RedirectResponse
    {
        $user->forceFill(['onboarding_step' => $step])->save();

        return $step ? to_route("onboarding.{$step}") : to_route('dashboard');
    }

    /**
     * The family whose onboarding this person is in the middle of: the active one, when they're mid-onboarding
     * and an admin of it (an invited member never set it up, so never gets these steps). `?preview=1` on a GET
     * shows the steps for the active family without changing anything.
     */
    /**
     * POST from the browser's "Install the app" nudge: the install step, then the alerts, outside the onboarding
     * (anyone in a family, not only an admin). Remembered on the account (users.setup_step) so the new Home Screen
     * app, which on an iPhone doesn't share Safari's storage, picks it up (the app layout sends an installed app
     * with a setup under way to its step). Someone still onboarding just goes back to their onboarding step.
     */
    public function startSetup(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_if($user->isDemo(), 403); // shared account: one visitor's setup would follow every other one
        if ($user->onboarding_step !== null) {
            return to_route("onboarding.{$user->onboarding_step}");
        }
        if ($user->setup_step === null) {
            $user->forceFill(['setup_step' => 'install'])->save();
        }

        return to_route("onboarding.{$user->setup_step}");
    }

    // Not onboarding, but the nudge's setup is under way (startSetup): the install / alerts steps serve it.
    private function setupMode(Request $request): bool
    {
        $user = $request->user();

        return $user->onboarding_step === null && in_array($user->setup_step, ['install', 'notifications'], true);
    }

    private function onboardingFamily(Request $request): ?Family
    {
        $user = $request->user();
        if ($user->onboarding_step === null && ! ($request->isMethod('GET') && $request->boolean('preview'))) {
            return null;
        }
        $family = Family::find(CurrentFamily::id());

        return $family && Gate::forUser($user)->allows('manageMembers', $family) ? $family : null;
    }
}
