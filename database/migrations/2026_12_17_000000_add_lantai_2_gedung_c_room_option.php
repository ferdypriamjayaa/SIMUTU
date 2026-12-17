<?php

use App\Models\Indicator;
use App\Models\User;
use App\Support\FormBuilder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Data change requested on 2026-12-17: the IMP RS room lists gain
 * "Lantai 2 Gedung C", right after the last Gedung B room, on a new
 * published form version (older answers keep their own version).
 *
 * Only forms that offer "Lantai 2 Gedung B" and not yet Gedung C, and
 * whose indicator has no open draft (an admin's work is never touched).
 * Running it again changes nothing.
 */
return new class extends Migration
{
    private const MODEL = 'Lantai 2 Gedung B';

    private const NEW = 'Lantai 2 Gedung C';

    public function up(): void
    {
        $is = fn (string $label) => fn ($option) => strcasecmp(trim($option->label), $label) === 0;

        $indicators = Indicator::query()
            ->whereHas('category', fn ($q) => $q->where('code', 'IMP_RS'))
            ->whereDoesntHave('draftFormVersion')
            ->with('publishedFormVersion.fields.options')
            ->get();

        foreach ($indicators as $indicator) {
            $keys = ($indicator->publishedFormVersion?->fields ?? collect())
                ->filter(fn ($field) => $field->options->contains($is(self::MODEL)) && ! $field->options->contains($is(self::NEW)))
                ->pluck('key');

            if ($keys->isEmpty()) {
                continue;
            }

            $admin = User::where('role', User::ROLE_ADMIN)->orderBy('id')->firstOrFail();

            DB::transaction(function () use ($indicator, $admin, $keys, $is) {
                $draft = FormBuilder::draft($indicator, $admin);

                foreach ($draft->fields()->whereIn('key', $keys)->get() as $field) {
                    $options = $field->options()->orderBy('sort_order')->get();
                    $after = $options->filter(fn ($o) => preg_match('/gedung\s*b\s*$/i', trim($o->label)))->last()
                        ?? $options->first($is(self::MODEL));

                    $field->options()->where('sort_order', '>', $after->sort_order)->increment('sort_order');
                    $field->options()->create(['value' => 'lantai_2_gedung_c', 'label' => self::NEW, 'sort_order' => $after->sort_order + 1]);
                }

                FormBuilder::publish($draft, $admin);
            });
        }
    }

    public function down(): void
    {
        // Published form versions are history: nothing is removed.
    }
};
