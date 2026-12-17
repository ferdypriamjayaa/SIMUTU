<?php

namespace Tests\Feature;

use App\Models\Indicator;
use App\Models\IndicatorField;
use App\Models\IndicatorFormVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * database/migrations/2026_12_17_000000_add_lantai_2_gedung_c_room_option.php
 */
class RoomOptionMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function indicator(string $code, string $name, array $rooms, string $status = IndicatorFormVersion::STATUS_PUBLISHED): Indicator
    {
        $categoryId = DB::table('indicator_categories')->where('code', $code)->value('id')
            ?? DB::table('indicator_categories')->insertGetId(['code' => $code, 'slug' => strtolower($code), 'name' => $code, 'created_at' => now(), 'updated_at' => now()]);
        $indicator = Indicator::create(['indicator_category_id' => $categoryId, 'name' => $name, 'is_active' => true]);
        $version = IndicatorFormVersion::create(['indicator_id' => $indicator->id, 'version' => 1, 'status' => $status]);
        $field = IndicatorField::create(['indicator_form_version_id' => $version->id, 'key' => 'ruangan', 'label' => 'Ruangan', 'type' => 'select', 'is_required' => true, 'is_active' => true, 'sort_order' => 0]);
        foreach ($rooms as $i => $room) {
            $field->options()->create(['value' => strtolower(str_replace(' ', '_', $room)), 'label' => $room, 'sort_order' => $i]);
        }

        return $indicator;
    }

    private function rooms(Indicator $indicator): array
    {
        return $indicator->publishedFormVersion()->first()->fields()->firstWhere('key', 'ruangan')->options()->orderBy('sort_order')->pluck('label', 'value')->all();
    }

    private function migrate(): void
    {
        (require database_path('migrations/2026_12_17_000000_add_lantai_2_gedung_c_room_option.php'))->up();
    }

    public function test_imp_rs_room_lists_gain_lantai_2_gedung_c_after_the_gedung_b_rooms(): void
    {
        User::factory()->admin()->create();
        $ssc = $this->indicator('IMP_RS', 'SSC', ['Lantai 2 Gedung A', 'Lantai 2 Gedung B', 'Lantai 4 Gedung B', 'Ruang OK']);
        $inm = $this->indicator('INM', 'INM', ['Lantai 2 Gedung B']);
        $draft = $this->indicator('IMP_RS', 'Draf', ['Lantai 2 Gedung B'], IndicatorFormVersion::STATUS_DRAFT);
        IndicatorFormVersion::create(['indicator_id' => $draft->id, 'version' => 2, 'status' => IndicatorFormVersion::STATUS_PUBLISHED]);

        $this->migrate();

        $this->assertSame(2, $ssc->publishedFormVersion()->first()->version);
        $this->assertSame([
            'lantai_2_gedung_a' => 'Lantai 2 Gedung A', 'lantai_2_gedung_b' => 'Lantai 2 Gedung B', 'lantai_4_gedung_b' => 'Lantai 4 Gedung B',
            'lantai_2_gedung_c' => 'Lantai 2 Gedung C', 'ruang_ok' => 'Ruang OK',
        ], $this->rooms($ssc));
        // Version 1 keeps its own list.
        $this->assertSame(4, $ssc->formVersions()->where('version', 1)->first()->fields()->first()->options()->count());

        // INM forms and indicators with an open draft are left alone.
        $this->assertSame(['lantai_2_gedung_b' => 'Lantai 2 Gedung B'], $this->rooms($inm));
        $this->assertSame(2, $draft->formVersions()->count());

        // Running it again changes nothing.
        $this->migrate();
        $this->assertSame(2, $ssc->formVersions()->count());
    }
}
