<?php

namespace Tests\Feature\Vendor;

use App\Services\Vendor\PrintfulService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PrintfulPrintfileTemplateTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_placements_the_design_editor_can_save_are_offered(): void
    {
        config(['services.printful.api_key' => 'test-key']);
        Http::fake(['api.printful.com/mockup-generator/printfiles/*' => Http::response(['code' => 200, 'result' => [
            'available_placements' => ['front' => 'Front print', 'back' => 'Back print', 'sleeve_left' => 'Left sleeve'],
            'printfiles' => [
                ['printfile_id' => 1, 'width' => 2325, 'height' => 2940, 'dpi' => 150],
                ['printfile_id' => 2, 'width' => 563, 'height' => 563, 'dpi' => 150],
            ],
            'variant_printfiles' => [['variant_id' => 4012, 'placements' => ['front' => 1, 'back' => 1, 'sleeve_left' => 2]]],
        ]])]);

        $placements = app(PrintfulService::class)->getPrintfileTemplate('71');

        $this->assertSame(['front', 'back'], array_keys($placements));
    }
}
