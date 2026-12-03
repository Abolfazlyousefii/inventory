<?php

namespace Tests\Unit;

use App\Support\StocktakeCountInput;
use PHPUnit\Framework\TestCase;

class StocktakeCountInputTest extends TestCase
{
    public function test_normalizes_only_valid_integer_notation(): void
    {
        $this->assertSame([1 => '8', 2 => '0', 3 => '12', 4 => '2147483648'], StocktakeCountInput::quantities([1 => '۰۰۸', 2 => '00', 3 => ' ٠١٢ ', 4 => '02147483648']));
    }

    public function test_preserves_blanks_nulls_and_invalid_values_for_validation(): void
    {
        $values = [1 => null, 2 => '', 3 => '2.5', 4 => '-2', 5 => '1e2', 6 => '1,000', 7 => true, 8 => ['5'], 9 => 5];
        $this->assertSame($values, StocktakeCountInput::quantities($values));
        $this->assertSame('bad', StocktakeCountInput::quantities('bad'));
    }
}
