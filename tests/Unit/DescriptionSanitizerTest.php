<?php

namespace Tests\Unit;

use App\Services\Html\DescriptionSanitizer;
use PHPUnit\Framework\TestCase;

class DescriptionSanitizerTest extends TestCase
{
    public function test_it_keeps_basic_formatting_tags(): void
    {
        $html = '<p>Hello <strong>world</strong></p><ul><li>One</li><li>Two</li></ul>';

        $this->assertSame($html, DescriptionSanitizer::sanitize($html));
    }

    public function test_it_strips_scripts_and_event_attributes(): void
    {
        $html = '<p onclick="alert(1)">Hi <script>alert(1)</script><img src=x onerror=alert(1)> there</p>';

        $this->assertSame('<p>Hi  there</p>', DescriptionSanitizer::sanitize($html));
    }

    public function test_it_unwraps_disallowed_tags_but_keeps_their_text(): void
    {
        $html = '<div><span>Keep this text</span></div>';

        $this->assertSame('Keep this text', DescriptionSanitizer::sanitize($html));
    }

    public function test_it_returns_null_for_blank_input(): void
    {
        $this->assertNull(DescriptionSanitizer::sanitize(null));
        $this->assertNull(DescriptionSanitizer::sanitize(''));
        $this->assertNull(DescriptionSanitizer::sanitize('   '));
    }

    public function test_it_returns_null_when_everything_is_stripped(): void
    {
        $this->assertNull(DescriptionSanitizer::sanitize('<script>alert(1)</script>'));
    }

    public function test_plain_text_passes_through_unchanged(): void
    {
        $text = "Product information:\nColor: white, pink, blue, green";

        $this->assertSame($text, DescriptionSanitizer::sanitize($text));
    }

    public function test_vendor_html_still_loses_images_tables_and_styles(): void
    {
        $html = '<p style="color: red">Hi</p><img src="https://example.com/a.jpg"><table><tr><td>Cell</td></tr></table>';

        $this->assertSame('<p>Hi</p>Cell', DescriptionSanitizer::sanitize($html));
    }

    public function test_rich_mode_keeps_images_tables_links_and_safe_styles(): void
    {
        $html = '<p style="text-align: center">Hi <a href="/products/x" target="_blank" rel="noopener">link</a></p>'
            .'<p><img class="rte-img-left rte-w-50" src="/storage/a.webp" alt="A" loading="lazy"></p>'
            .'<table class="rte-table-striped"><tbody><tr><td colspan="2"><span style="color: rgb(1, 2, 3)">Cell</span></td></tr></tbody></table>';

        $this->assertSame($html, DescriptionSanitizer::sanitizeRich($html));
    }

    public function test_rich_mode_keeps_only_the_shops_own_effect_classes(): void
    {
        $this->assertSame(
            '<h3 class="rte-banner rte-fade-up">Title</h3><p class="rte-card">One <span class="rte-bounce">x</span></p>',
            DescriptionSanitizer::sanitizeRich('<h2 class="rte-banner rte-fade-up">Title</h2><div class="modal rte-card rte-w-50">One <span class="rte-bounce fixed-top">x</span></div>'),
        );
        $this->assertSame('<p>x</p>', DescriptionSanitizer::sanitize('<p class="rte-bounce">x</p>'));
    }

    public function test_rich_mode_removes_unsafe_markup(): void
    {
        $this->assertSame('<p><a>x</a></p>', DescriptionSanitizer::sanitizeRich('<p onclick="a()"><a href="java&#9;script:alert(1)">x</a></p>'));
        $this->assertSame('<p>x</p>', DescriptionSanitizer::sanitizeRich('<p style="position: fixed; background-color: url(https://evil.test)" class="modal">x</p>'));
        $this->assertSame('<p>x</p>', DescriptionSanitizer::sanitizeRich('<p>x<img src="data:image/svg+xml,evil" onerror="a()"></p>'));
        $this->assertNull(DescriptionSanitizer::sanitizeRich('<iframe src="https://evil.test"></iframe>'));
    }

    public function test_rich_mode_turns_divs_into_paragraphs_and_page_headings_into_h3(): void
    {
        $this->assertSame('<h3>Title</h3><p>One</p><p>Two</p>', DescriptionSanitizer::sanitizeRich('<h1>Title</h1><div><div>One</div><div>Two</div></div>'));
    }

    public function test_rich_mode_drops_trailing_blank_paragraphs_only(): void
    {
        $this->assertSame('<p>One</p><p><br></p><p>Two</p>', DescriptionSanitizer::sanitizeRich('<p>One</p><p><br></p><p>Two</p><p><br></p><p style="text-align: center"><br></p>'));
    }

    public function test_plain_text_keeps_blocks_and_cells_apart(): void
    {
        $this->assertSame('Title Color Black & white bold.', DescriptionSanitizer::toPlainText('<h3>Title</h3><table><tr><td>Color</td><td>Black &amp; white</td></tr></table><p><b>bold</b>.</p>'));
    }
}
