<?php
namespace verbb\zentests\unit;

use verbb\zen\models\DiffChange;

use Codeception\Test\Unit;

use UnitTester;

class DiffHtmlTest extends Unit
{
    protected UnitTester $tester;

    public function testChangedLinesAreMarked(): void
    {
        $cases = [
            'one line' => ['Hello word', 'Hello world', '<del>Hello word</del><br><ins>Hello world</ins><br>'],
            'same text' => ["a\nb", "a\nb", '<span>a</span><br><span>b</span><br>'],
            'changed in the middle' => ["a\nb\nc", "a\nx\nc", '<span>a</span><br><del>b</del><br><ins>x</ins><br><span>c</span><br>'],
            'added at the end' => ['a', "a\nb", '<span>a</span><br><ins>b</ins><br>'],
            'removed from the start' => ["a\nb", 'b', '<del>a</del><br><span>b</span><br>'],
            'repeated lines' => ["a\nb\na\nb", "b\na\nb\nc", '<del>a</del><br><span>b</span><br><span>a</span><br><span>b</span><br><ins>c</ins><br>'],
            'moved line' => ["a\nb\nc", "c\na\nb", '<ins>c</ins><br><span>a</span><br><span>b</span><br><del>c</del><br>'],
            'several changes' => ["a\nb\nc\nd\ne", "a\nx\nc\ny\nz\ne", '<span>a</span><br><del>b</del><br><ins>x</ins><br><span>c</span><br><del>d</del><br><ins>y</ins><br><ins>z</ins><br><span>e</span><br>'],
            'blank lines' => ["a\n\nb", "a\n\n\nb", '<span>a</span><br><span></span><br><ins></ins><br><span>b</span><br>'],
            'other line endings' => ["a\r\nb\rc", "a\nb\nc", '<span>a</span><br><span>b</span><br><span>c</span><br>'],
            'HTML' => ['<b>"Tom" & \'Jo\'</b>', '<script>alert(1)</script>', '<del>&lt;b&gt;&quot;Tom&quot; &amp; &#039;Jo&#039;&lt;/b&gt;</del><br><ins>&lt;script&gt;alert(1)&lt;/script&gt;</ins><br>'],
            'multibyte' => ["Café\n日本", "Café\n日本語", '<span>Café</span><br><del>日本</del><br><ins>日本語</ins><br>'],
        ];

        foreach ($cases as $label => [$old, $new, $expected]) {
            $diff = new DiffChange(['oldValue' => $old, 'newValue' => $new]);

            self::assertSame('<div class="text-diff-container">' . $expected . '</div>', $diff->getDiffHtml(), $label);
        }
    }

    public function testOnlyTextIsCompared(): void
    {
        self::assertNull((new DiffChange(['oldValue' => 'a', 'newValue' => ['a']]))->getDiffHtml());
        self::assertNull((new DiffChange(['oldValue' => 'a', 'newValue' => '']))->getDiffHtml());
        self::assertNull((new DiffChange(['oldValue' => 1, 'newValue' => 2]))->getDiffHtml());
        self::assertNull((new DiffChange(['oldValue' => true, 'newValue' => 'a']))->getDiffHtml());
    }
}
