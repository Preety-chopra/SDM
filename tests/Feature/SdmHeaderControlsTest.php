<?php

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class SdmHeaderControlsTest extends TestCase
{
    #[TestWith(['<x-sdm-serial-search form="sdm-filter-form" />'])]
    #[TestWith(['<x-sdm-popup-search model="serial" load="loadMemos()" />'])]
    public function test_header_search_inputs_have_readable_text_and_background_colors(string $component): void
    {
        View::share('errors', new ViewErrorBag);
        $html = Blade::render($component);
        $xpath = $this->xpath($html);
        $input = $xpath->query('//input[@type="search"]')->item(0);

        $this->assertNotNull($input);
        $classes = explode(' ', $input->getAttribute('class'));
        $this->assertContains('text-gray-900', $classes);
        $this->assertContains('bg-white', $classes);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_column_filters_open_in_a_popover_without_expanding_the_table_header(bool $active): void
    {
        $html = Blade::render(
            '<x-column-filter-dropdown label="Line" :active="$active"><select form="sdm-filter-form" name="line_code"><option value="YL">YL</option></select></x-column-filter-dropdown>',
            ['active' => $active],
        );
        $xpath = $this->xpath($html);
        $summary = $xpath->query('//button[@popovertarget]')->item(0);
        $panel = $xpath->query('//div[@role="dialog" and @popover="auto"]')->item(0);
        $arrow = $xpath->query('//button/svg')->item(0);

        $this->assertNotNull($summary);
        $this->assertNotNull($panel);
        $this->assertNotNull($arrow);
        $this->assertSame('button', $summary->getAttribute('type'));
        $this->assertSame($panel->getAttribute('id'), $summary->getAttribute('popovertarget'));
        $this->assertSame('dialog', $summary->getAttribute('aria-haspopup'));
        $this->assertContains('text-white', explode(' ', $summary->getAttribute('class')));
        $this->assertContains('text-gray-900', explode(' ', $panel->getAttribute('class')));
        $this->assertSame('sdm-filter-form', $xpath->query('//div[@popover]//select')->item(0)->getAttribute('form'));
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML($html);

        return new DOMXPath($document);
    }
}
