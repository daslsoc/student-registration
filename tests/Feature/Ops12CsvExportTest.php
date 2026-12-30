<?php

namespace Tests\Feature;

use App\Models\ActivityLogEntry;
use App\Models\Child;
use App\Models\ParentModel;
use App\Models\User;
use App\Services\FamilyCsvExporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * OPS-12: the CSV download hides medical columns without view_allergies,
 * neutralises spreadsheet formulas, is not cached, and is audited.
 */
class Ops12CsvExportTest extends TestCase
{
    use RefreshDatabase;

    private function download(User $user): array
    {
        $response = $this->actingAs($user)->get('/admin/export-csv');
        $response->assertOk();

        ob_start();
        $response->baseResponse->send();
        $body = ob_get_clean();

        $rows = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), array_values(array_filter(explode("\n", $body))));

        return [$response, $rows];
    }

    private function family(): Child
    {
        $parent = ParentModel::factory()->create(['parent1_phone' => '+61 412 345 678']);

        return Child::factory()->create([
            'parent_id' => $parent->id,
            'first_name' => '=HYPERLINK("http://evil.test")',
            'allergies' => 'Peanuts',
            'special_needs' => 'Asthma',
        ]);
    }

    public function test_export_only_user_gets_blank_medical_columns_in_the_same_positions(): void
    {
        $this->family();
        $user = User::factory()->withAtoms(['export_registrations'])->create();

        [, $rows] = $this->download($user);

        $this->assertSame(FamilyCsvExporter::COLUMNS, $rows[0]);
        $allergies = array_search('Allergies', FamilyCsvExporter::COLUMNS, true);
        $needs = array_search('SpecialNeeds', FamilyCsvExporter::COLUMNS, true);
        $this->assertSame('', $rows[1][$allergies]);
        $this->assertSame('', $rows[1][$needs]);
    }

    public function test_user_with_view_allergies_gets_the_medical_values(): void
    {
        $this->family();
        $user = User::factory()->withAtoms(['export_registrations', 'view_allergies'])->create();

        [, $rows] = $this->download($user);

        $this->assertSame('Peanuts', $rows[1][array_search('Allergies', FamilyCsvExporter::COLUMNS, true)]);
        $this->assertSame('Asthma', $rows[1][array_search('SpecialNeeds', FamilyCsvExporter::COLUMNS, true)]);
    }

    public function test_formula_cells_are_neutralised_but_phone_numbers_are_not(): void
    {
        $this->family();

        [, $rows] = $this->download(User::factory()->create());

        $first = array_search('ChildFirstName', FamilyCsvExporter::COLUMNS, true);
        $phone = array_search('Parent1Phone', FamilyCsvExporter::COLUMNS, true);
        $this->assertSame("'=HYPERLINK(\"http://evil.test\")", $rows[1][$first]);
        $this->assertSame('+61 412 345 678', $rows[1][$phone]);
    }

    public function test_safe_cell_rules(): void
    {
        $this->assertSame("'=1+1", FamilyCsvExporter::safeCell('=1+1'));
        $this->assertSame("'@SUM(A1)", FamilyCsvExporter::safeCell('@SUM(A1)'));
        $this->assertSame("'\tx", FamilyCsvExporter::safeCell("\tx"));
        $this->assertSame("'\rx", FamilyCsvExporter::safeCell("\rx"));
        $this->assertSame("'+cmd|' /C calc'!A0", FamilyCsvExporter::safeCell("+cmd|' /C calc'!A0"));
        $this->assertSame("'-2+3+cmd", FamilyCsvExporter::safeCell('-2+3+cmd'));
        $this->assertSame('+61 412 345 678', FamilyCsvExporter::safeCell('+61 412 345 678'));
        $this->assertSame('+61 (412) 345.678', FamilyCsvExporter::safeCell('+61 (412) 345.678'));
        $this->assertSame('-5', FamilyCsvExporter::safeCell('-5'));
        $this->assertSame('plain', FamilyCsvExporter::safeCell('plain'));
        $this->assertNull(FamilyCsvExporter::safeCell(null));
        $this->assertSame(7, FamilyCsvExporter::safeCell(7));
    }

    public function test_download_is_not_cacheable(): void
    {
        [$response] = $this->download(User::factory()->create());

        $cacheControl = $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);
    }

    public function test_download_is_recorded_in_the_audit_log_without_personal_data(): void
    {
        $this->family();
        $user = User::factory()->create();

        $this->download($user);

        $entry = ActivityLogEntry::where('action', 'export.csv')->firstOrFail();
        $this->assertSame($user->id, $entry->user_id);
        $this->assertStringNotContainsString('Peanuts', json_encode($entry->toArray()));
    }
}
