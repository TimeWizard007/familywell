# Decisions

Each decision is in force. Rejected options are written down so the next conversation does not repeat them.

Host names, networks, filesystem paths, and deployment steps for a private install are recorded outside this repository. Decisions below keep the product rule and leave those details out.

## D1. The fork is the source of our changes

**Status:** in force.

`origin` is `https://github.com/TimeWizard007/familywell`. Commits we maintain land there, including `fe0b9ddc` (invite-only registration) and later merges.

The producer stays on `upstream` (`https://github.com/bvdr/familywell`) and is read-only. We do not push our changes to `bvdr/familywell`, and we do not keep them as an uncommitted difference on a running install.

**Rejected:** keeping the diff only in chat history. It disappears with the next person, and an image cannot be built from it.

## D2. Producer updates come through upstream

**Status:** in force.

New producer commits are taken with `git fetch upstream` and merged into the fork branch. Conflicts on the sign-in path are resolved so the invitation gate stays. Details: [UPSTREAM.md](UPSTREAM.md).

**Rejected:** copying single files by hand from the producer's GitHub. There is then no record of what we already have, and `fe0b9ddc` is easy to overwrite.

**Rejected:** rebasing a pushed branch on every sync. That requires a force push.

## D3. A running install is not where code is edited

**Status:** in force.

An install runs an image. PHP is not patched there, files are not copied into a container, and `docker exec` is not a release. A release is a new image built from git. How an install is pointed at that image is outside this repository. See [BUILD-RELEASE.md](BUILD-RELEASE.md).

**Rejected:** `docker cp` of a fix into a running container. The next container created from the image drops that fix, with nothing in git.

## D4. A new account requires an invitation

**Status:** in force in the fork code (`fe0b9ddc`). Not present in the producer image `ghcr.io/bvdr/familywell:v1.3.0`.

A new account is created only when the session has a valid, unexpired invitation token of length 48, and the address matches or the token is a share link. The check is `FamilyInviteController::openForEmail()`, called for the email code and for Google/Apple. `GET /register` redirects to `/login`.

**Rejected:** hiding the "Create account" link and stopping there. The endpoint can be called without the button.

**Rejected:** a separate form and a second password mechanism. Sign-in stays native.

**Rejected:** refusing to send a code to an unknown address. That would reveal which addresses already have an account. Refusal happens after the address is proven, and before the row is written.

## D5. Existing accounts sign in without an invitation

**Status:** in force in the fork code.

A user found by email code, by password, by a linked Google or Apple account, or by a matching verified provider address, is signed in before the invitation question arises.

**Rejected:** requiring an invitation on every sign-in. That would lock out the family that already has accounts.

## D6. An email invitation and a share link follow different rules

**Status:** in force. This is the existing `FamilyInvitation` model, not a new system.

An invitation with an address matches only that address, case-insensitively, and is deleted on accept. A share link (`email` null) allows an account at any address and remains until `expires_at`. The role on accept comes from the invitation row. The link created in the application has role `member`.

**Rejected:** treating a share link as a one-time invitation. That would break the current household link.

**Rejected:** allowing accounts only for invitations that have an address. That was rejected on purpose when the implementation was approved.

## D7. Accepting the invitation stays after account creation

**Status:** in force.

`join()` is not called when the user row is created. After "About you", the application returns to the invitation page, and accept attaches the role and the family. Roles and membership are not changed by sign-in itself.

**Rejected:** joining the family automatically inside `User::forceCreate`. That mixes registration with acceptance and makes a failure along the way harder to see.

**Known limit, left on purpose:** someone who has an account from an invitation and does not click accept can create their own family during onboarding. That is not public registration, and it also does not force them into the family that invited them.

## D8. OAuth does not get its own side door

**Status:** in force.

Google and Apple still pass the existing state, nonce, and PKCE checks. Apple's invitation token is restored from the encrypted cookie `apple_oauth`, because a cross-site POST does not carry the session. Without a valid invitation, a new address from the provider does not get an account.

**Rejected:** checking the invitation instead of state, or before the code exchange. That would weaken the existing control or change the provider's error messages.

## D9. Producer image v1.3.0 is the reference, not the target

**Status:** in force until a fork image is released.

`ghcr.io/bvdr/familywell:v1.3.0` cannot refuse public registration. The fork image has not been built or named. A tag that was suggested and not assigned: `v1.3.0-invite.1`.

**Rejected:** building and publishing an image in the same step as the documentation. The description comes first. A release needs its own approval.

## D10. This repository does not record a private install

**Status:** in force.

Host names, networks, filesystem paths, proxy configuration, volumes, backups, and deployment steps stay outside this repository. Do not add them from a server inspection, and do not fill them in from the upstream `docker-compose.yml`. That file is a self-host recipe, not a private install.

The inspection record itself is kept outside this repository.

## D11. First account on an empty install is console-only

**Status:** in force.

HTTP registration stays invite-only even when the database is empty. The first person account is created with `php artisan familywell:bootstrap {email}` when there are no users and no families. That user signs in with an email code and creates the family in native onboarding. Details: [SECURITY.md](SECURITY.md).

**Rejected:** allowing HTTP registration when `users` is empty. That would reopen public signup on every fresh install.

**Rejected:** a temporary registration URL or an env toggle for open registration.

**Rejected:** having the bootstrap command also create a family or print a password. Family creation stays in onboarding; sign-in stays email codes.

## D12. Multi-family creation and switching stay upstream's gap

**Status:** in force (accepted limitation).

Upstream allows a user to belong to more than one family (invitation accept uses `syncWithoutDetaching`) but does not offer creating a second family after the first, or switching the active family in the main web UI. This fork does not implement those features. See [SECURITY.md](SECURITY.md).
