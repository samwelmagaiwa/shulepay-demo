<?php

namespace Tests\Unit;

use Illuminate\Support\Arr;
use PHPUnit\Framework\TestCase;

/**
 * The exam module's messages exist in both languages with the same keys and the same placeholders, so a
 * Swahili user never sees a raw key or a message with a missing name or number.
 */
class ExamsTranslationsTest extends TestCase
{
    private function load(string $lang): array
    {
        return Arr::dot(require dirname(__DIR__, 2)."/lang/{$lang}/exams.php");
    }

    public function test_both_languages_have_the_same_keys(): void
    {
        $en = $this->load('en');
        $sw = $this->load('sw');

        $this->assertSame([], array_values(array_diff(array_keys($en), array_keys($sw))), 'missing in Swahili');
        $this->assertSame([], array_values(array_diff(array_keys($sw), array_keys($en))), 'missing in English');
    }

    public function test_placeholders_match_between_languages(): void
    {
        $en = $this->load('en');
        $sw = $this->load('sw');
        $placeholders = fn (string $text) => collect(preg_match_all('/:[a-z_]+/', $text, $m) ? $m[0] : [])->sort()->values()->all();

        foreach ($en as $key => $text) {
            $this->assertSame($placeholders($text), $placeholders($sw[$key]), "placeholders differ in {$key}");
        }
    }

    public function test_no_message_is_empty_or_left_in_the_other_language_by_accident(): void
    {
        foreach (['en', 'sw'] as $lang) {
            foreach ($this->load($lang) as $key => $text) {
                $this->assertNotSame('', trim((string) $text), "{$lang}.{$key} is empty");
            }
        }

        // Swahili must not simply repeat the English sentence (a few words such as "Division" are fine).
        $en = $this->load('en');
        foreach ($this->load('sw') as $key => $text) {
            if (mb_strlen($en[$key]) > 25) {
                $this->assertNotSame($en[$key], $text, "sw.{$key} is still English");
            }
        }
    }
}
