<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Validation;

use App\Maxeme\Validation\Text;
use App\Maxeme\Validation\TextTier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The string tiers: caps and normalization shared by every free-text field. */
final class TextTest extends TestCase
{
    #[DataProvider('hostile')]
    public function testSingleLineTiersStripInvisibleAndControlCharacters(string $raw, string $expected): void
    {
        self::assertSame($expected, Text::normalize($raw, TextTier::Name));
    }

    public static function hostile(): iterable
    {
        yield 'NUL' => ["a\0b", 'ab'];
        yield 'RTL override' => ["G\u{202E}ST", 'GST'];
        yield 'zero width space' => ["G\u{200B}ST", 'GST'];
        yield 'BOM' => ["\u{FEFF}GST", 'GST'];
        yield 'newline and tab fold to a space' => ["GST\n\tTax", 'GST Tax'];
        yield 'nbsp and full-width space fold' => ["a\u{00A0}\u{3000}b", 'a b'];
    }

    public function testBlankIsNull(): void
    {
        self::assertNull(Text::normalize(" \u{200B}\n", TextTier::Name));
    }

    public function testMultiLineTiersKeepLineBreaksButNotControls(): void
    {
        self::assertSame("one\ntwo\tx", Text::normalize("one\r\ntwo\t\0x", TextTier::Note));
    }

    public function testInvalidUtf8IsRefusedNotRepaired(): void
    {
        [$value, $problem] = Text::clean("ZZ \xff\xfe bad", TextTier::Note);
        self::assertNull($value);
        self::assertNotNull($problem);
    }

    public function testAnArrayIsRefused(): void
    {
        self::assertSame('Name must be text.', Text::problem(['x'], TextTier::Name, 'Name'));
        self::assertNull(Text::normalize(['x'], TextTier::Name));
    }

    public function testCapsCountCharactersNotBytes(): void
    {
        self::assertNull(Text::problem(str_repeat('é', 120), TextTier::Name, 'Name'), '120 two-byte characters fit a 120 cap');
        self::assertSame('Name must be at most 120 characters.', Text::problem(str_repeat('é', 121), TextTier::Name, 'Name'));
        self::assertNotNull(Text::problem(str_repeat('a', 900000), TextTier::Long, 'Note'));
    }

    public function testEmailTierUsesTheMailersOwnRule(): void
    {
        self::assertNotNull(Text::problem('a..b@example.com', TextTier::Email, 'Email'), 'consecutive dots: Mime rejects it at send time');
        self::assertNull(Text::problem('ok@example.com', TextTier::Email, 'Email'));
    }

    public function testFoldMakesLookAlikeNamesEqual(): void
    {
        self::assertSame(Text::fold('Credit Card'), Text::fold("credit\u{00A0}CARD "));
        self::assertSame(Text::fold('Cash'), Text::fold('Ｃａｓｈ'), 'full-width');
        self::assertSame(Text::fold('Cash'), Text::fold("Ca\u{200B}sh\u{0007}"), 'zero-width / control chars (an older stored name) still collide');
    }
}
