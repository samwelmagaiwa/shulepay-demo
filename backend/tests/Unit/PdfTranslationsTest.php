<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Lang;
use Tests\TestCase;

/**
 * The PDFs (receipts, statements, payslips, reports…) follow the language the app is
 * showing. These checks need no database: they catch a key used in a view that one
 * language lacks (it would print as "pdf.receipt.foo" on a receipt), and the two
 * language files drifting apart.
 */
class PdfTranslationsTest extends TestCase
{
    private const FILES = ['pdf', 'enums', 'messages', 'suppliers'];

    /** @return list<string> */
    private function flatten(array $messages, string $prefix = ''): array
    {
        $keys = [];
        foreach ($messages as $key => $value) {
            $path = $prefix === '' ? (string) $key : "{$prefix}.{$key}";
            if (is_array($value)) {
                array_push($keys, ...$this->flatten($value, $path));
            } else {
                $keys[] = $path;
            }
        }

        return $keys;
    }

    public function test_english_and_swahili_files_have_exactly_the_same_keys(): void
    {
        foreach (self::FILES as $file) {
            $en = $this->flatten(require base_path("lang/en/{$file}.php"));
            $sw = $this->flatten(require base_path("lang/sw/{$file}.php"));

            $this->assertSame([], array_values(array_diff($en, $sw)), "lang/sw/{$file}.php is missing keys that lang/en has");
            $this->assertSame([], array_values(array_diff($sw, $en)), "lang/en/{$file}.php is missing keys that lang/sw has");
        }
    }

    public function test_every_key_a_pdf_view_uses_exists_in_both_languages(): void
    {
        $missing = [];
        $used = 0;

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views/pdf')));
        foreach ($iterator as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }

            $source = file_get_contents($file->getPathname());
            preg_match_all("/__\\(\\s*'(pdf\\.[a-zA-Z0-9_.]+)'/", $source, $matches);

            foreach (array_unique($matches[1]) as $key) {
                $used++;
                foreach (['en', 'sw'] as $locale) {
                    if (! Lang::has($key, $locale, false)) {
                        $missing[] = "{$key} ({$locale}) in ".$file->getFilename();
                    }
                }
            }
        }

        $this->assertGreaterThan(100, $used, 'the PDF views should be using translation keys');
        $this->assertSame([], $missing, "Translation keys used by a PDF view but missing:\n".implode("\n", $missing));
    }

    public function test_no_pdf_view_still_prints_hardcoded_swahili_or_english_labels(): void
    {
        // A few labels that used to be literals — if one reappears, a view regressed.
        $banned = ['Risiti ya Malipo', 'NAMBA YA RISITI', 'Namba ya Usajili', 'Mzazi / Mlezi', 'Jumla Iliyolipwa',
            'Payroll Department', 'Employee Signature', 'Fee Collections Report', 'Cash Flow Statement', 'Outstanding Debts'];

        $found = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views/pdf')));
        foreach ($iterator as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            foreach ($banned as $text) {
                if (str_contains($source, $text)) {
                    $found[] = "{$text} in ".$file->getFilename();
                }
            }
        }

        $this->assertSame([], $found, "Hardcoded text is back in a PDF view:\n".implode("\n", $found));
    }

    public function test_every_api_message_key_used_in_the_code_exists_in_both_languages(): void
    {
        $missing = [];
        $used = 0;

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path()));
        foreach ($iterator as $file) {
            if (! str_ends_with($file->getFilename(), '.php')) {
                continue;
            }

            preg_match_all("/__\(\s*'((?:messages|suppliers)\.[a-zA-Z0-9_.]+)'/", file_get_contents($file->getPathname()), $matches);
            foreach (array_unique($matches[1]) as $key) {
                // 'suppliers.categories.'.$key is built at run time; its keys are covered by the parity test.
                if (str_ends_with($key, '.')) {
                    continue;
                }
                $used++;
                foreach (['en', 'sw'] as $locale) {
                    if (! Lang::has($key, $locale, false)) {
                        $missing[] = "{$key} ({$locale}) in ".$file->getFilename();
                    }
                }
            }
        }

        $this->assertGreaterThan(100, $used, 'controllers should be returning translated messages');
        $this->assertSame([], $missing, 'Message keys used by the code but missing:
'.implode('
', $missing));
    }
}
