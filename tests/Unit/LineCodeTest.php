<?php

namespace Tests\Unit;

use App\Support\LineCode;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class LineCodeTest extends TestCase
{
    #[TestWith(['1', 'L-1'])]
    #[TestWith(['2', 'L-2'])]
    #[TestWith(['10', 'L-10'])]
    #[TestWith(['6N', 'L-6N'])]
    #[TestWith(['L-1', 'L-1'])]
    #[TestWith(['AEL', 'AEL'])]
    #[TestWith(['RED2', 'RED2'])]
    #[TestWith(['', ''])]
    #[TestWith([null, null])]
    public function test_display_prefixes_only_codes_starting_with_a_digit(?string $code, ?string $expected): void
    {
        $this->assertSame($expected, LineCode::display($code));
    }
}
