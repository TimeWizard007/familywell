<?php

namespace Modules\Shopping;

use App\Support\Tenancy\BelongsToFamily;
use App\Support\Translations;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ShoppingUnit extends Model
{
    use BelongsToFamily;

    protected $table = 'shopping_units';

    protected $fillable = ['slug', 'name', 'name_key', 'archived_at'];

    protected $casts = ['archived_at' => 'datetime'];

    /**
     * Create a custom unit, or reuse the active one with the same normalized name when $reuse is set.
     * An archived name stays reserved: it is not restored and not duplicated.
     */
    public static function place(string $raw, bool $reuse): self
    {
        [$name, $key] = self::checkedName($raw);

        $existing = static::where('name_key', $key)->first();
        if ($existing) {
            return static::existingOrFail($existing, $reuse);
        }

        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                // A nested transaction becomes a savepoint. PostgreSQL otherwise aborts
                // the surrounding transaction after a unique violation, and the winner
                // could not be reused. SQLite nested transactions are savepoints too.
                return DB::transaction(fn () => static::create([
                    'slug' => Quantity::uniqueSlug($name),
                    'name' => $name,
                    'name_key' => $key,
                ]));
            } catch (UniqueConstraintViolationException) {
                $existing = static::where('name_key', $key)->first();
                if ($existing) {
                    return static::existingOrFail($existing, $reuse);
                }
            }
        }

        throw ValidationException::withMessages([
            'name' => Translations::get('shopping.unit_exists'),
        ]);
    }

    /**
     * Change the display name. The slug is left alone. A name another unit already holds is rejected.
     * The unit row is locked first, then every structured item that uses the slug, and their quantity
     * strings are rewritten before the lock is released.
     */
    public function renameTo(string $raw): void
    {
        try {
            DB::transaction(function () use ($raw) {
                $locked = static::withoutGlobalScope('family')->whereKey($this->id)->lockForUpdate()->first();
                if (! $locked) {
                    return;
                }
                // Keep an already-stored name even when a later locale makes that label reserved
                // (e.g. a pre-Polish "Zgrzewki" custom unit after Polish multipack shipped).
                [$name, $key] = self::checkedName($raw, $locked->name_key);
                if ($key !== $locked->name_key) {
                    $other = static::withoutGlobalScope('family')
                        ->where('family_id', $locked->family_id)
                        ->where('name_key', $key)
                        ->whereKeyNot($locked->id)
                        ->first();
                    if ($other) {
                        throw ValidationException::withMessages([
                            'name' => Translations::get($other->archived_at !== null ? 'shopping.unit_archived_name' : 'shopping.unit_exists'),
                        ]);
                    }
                }

                $items = ShoppingItem::withoutGlobalScope('family')
                    ->where('family_id', $locked->family_id)
                    ->where('quantity_mode', Quantity::STRUCTURED)
                    ->where('quantity_unit', $locked->slug)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                $fits = $items->every(fn (ShoppingItem $item) => $item->quantity_amount === null
                    || mb_strlen(Quantity::compose((string) $item->quantity_amount, $name)) <= 60);
                if (! $fits) {
                    throw ValidationException::withMessages([
                        'name' => Translations::get('shopping.quantity_amount_invalid'),
                    ]);
                }

                $locked->name = $name;
                $locked->name_key = $key;
                $locked->save();
                foreach ($items as $item) {
                    if ($item->quantity_amount === null) {
                        continue;
                    }
                    $item->quantityIntent = Quantity::STRUCTURED;
                    $item->quantity = Quantity::compose((string) $item->quantity_amount, $name);
                    $item->save();
                }
                $this->setRawAttributes($locked->getAttributes());
                $this->syncOriginal();
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'name' => Translations::get('shopping.unit_exists'),
            ]);
        }
    }

    /**
     * @param  ?string  $allowReservedKey  When renaming, the unit's current name_key may stay even if a shipped label now reserves it.
     * @return array{0: string, 1: string}
     */
    private static function checkedName(string $raw, ?string $allowReservedKey = null): array
    {
        $name = Quantity::displayName($raw);
        if ($name === '' || mb_strlen($name) > 40) {
            throw ValidationException::withMessages([
                'name' => Translations::get('shopping.quantity_unit_invalid'),
            ]);
        }
        $key = Quantity::nameKey($name);
        if (Quantity::nameIsReserved($key) && $key !== $allowReservedKey) {
            throw ValidationException::withMessages([
                'name' => Translations::get('shopping.unit_reserved'),
            ]);
        }

        return [$name, $key];
    }

    private static function existingOrFail(self $existing, bool $reuse): self
    {
        if ($existing->archived_at !== null) {
            throw ValidationException::withMessages([
                'name' => Translations::get('shopping.unit_archived_name'),
            ]);
        }
        if (! $reuse) {
            throw ValidationException::withMessages([
                'name' => Translations::get('shopping.unit_exists'),
            ]);
        }

        return $existing;
    }
}
