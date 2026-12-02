<?php

namespace Klaxon\Laravel\Tests;

use Klaxon\Laravel\Support\Fingerprint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase as PlainTestCase;

/**
 * The local fingerprint (spec 5.5, 7.3; protocol ch. 4) is computed the same way as on the server: binding reference
 * values from application/docs/fingerprint-vectors.json (copy in tests/Fixtures).
 */
class FingerprintTest extends PlainTestCase
{
    /** @return array<string, array{string, string}> */
    public static function normalizeVectors(): array
    {
        $cases = [];
        foreach (self::vectors()['normalize'] as $index => $vector) {
            $cases['#'.$index.' '.mb_substr($vector['input'], 0, 40)] = [$vector['input'], $vector['expected']];
        }

        return $cases;
    }

    /** @return array<string, array{array<string, mixed>, string, string}> */
    public static function fingerprintVectors(): array
    {
        $cases = [];
        foreach (self::vectors()['fingerprint'] as $vector) {
            $cases[$vector['name']] = [$vector['event'], $vector['material'], $vector['fingerprint']];
        }

        return $cases;
    }

    #[DataProvider('normalizeVectors')]
    public function test_a_message_is_normalized_as_the_protocol_prescribes(string $input, string $expected): void
    {
        $this->assertSame($expected, Fingerprint::normalize($input));
    }

    /** @param  array<string, mixed>  $event */
    #[DataProvider('fingerprintVectors')]
    public function test_an_event_gets_the_same_fingerprint_as_on_the_server(array $event, string $material, string $fingerprint): void
    {
        $this->assertSame($material, Fingerprint::material($event));
        $this->assertSame($fingerprint, Fingerprint::compute($event));
    }

    public function test_line_numbers_do_not_change_the_fingerprint(): void
    {
        $event = fn (int $line): array => ['level' => 'error', 'exception' => [[
            'type' => 'RuntimeException', 'code' => null, 'message' => 'x',
            'frames' => [['file' => 'app/Foo.php', 'line' => $line, 'function' => 'bar', 'class' => 'App\\Foo', 'in_app' => true]],
        ]]];

        $this->assertSame(Fingerprint::compute($event(10)), Fingerprint::compute($event(42)));
    }

    public function test_a_long_message_is_cut_to_a_thousand_characters_before_normalizing(): void
    {
        $this->assertSame(str_repeat('ž', 1000), Fingerprint::normalize(str_repeat('ž', 1500)));
    }

    /** @return array<string, mixed> */
    private static function vectors(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/Fixtures/fingerprint-vectors.json'), true);
    }
}
