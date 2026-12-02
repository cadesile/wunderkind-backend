<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\LatinScript;
use PHPUnit\Framework\TestCase;

class LatinScriptTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function cases(): iterable
    {
        yield 'plain'           => ['Nanjing Shanggang', true];
        yield 'diacritics'      => ['Łukasz Güneş São Bréscia', true];
        yield 'template'        => ['Estadio %s', true];
        yield 'punctuation'     => ["Al-Ahly 1907 (O'Brien)", true];
        yield 'chinese'         => ['南京 上港', false];
        yield 'arabic'          => ['الأهلي', false];
        yield 'cyrillic'        => ['Москва', false];
        yield 'mixed'           => ['%s体育场', false];
        yield 'arabic digit'    => ['Club ٣', false];
    }

    /** @dataProvider cases */
    public function testIsLatin(string $text, bool $expected): void
    {
        self::assertSame($expected, LatinScript::isLatin($text));
    }
}
