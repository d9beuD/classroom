<?php

namespace App\Tests\Markdown;

use App\Entity\Callout;
use App\Entity\Chapter;
use App\Entity\ChapterSection;
use App\Entity\Code;
use App\Entity\Content;
use App\Entity\Mermaid;
use App\Entity\Quote;
use App\Entity\Title;
use App\EntityEnum\ChapterSectionLanguage;
use App\EntityEnum\ChapterSectionVariant;
use App\Markdown\ChapterRenderer;
use PHPUnit\Framework\TestCase;

final class ChapterRendererTest extends TestCase
{
    /**
     * @param list<ChapterSection> $sections
     */
    private function render(array $sections, bool $force = false): string
    {
        $chapter = new Chapter();
        foreach ($sections as $section) {
            $chapter->addSection($section);
        }

        return new ChapterRenderer()->render($chapter, $force);
    }

    /**
     * @template T of ChapterSection
     *
     * @param T $section
     *
     * @return T
     */
    private function section(ChapterSection $section, string $content, int $position = 0): ChapterSection
    {
        return $section->setContent($content)->setPosition($position);
    }

    public function testSectionsAreRenderedInPositionOrder(): void
    {
        $html = $this->render([
            $this->section(new Content(), 'Second', 1),
            $this->section(new Content(), 'First', 0),
        ]);

        $this->assertSame("<p>First</p>\n<p>Second</p>\n", $html);
    }

    public function testHeadingUsesItsLevelOnOneLine(): void
    {
        $heading = $this->section(new Title(), "Mise en\nplace")->setLevel(3);

        $this->assertSame("<h3>Mise en place</h3>\n", $this->render([$heading]));
        $this->assertSame("<h2>Sans niveau</h2>\n", $this->render([$this->section(new Title(), 'Sans niveau')]));
    }

    public function testQuoteKeepsAllItsLines(): void
    {
        $this->assertSame(
            "<blockquote>\n<p>Ligne 1</p>\n<p>Ligne 2</p>\n</blockquote>\n",
            $this->render([$this->section(new Quote(), "Ligne 1\n\nLigne 2")]),
        );
    }

    public function testCalloutIsWrappedWithItsVariant(): void
    {
        $callout = $this->section(new Callout(), 'Attention **ici**')->setVariant(ChapterSectionVariant::Warning);

        $this->assertSame("<div class=\"alert theme-warning\">\n<p>Attention <strong>ici</strong></p>\n</div>\n", $this->render([$callout]));
    }

    public function testLucideIconTagIsKeptOutsideCode(): void
    {
        $icon = '<i data-lucide="settings"></i>';
        $raw = '<i data-lucide="settings" aria-hidden="true"></i>';

        $this->assertSame("<p>La roue dentée {$raw} en bas</p>\n", $this->render([$this->section(new Content(), "La roue dentée {$icon} en bas")]));
        $this->assertSame("<h2>{$raw} Réglages</h2>\n", $this->render([$this->section(new Title(), "{$icon} Réglages")]));
        $this->assertStringContainsString($raw, $this->render([$this->section(new Callout(), "Voir {$icon}")]));
        $this->assertSame(
            "<p><code>&lt;i data-lucide=&quot;settings&quot;&gt;&lt;/i&gt;</code></p>\n",
            $this->render([$this->section(new Content(), "`{$icon}`")]),
        );
    }

    public function testOtherIconLikeTagsStayEscaped(): void
    {
        foreach (['<i data-lucide="settings" onclick="alert(1)"></i>', '<i data-lucide="x"><b>y</b></i>', '<I DATA-LUCIDE="SETTINGS"></I>'] as $tag) {
            $this->assertSame('<p>'.htmlspecialchars($tag, \ENT_NOQUOTES)."</p>\n", $this->render([$this->section(new Content(), $tag)]), $tag);
        }
    }

    public function testRawHtmlAndUnsafeLinksAreNeutralised(): void
    {
        $script = $this->render([$this->section(new Content(), '<script>alert(1)</script>')]);
        $link = $this->render([$this->section(new Content(), 'Un [lien](javascript:alert) piégé')]);

        $this->assertStringNotContainsString('<script>', $script);
        $this->assertStringContainsString('<a', $link);
        $this->assertStringNotContainsString('href="javascript:', $link);
    }

    public function testEmptySectionsAreSkipped(): void
    {
        $this->assertSame('', $this->render([$this->section(new Content(), "  \n ")]));
    }

    public function testCodeIsHighlighted(): void
    {
        $code = $this->section(new Code(), "<?php\necho \$a;\n")->setLanguage(ChapterSectionLanguage::Php);

        $html = $this->render([$code]);

        $this->assertStringStartsWith('<pre data-language="php" class="shiki', $html);
        $this->assertSame(2, substr_count($html, 'class="line"'));
        $this->assertStringContainsString('&lt;?', $html);
    }

    public function testCodeAnnotationsMarkTheirLine(): void
    {
        $code = $this->section(new Code(), "\$a = 1; // [!code ++]\n\$b = 2;\n")->setLanguage(ChapterSectionLanguage::Php);

        $html = $this->render([$code]);

        $this->assertStringContainsString('has-diff', $html);
        $this->assertSame(1, substr_count($html, 'class="line diff add"'));
        $this->assertStringNotContainsString('[!code', $html);
    }

    public function testBackticksInCodeDoNotCloseTheFence(): void
    {
        $html = $this->render([$this->section(new Code(), "Use ```php to start a block.\n````\nstill code")]);

        $this->assertSame(1, substr_count($html, '<pre'));
        $this->assertSame("Use ```php to start a block.\n````\nstill code\n", html_entity_decode(strip_tags($html)));
    }

    public function testCodeThatLooksLikeMarkdownIsNotInterpreted(): void
    {
        $html = $this->render([$this->section(new Code(), '# Not a title')->setLanguage(ChapterSectionLanguage::Markdown)]);

        $this->assertStringStartsWith('<pre', $html);
        $this->assertStringNotContainsString('<h1', $html);
    }

    public function testCodeWithoutLanguageIsPlainText(): void
    {
        $html = $this->render([$this->section(new Code(), 'a < b')]);

        $this->assertStringStartsWith('<pre class="shiki', $html);
        $this->assertSame("a < b\n", html_entity_decode(strip_tags($html)));
    }

    public function testDiagramsAreRenderedInBothThemes(): void
    {
        $html = $this->render([$this->section(new Mermaid(), "flowchart LR\n  A --> B")]);

        $this->assertMatchesRegularExpression(
            '#^<figure class="mermaid-diagram">\n<div class="mermaid-light">.*<svg id="([^"]+)".*</div>\n<div class="mermaid-dark">.*<svg id="(?!\1")[^"]+".*</div>\n</figure>\n$#s',
            $html,
            'Two SVGs with their own ids.',
        );
        [$light, $dark] = explode('<div class="mermaid-dark">', $html);
        $this->assertStringNotContainsString('fill:#ccc', $light);
        $this->assertStringContainsString('fill:#ccc', $dark, 'redux-dark-color text.');
    }

    public function testDarkThemeKeepsTheFrontMatter(): void
    {
        $html = $this->render([$this->section(new Mermaid(), "---\ntitle: Étapes\n---\nflowchart LR\n  A --> B")]);

        $this->assertSame(2, substr_count($html, '>Étapes<'));
        $this->assertSame(2, substr_count($html, '<svg'));
    }

    public function testUnchangedDiagramIsNotRenderedAgain(): void
    {
        $diagram = $this->section(new Mermaid(), "flowchart LR\n  A --> B");
        $this->render([$diagram]);
        $diagram->setRendered((string) $diagram->getRenderedHash(), 'stored');

        $this->assertSame('stored', $this->render([$diagram]));
        $this->assertStringStartsWith('<figure', $this->render([$diagram], force: true), 'A forced render ignores the stored diagram.');

        $diagram->setRendered((string) $diagram->getRenderedHash(), 'stored');
        $diagram->setContent("flowchart TD\n  A --> B");
        $this->assertStringStartsWith('<figure', $this->render([$diagram]), 'Changed code is rendered again.');
    }

    public function testInvalidDiagramFallsBackToItsCode(): void
    {
        $diagram = $this->section(new Mermaid(), "flowchart LR\n  A -->");

        $html = $this->render([$diagram]);

        $this->assertStringStartsWith('<pre data-language="mermaid"', $html);
        $this->assertStringContainsString('A --&gt;', $html);
        $this->assertNull($diagram->getRenderedHash(), 'Not stored.');
    }
}
