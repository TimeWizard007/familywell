<?php

namespace App\Console\Commands;

use App\Models\Family;
use App\Models\User;
use App\Support\Auth\EmailCode;
use Illuminate\Cache\NoLock;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

/**
 * First account on an empty invite-only install. HTTP registration stays closed; the operator
 * creates one user here, signs in with an email code, and onboarding creates the family.
 */
class FamilyWellBootstrap extends Command
{
    protected $signature = 'familywell:bootstrap {email : Email address for the first account}';

    protected $description = 'Create the first user on an empty invite-only install (family comes from onboarding)';

    public function handle(): int
    {
        $email = EmailCode::normalize((string) $this->argument('email'));
        $validator = Validator::make(
            ['email' => $email],
            ['email' => ['required', 'string', 'email', 'max:255']],
        );
        if ($validator->fails()) {
            $this->error($validator->errors()->first('email'));

            return self::FAILURE;
        }

        $lock = $this->acquireLock();
        if ($lock === null) {
            return self::FAILURE;
        }

        try {
            if (User::query()->exists() || Family::query()->exists()) {
                $this->error('This installation already has a user or a family. Bootstrap refused.');

                return self::FAILURE;
            }

            // Same shape as an email-code registration: verified address, unknown password, no name yet.
            // RequireName / About you and onboarding create the family. No platform-admin flag.
            User::forceCreate([
                'email' => $email,
                'email_verified_at' => now(),
                'password' => Hash::make(Str::random(64)),
            ]);

            $this->info("First account created for {$email}.");
            $this->line('Sign in with an email code, then complete onboarding to create your family.');

            return self::SUCCESS;
        } finally {
            try {
                $lock->release();
            } catch (Throwable) {
                // Best-effort release; the lock TTL still expires.
            }
        }
    }

    /**
     * Shared atomic lock, or null after reporting why bootstrap must not continue.
     * Default production store is `database` (with `cache_locks`); `redis` also works.
     * `null` yields NoLock and is refused so two empty installs cannot race without coordination.
     */
    private function acquireLock(): ?Lock
    {
        $store = Cache::getStore();
        if (! $store instanceof LockProvider) {
            $this->error('Cache store does not support locks. Bootstrap refused.');

            return null;
        }

        try {
            $lock = Cache::lock('familywell:bootstrap', 30);
        } catch (Throwable $e) {
            $this->error('Could not create a bootstrap lock: '.$e->getMessage());

            return null;
        }

        // NullStore's NoLock always "acquires" and does not serialize across processes.
        if ($lock instanceof NoLock) {
            $this->error('Cache store cannot provide a shared lock. Bootstrap refused.');

            return null;
        }

        try {
            if (! $lock->get()) {
                $this->error('Another bootstrap is already running.');

                return null;
            }
        } catch (Throwable $e) {
            $this->error('Could not acquire the bootstrap lock: '.$e->getMessage());

            return null;
        }

        return $lock;
    }
}
