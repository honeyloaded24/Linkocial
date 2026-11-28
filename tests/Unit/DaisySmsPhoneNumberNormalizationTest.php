<?php

namespace Tests\Unit;

use App\Http\Controllers\VirtualNumberController;
use ReflectionMethod;
use Tests\TestCase;

class DaisySmsPhoneNumberNormalizationTest extends TestCase
{
    protected function normalize(string $phone, string $countryCode): string
    {
        $controller = app(VirtualNumberController::class);
        $method = new ReflectionMethod(VirtualNumberController::class, 'normalizeDaisyPhoneNumber');
        $method->setAccessible(true);

        return $method->invoke($controller, $phone, $countryCode);
    }

    public function test_it_does_not_duplicate_a_country_prefix_already_returned_by_daisy(): void
    {
        $this->assertSame('+17579996569', $this->normalize('117579996569', '1'));
        $this->assertSame('+17579996569', $this->normalize('17579996569', '1'));
        $this->assertSame('+17579996569', $this->normalize('+17579996569', '1'));
    }

    public function test_it_adds_the_country_prefix_to_a_national_number(): void
    {
        $this->assertSame('+17579996569', $this->normalize('7579996569', '1'));
    }

    public function test_it_returns_an_empty_value_for_an_empty_provider_number(): void
    {
        $this->assertSame('', $this->normalize('', '1'));
    }
}
