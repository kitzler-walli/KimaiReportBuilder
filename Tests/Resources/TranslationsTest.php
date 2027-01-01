<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Tests\Resources;

use KimaiPlugin\ReportBuilderBundle\Entity\SavedReport;
use KimaiPlugin\ReportBuilderBundle\Model\ReportSettings;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every text of the plugin exists in every language, and every text that is used exists.
 */
#[CoversNothing]
class TranslationsTest extends TestCase
{
    private const LOCALES = ['en', 'de'];
    private const DOMAINS = ['messages', 'validators'];

    private static function directory(): string
    {
        return \dirname(__DIR__, 2);
    }

    /**
     * @return array<string, string> key => text
     */
    private static function load(string $domain, string $locale): array
    {
        $file = self::directory() . '/Resources/translations/' . $domain . '.' . $locale . '.xlf';
        self::assertFileExists($file);

        $xml = simplexml_load_file($file);
        self::assertNotFalse($xml, 'Invalid XML: ' . $file);
        self::assertSame($locale, (string) $xml->file['target-language'], $file);

        $texts = [];
        foreach ($xml->file->body->{'trans-unit'} as $unit) {
            $key = (string) $unit['resname'];
            self::assertNotSame('', $key);
            self::assertArrayNotHasKey($key, $texts, 'Translated twice: ' . $key);
            self::assertSame($key, (string) $unit['id'], 'ID and resname differ: ' . $key);
            $texts[$key] = (string) $unit->target;
        }

        return $texts;
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function getFiles(): iterable
    {
        foreach (self::DOMAINS as $domain) {
            foreach (self::LOCALES as $locale) {
                yield $domain . '.' . $locale => [$domain, $locale];
            }
        }
    }

    #[DataProvider('getFiles')]
    public function testEveryTextIsTranslated(string $domain, string $locale): void
    {
        $texts = self::load($domain, $locale);

        self::assertNotEmpty($texts);
        foreach ($texts as $key => $text) {
            self::assertNotSame('', trim($text), 'Empty translation: ' . $key);
            self::assertNotSame($key, $text, 'Not translated: ' . $key);
            self::assertStringNotContainsString('report_builder.', $text, 'Looks like a key: ' . $key);
        }
    }

    #[DataProvider('getFiles')]
    public function testLanguagesHaveTheSameTexts(string $domain, string $locale): void
    {
        $english = self::load($domain, 'en');
        $other = self::load($domain, $locale);

        self::assertSame(array_keys($english), array_keys($other));

        // the same placeholders in every language
        foreach ($english as $key => $text) {
            preg_match_all('/%[a-z]+%/', $text, $expected);
            preg_match_all('/%[a-z]+%/', $other[$key], $actual);
            sort($expected[0]);
            sort($actual[0]);
            self::assertSame($expected[0], $actual[0], 'Placeholders differ: ' . $key);
        }
    }

    public function testGermanIsNotEnglish(): void
    {
        $english = self::load('messages', 'en');
        $german = self::load('messages', 'de');

        $same = array_keys(array_intersect_assoc($english, $german));

        // only words that are the same in both languages
        self::assertSame([], array_values(array_diff($same, ['report_builder.group.tag', 'report_builder.column.tags', 'report_builder.group.none', 'report_builder.field.shared_teams'])));
    }

    /**
     * All translation keys that are written out in the code and the templates.
     *
     * @return array{0: string[], 1: string[]} complete keys, and prefixes of keys that are put together at runtime
     */
    private static function usedKeys(): array
    {
        $keys = [];
        $prefixes = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::directory(), \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $path = (string) $file;
            if (str_contains($path, '/Tests/') || str_contains($path, '/translations/') || preg_match('/\.(php|twig)$/', $path) !== 1) {
                continue;
            }
            preg_match_all('/[\'"](report_builder\.[a-z0-9_.]+)[\'"]/', (string) file_get_contents($path), $matches);
            foreach ($matches[1] as $key) {
                if (str_ends_with($key, '.') || $key === 'report_builder.field.group') {
                    $prefixes[$key] = true;
                } else {
                    $keys[$key] = true;
                }
            }
        }

        return [array_keys($keys), array_keys($prefixes)];
    }

    public function testEveryUsedTextExists(): void
    {
        [$keys] = self::usedKeys();
        $texts = self::load('messages', 'en') + self::load('validators', 'en');

        self::assertGreaterThan(40, \count($keys));
        foreach ($keys as $key) {
            if (\in_array($key, ['report_builder.controllers'], true)) {
                continue;
            }
            self::assertArrayHasKey($key, $texts, 'Missing translation: ' . $key);
        }
    }

    public function testTextsThatArePutTogetherExist(): void
    {
        $texts = self::load('messages', 'en');
        [, $prefixes] = self::usedKeys();

        self::assertEqualsCanonicalizing(
            ['report_builder.range.', 'report_builder.group.', 'report_builder.visibility.', 'report_builder.field.group'],
            $prefixes
        );

        foreach (ReportSettings::RANGES as $range) {
            self::assertArrayHasKey('report_builder.range.' . $range, $texts);
        }
        foreach (ReportSettings::GROUPS as $group) {
            self::assertArrayHasKey('report_builder.group.' . $group, $texts);
        }
        foreach ([SavedReport::VISIBILITY_PRIVATE, SavedReport::VISIBILITY_TEAMS, SavedReport::VISIBILITY_ALL] as $visibility) {
            self::assertArrayHasKey('report_builder.visibility.' . $visibility, $texts);
        }
        foreach ([1, 2, 3, 4] as $level) {
            self::assertArrayHasKey('report_builder.field.group' . $level, $texts);
        }
    }

    public function testNoTextIsLeftOver(): void
    {
        [$keys, $prefixes] = self::usedKeys();
        $texts = self::load('messages', 'en') + self::load('validators', 'en');

        foreach (array_keys($texts) as $key) {
            $used = \in_array($key, $keys, true);
            foreach ($prefixes as $prefix) {
                $used = $used || str_starts_with($key, $prefix);
            }
            self::assertTrue($used, 'Translation is not used anywhere: ' . $key);
        }
    }
}
