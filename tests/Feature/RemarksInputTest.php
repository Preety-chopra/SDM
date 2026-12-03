<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class RemarksInputTest extends TestCase
{
    public function test_remarks_show_the_limit_and_remaining_characters_for_existing_text(): void
    {
        $html = Blade::render('<x-remarks-input id="remarks" name="remarks" value="Saved remarks" required aria-describedby="remarks-error" />');

        $this->assertStringContainsString('Maximum 5,000 characters.', $html);
        $this->assertStringContainsString('4,987 characters left', $html);
        $this->assertStringContainsString('maxlength="5000"', $html);
        $this->assertStringContainsString('aria-describedby="remarks-error remarks-count"', $html);
        $this->assertStringContainsString('id="remarks-count"', $html);
        $this->assertStringContainsString('name="remarks"', $html);
        $this->assertStringContainsString('required', $html);
    }

    public function test_remarks_preserve_escaped_text_and_parent_alpine_bindings(): void
    {
        $value = '<script>alert("x")</script>';

        $html = Blade::render('<x-remarks-input name="remarks" :value="$value" ::disabled="!selected" x-ref="cancellationRemarks" />', compact('value'));

        $this->assertStringContainsString(e($value), $html);
        $this->assertStringNotContainsString($value, $html);
        $this->assertStringContainsString(':disabled="!selected"', $html);
        $this->assertStringContainsString('x-ref="cancellationRemarks"', $html);
    }

    public function test_single_line_remarks_show_the_same_limit_and_counter(): void
    {
        $html = Blade::render('<x-remarks-input as="input" name="remarks" value="Recheck" />');

        $this->assertStringContainsString('<input ', $html);
        $this->assertStringContainsString('value="Recheck"', $html);
        $this->assertStringContainsString('maxlength="5000"', $html);
        $this->assertStringContainsString('4,993 characters left', $html);
    }

    public function test_initial_count_matches_browser_counting_for_unicode_and_line_breaks(): void
    {
        $value = "🙂\r\nHello";

        $html = Blade::render('<x-remarks-input name="remarks" :value="$value" />', compact('value'));

        $this->assertStringContainsString('4,992 characters left', $html);
    }
}
