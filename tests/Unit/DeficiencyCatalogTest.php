<?php

namespace Tests\Unit;

use App\Enums\DeficiencyType;
use App\Enums\SdmType;
use App\Support\DeficiencyCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class DeficiencyCatalogTest extends TestCase
{
    #[TestWith([SdmType::Cfs])]
    #[TestWith([SdmType::Ticketing])]
    #[TestWith([null])]
    public function test_filter_labels_omit_clause_numbers(?SdmType $type): void
    {
        $labels = array_column(DeficiencyCatalog::filterOptions($type), 'label', 'value');

        $this->assertSame('Breach of instructions', $labels[DeficiencyType::BreachOfInstructions->value]);
        $this->assertSame('Late reporting', $labels[DeficiencyType::LateReporting->value]);
        $this->assertSame('Other Discrepancy', $labels[DeficiencyType::Other->value]);
    }

    #[DataProvider('sdmTypes')]
    public function test_every_catalogued_deficiency_maps_to_its_type_specific_penalty_clause(SdmType $sdmType): void
    {
        foreach (DeficiencyCatalog::for($sdmType) as $option) {
            $deficiency = DeficiencyType::from($option['value']);

            $this->assertSame(
                $option['serial_number'],
                DeficiencyCatalog::serialNumberFor($sdmType, $deficiency),
            );
        }
    }

    public static function sdmTypes(): array
    {
        return array_map(
            fn (SdmType $sdmType): array => [$sdmType],
            SdmType::cases(),
        );
    }
}
