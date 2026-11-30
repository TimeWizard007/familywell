<?php

namespace App\Http\Controllers;

use App\Mail\FamilyInvitationMail;
use App\Models\Family;
use App\Models\FamilyInvitation;
use App\Models\User;
use App\Support\Analytics;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class FamilyInviteController extends Controller
{
    // Admin invites someone by email; we email them an accept link.
    public function store(Request $request): RedirectResponse
    {
        $family = Family::findOrFail(CurrentFamily::id());
        $this->authorize('manageMembers', $family);

        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', 'in:'.implode(',', Family::ROLES)],
        ]);

        if ($family->members()->where('email', $data['email'])->exists()) {
            throw ValidationException::withMessages(['email' => 'That person is already in the family.']);
        }

        self::send($family, $data['email'], $data['role'], $request->user());

        return back();
    }

    // Create (or refresh) the invite and email it. Shared with the onboarding's "Who shares your home?" step.
    public static function send(Family $family, string $email, string $role, User $inviter): void
    {
        // One pending invite per email per family: reuse the row (and its token) if it already exists.
        $invite = $family->invitations()->updateOrCreate(
            ['email' => $email],
            ['role' => $role, 'invited_by' => $inviter->id, 'expires_at' => now()->addDays(7)],
        );

        Mail::to($invite->email)->send(new FamilyInvitationMail($invite));
        Analytics::track($inviter, 'member_invited', [], '/family');
    }

    /**
     * The family's shareable join link (an invitation with no email): one per family, renewed for 7 more days
     * whenever it's shown, so a link copied today keeps working for a week. Joining doesn't use it up.
     */
    public static function link(Family $family, User $by): string
    {
        $invite = $family->invitations()->whereNull('email')->first()
            ?? $family->invitations()->create(['email' => null, 'role' => 'member', 'invited_by' => $by->id]);
        $invite->update(['expires_at' => now()->addDays(7)]);

        return route('invite.show', $invite->token);
    }

    public function destroy(Request $request, int $invitation): RedirectResponse
    {
        $family = Family::findOrFail(CurrentFamily::id());
        $this->authorize('manageMembers', $family);
        // Scope to the current family so an admin can't revoke another family's invite.
        $family->invitations()->findOrFail($invitation)->delete();

        return back();
    }

    // GET /invite/{token} — the accept screen. Guests are sent to login first.
    public function show(Request $request, string $token): RedirectResponse|Response
    {
        $invite = FamilyInvitation::with(['family', 'inviter'])->where('token', $token)->first();

        if (! $invite || $invite->isExpired()) {
            return redirect()->route('login')->with('status', 'That invitation link is invalid or has expired.');
        }

        if (! $request->user()) {
            // Remember the invite so sign-in can complete it. /register only redirects here.
            $request->session()->put('invite_token', $token);

            return redirect()->route('login');
        }

        if ($invite->family->members()->where('users.id', $request->user()->id)->exists()) {
            return redirect()->route('dashboard');
        }
        $blocked = self::blockedFor($invite, $request->user());

        return Inertia::render('family/invite', [
            'invite' => [
                'token' => $invite->token,
                'family' => ['name' => $invite->family->name, 'emoji' => $invite->family->emoji, 'symbol' => $invite->family->symbol, 'color' => $invite->family->color],
                'inviter' => $invite->inviter->name,
                'memberCount' => $invite->family->members()->count(),
            ],
            // Why this account can't accept (the page offers "Sign out and continue" instead): null when it can.
            'blocked' => $blocked,
            'invitedEmail' => $blocked === 'other_email' ? $invite->email : null,
        ]);
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $invite = FamilyInvitation::where('token', $token)->first();

        if (! $invite || $invite->isExpired()) {
            return redirect()->route('dashboard')->with('status', 'That invitation is no longer valid.');
        }
        if (self::blockedFor($invite, $request->user())) {
            return redirect()->route('invite.show', $token);
        }

        self::join($request, $invite);

        return redirect()->route('dashboard');
    }

    /**
     * Whether $user may accept this invite, or why not. 2026-11-06 incident: an emailed invite (admin role) was opened
     * in a browser still signed in as the public demo account, and accepting joined THE DEMO ACCOUNT to a real family,
     * so every /demo visitor could open that family. So:
     *  - 'demo': the shared demo account never joins another family (any invite, the family link included).
     *  - 'other_email': an emailed invite is for that address only; whoever else is signed in signs out first.
     *    The family link (no email) is meant to be passed around, so anyone (but the demo) may use it.
     */
    public static function blockedFor(FamilyInvitation $invite, User $user): ?string
    {
        return match (true) {
            $user->isDemo() => 'demo',
            ! self::emailMayUse($invite, $user->email) => 'other_email',
            default => null,
        };
    }

    /**
     * An invitation that may create an account for this verified address, or null.
     * The token must be the 48-character bearer from the invite link, the row must still exist
     * (an emailed invite is deleted once accepted) and must not be expired. An emailed invite
     * matches this address; a family link (no email) is reusable by anyone until it expires.
     */
    public static function openForEmail(?string $token, string $email): ?FamilyInvitation
    {
        if (! is_string($token) || strlen($token) !== 48) {
            return null;
        }

        $invite = FamilyInvitation::where('token', $token)->first();
        if (! $invite || $invite->isExpired() || ! self::emailMayUse($invite, $email)) {
            return null;
        }

        return $invite;
    }

    /** An emailed invite is for that address only. A family link (no email) is for anyone. */
    public static function emailMayUse(FamilyInvitation $invite, string $email): bool
    {
        return $invite->email === null || mb_strtolower($invite->email) === mb_strtolower($email);
    }

    // "Sign out and continue": the invite page for the wrong account. Signs out, keeps the invite, and goes on as a
    // guest (who is sent to sign up / in, then lands back on the invite).
    public function switchAccount(Request $request, string $token): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('invite.show', $token);
    }

    // Shared by accept() and post-registration: attach the user, consume the invite, make it active.
    public static function join(Request $request, FamilyInvitation $invite): void
    {
        $invite->family->members()->syncWithoutDetaching([
            $request->user()->id => ['role' => $invite->role],
        ]);
        $request->session()->put('active_family_id', $invite->family_id);
        $request->session()->forget('invite_token');
        // An emailed invite is for one person; the family link (no email) stays for the next one.
        if ($invite->email !== null) {
            $invite->delete();
        }
        Analytics::track($request->user(), 'invite_accepted', [], '/invite');
    }
}
