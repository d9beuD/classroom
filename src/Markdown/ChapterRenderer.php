<?php

namespace App\Markdown;

use App\Entity\Callout;
use App\Entity\Chapter;
use App\Entity\ChapterSection;
use App\Entity\Code;
use App\Entity\Mermaid;
use App\Entity\Quote;
use App\Entity\Title;
use App\EntityEnum\ChapterSectionVariant;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\MarkdownConverter;
use Oxmark\Renderer;
use Oxmark\RenderOptions;
use Oxmark\Transformer;

/**
 * Renders a chapter's sections, in position order, to the HTML stored on the chapter.
 *
 * Each section is one Markdown block; headings get their # prefix from the section level, quotes
 * their > prefix, and callouts a wrapper div coloured by their variant. Raw HTML written in a
 * section is escaped, except a Lucide icon tag (see LucideIconSyntax).
 *
 * Code and Mermaid sections hold raw code (no ``` fence). They are rendered by the oxmark extension
 * (Shiki highlighting, Mermaid SVG in a light and a dark theme); an invalid diagram stays a code block.
 */
final class ChapterRenderer
{
    /** Mermaid directive of the dark rendering, Mermaid 12's dark counterpart of its default look. */
    private const string DARK_THEME = "%%{init: {\"theme\": \"redux-dark-color\"}}%%\n";

    private readonly MarkdownConverter $converter;

    private readonly Renderer $oxmark;

    /** Whether the current render ignores the diagrams stored on the sections. */
    private bool $force = false;

    public function __construct()
    {
        $environment = new Environment([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
        ]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new GithubFlavoredMarkdownExtension());
        $icons = new LucideIconSyntax();
        $environment->addInlineParser($icons, 100);
        $environment->addRenderer(LucideIcon::class, $icons);

        $this->converter = new MarkdownConverter($environment);
        $this->oxmark = new Renderer(new RenderOptions(transformers: Transformer::notations()));
    }

    /**
     * @param bool $force render diagrams again even when their code is unchanged (e.g. after a renderer change)
     */
    public function render(Chapter $chapter, bool $force = false): string
    {
        $sections = $chapter->getSections()->toArray();
        usort($sections, fn (ChapterSection $a, ChapterSection $b): int => $a->getPosition() <=> $b->getPosition());
        $this->force = $force;

        return implode('', array_map($this->renderSection(...), $sections));
    }

    private function renderSection(ChapterSection $section): string
    {
        $content = str_replace("\r\n", "\n", $section->getContent() ?? '');
        if ('' === trim($content)) {
            return '';
        }

        return match (true) {
            // One line: a heading can't span several.
            $section instanceof Title => $this->markdown(str_repeat('#', $section->getLevel() ?? 2).' '.preg_replace('/\s+/', ' ', trim($content))),
            $section instanceof Quote => $this->markdown('> '.str_replace("\n", "\n> ", $content)),
            $section instanceof Code => $this->code($content, $section->getLanguage()->value ?? ''),
            $section instanceof Mermaid => $this->diagram($section, $content),
            $section instanceof Callout => \sprintf(
                "<div class=\"alert%s\">\n%s</div>\n",
                $section->getVariant() instanceof ChapterSectionVariant ? ' theme-'.$section->getVariant()->value : '',
                $this->markdown($content),
            ),
            default => $this->markdown($content),
        };
    }

    private function code(string $code, string $language): string
    {
        return $this->oxmark($this->fence($code, $language));
    }

    /**
     * A light and a dark rendering, one of which app.css hides, as Mermaid writes its colours in the SVG.
     *
     * The figure is stored on the section with the hash of its code, and reused while the code is unchanged.
     */
    private function diagram(Mermaid $section, string $code): string
    {
        $hash = hash('xxh128', $code);
        if (!$this->force && $hash === $section->getRenderedHash() && null !== $section->getRenderedContent()) {
            return $section->getRenderedContent();
        }

        // oxmark derives the SVG ids from the Markdown, so the light and dark renderings get their own.
        // shortcut: two identical diagrams in one chapter share an SVG id (same styles, so no visible effect); dedupe if that ever matters.
        $light = $this->oxmark($this->fence($code, 'mermaid'));
        // An invalid diagram comes back as a highlighted code block.
        if (!str_contains($light, '<svg')) {
            return $light;
        }
        // After the front matter, if any, which Mermaid only reads at the very start.
        $dark = $this->oxmark($this->fence(preg_replace('/\A(---\n.*?\n---\n)?/s', '$1'.self::DARK_THEME, $code, 1) ?? $code, 'mermaid'));

        $figure = "<figure class=\"mermaid-diagram\">\n<div class=\"mermaid-light\">".$light."</div>\n<div class=\"mermaid-dark\">".$dark."</div>\n</figure>\n";
        $section->setRendered($hash, $figure);

        return $figure;
    }

    /**
     * Wraps code in a fenced block, with a fence longer than any run of backticks in the code
     * so that the code can't close it early.
     */
    private function fence(string $code, string $info): string
    {
        preg_match_all('/`+/', $code, $runs);
        $longestRun = max([0, ...array_map(strlen(...), $runs[0])]);
        $fence = str_repeat('`', max(3, $longestRun + 1));

        return $fence.$info."\n".rtrim($code, "\n")."\n".$fence;
    }

    private function oxmark(string $markdown): string
    {
        return $this->oxmark->render($markdown)->html;
    }

    private function markdown(string $markdown): string
    {
        return $this->converter->convert($markdown)->getContent();
    }
}
