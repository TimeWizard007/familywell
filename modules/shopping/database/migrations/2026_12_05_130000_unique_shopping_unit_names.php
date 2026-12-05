<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Shopping\Quantity;

// One normalized custom-unit name per family. An empty shopping_units table (a fresh install, or an
// upgrade from invite.5) gets a NOT NULL unique column and does not read shopping_items. A database
// that already stored the same label under two slugs keeps every row: later rows keep their slug and
// gain a distinct name that stays within 40 characters. Structured quantity text is rewritten to that
// name. If the text would pass 60 characters, the migration stops instead of leaving the old text.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('shopping_units')) {
            return;
        }

        if (DB::table('shopping_units')->count() === 0) {
            Schema::table('shopping_units', function (Blueprint $table) {
                $table->string('name_key');
                $table->unique(['family_id', 'name_key']);
            });

            return;
        }

        Schema::table('shopping_units', function (Blueprint $table) {
            $table->string('name_key')->nullable();
        });

        $seen = [];
        foreach (DB::table('shopping_units')->orderBy('id')->get() as $row) {
            $original = (string) $row->name;
            $name = Quantity::displayName($original);
            if ($name === '') {
                $name = 'unit';
            }
            $key = Quantity::nameKey($name);
            $bucket = $row->family_id.'|'.$key;
            if (isset($seen[$bucket])) {
                $name = $this->distinctName((string) $row->family_id, $original, (string) $row->slug, $seen);
                $key = Quantity::nameKey($name);
                $bucket = $row->family_id.'|'.$key;
            }
            if (mb_strlen($name) > 40) {
                throw new RuntimeException('A shopping unit name is longer than 40 characters after normalization.');
            }
            $seen[$bucket] = true;

            DB::table('shopping_units')->where('id', $row->id)->update([
                'name' => $name,
                'name_key' => $key,
            ]);

            if ($name === $original) {
                continue;
            }
            foreach (DB::table('shopping_items')->where('family_id', $row->family_id)->where('quantity_mode', 'structured')->where('quantity_unit', $row->slug)->get() as $item) {
                if ($item->quantity_amount === null) {
                    continue;
                }
                $quantity = Quantity::compose((string) $item->quantity_amount, $name);
                if (mb_strlen($quantity) > 60) {
                    throw new RuntimeException('Rewriting a structured quantity would pass 60 characters.');
                }
                DB::table('shopping_items')->where('id', $item->id)->update(['quantity' => $quantity]);
            }
        }

        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE shopping_units ALTER COLUMN name_key SET NOT NULL');
        } elseif ($driver === 'mysql') {
            DB::statement('ALTER TABLE shopping_units MODIFY name_key VARCHAR(255) NOT NULL');
        }

        Schema::table('shopping_units', function (Blueprint $table) {
            $table->unique(['family_id', 'name_key']);
        });
    }

    /**
     * A later duplicate keeps its slug. The display name is shortened only far enough to fit
     * " (slug)" inside 40 characters, so the row is not deleted and the text is not cut past the limit.
     *
     * @param  array<string, true>  $seen
     */
    private function distinctName(string $familyId, string $original, string $slug, array $seen): string
    {
        $base = Quantity::displayName($original);
        if ($base === '') {
            $base = 'unit';
        }
        for ($n = 1; $n <= 1000; $n++) {
            $mark = $n === 1 ? $slug : $slug.'-'.$n;
            $suffix = ' ('.$mark.')';
            if (mb_strlen($suffix) > 39) {
                $suffix = ' ('.$n.')';
            }
            $head = rtrim(mb_substr($base, 0, 40 - mb_strlen($suffix)));
            if ($head === '') {
                $head = 'unit';
            }
            $name = Quantity::displayName($head.$suffix);
            if (mb_strlen($name) > 40) {
                $name = rtrim(mb_substr($name, 0, 40));
            }
            $bucket = $familyId.'|'.Quantity::nameKey($name);
            if ($name !== '' && ! isset($seen[$bucket])) {
                return $name;
            }
        }

        throw new RuntimeException('Could not give a duplicate unit a unique name within 40 characters.');
    }

    public function down(): void
    {
        if (! Schema::hasColumn('shopping_units', 'name_key')) {
            return;
        }

        Schema::table('shopping_units', function (Blueprint $table) {
            $table->dropUnique(['family_id', 'name_key']);
            $table->dropColumn('name_key');
        });
    }
};
