<?php

namespace Tests\Unit\Rules;

use App\Rules\FullName;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FullNameTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function fullNames(): array
    {
        return [
            'arabic, three parts' => ['أحمد محمد علي'],
            'english, three parts' => ['Ahmed Mohamed Ali'],
            'four parts' => ['سارة أحمد محمد حسن'],
            'extra spaces' => ['  أحمد   محمد  علي '],
            'compound name' => ['محمد عبد الله'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function shortNames(): array
    {
        return [
            'one part' => ['أحمد'],
            'two parts' => ['سارة أحمد'],
            'single letters' => ['أحمد م ع'],
        ];
    }

    #[DataProvider('fullNames')]
    public function test_a_name_in_three_parts_passes(string $name): void
    {
        $this->assertTrue($this->passes($name));
    }

    #[DataProvider('shortNames')]
    public function test_a_shorter_name_is_refused(string $name): void
    {
        $this->assertFalse($this->passes($name));
    }

    public function test_the_message_shows_an_example(): void
    {
        app()->setLocale('ar');

        $errors = Validator::make(['name' => 'سارة أحمد'], ['name' => [new FullName]])->errors();

        $this->assertSame('اكتب الاسم ثلاثيًا، مثل: أحمد محمد علي.', $errors->first('name'));
    }

    private function passes(string $name): bool
    {
        return Validator::make(['name' => $name], ['name' => [new FullName]])->passes();
    }
}
