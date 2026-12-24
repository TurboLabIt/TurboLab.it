<?php
namespace App\Tests\Editor;

use App\Tests\BaseT;
use Symfony\Component\DomCrawler\Crawler;


/**
 * A YouTube video of an article, from the editor to the database and back: the editor sends one <iframe> per paragraph,
 * the database keeps a ==###youtube::code::{code}###== placeholder, the page (the editor's too) gets the <iframe> back.
 * A placeholder becomes a video again only when it's alone in its element, so each one needs its own paragraph.
 *
 * @see assets/js/ckeditor-plugins/youtube.js what the editor sends, and how it recognizes a video when it loads
 * @see \App\Service\HtmlProcessorForStorage::YouTubeIframesFromUrlToPlaceholder()
 * @see \App\Service\HtmlProcessorForDisplay::YouTubeIframesFromPlaceholderToUrl()
 */
class YouTubeVideoStorageTest extends BaseT
{
    // dashes and underscores included, first and last character too
    const array VIDEO_CODES = ['dQw4w9WgXcQ', '-Kk_9TzG2w_', 'Rk-zNS95Dh0'];


    public function testVideosInARowKeepTheirOwnParagraphAndComeBackAsVideos() : void
    {
        $editorBody =
            '<p>Prima dei video</p>' .
            implode('', array_map( $this->buildEditorMarkup(...), static::VIDEO_CODES )) .
            '<p>Dopo i video</p>';

        [$stored, $display] = $this->processBody($editorBody);

        foreach(static::VIDEO_CODES as $code) {
            $this->assertStringContainsString(
                '<p>==###youtube::code::' . $code . '###==</p>', $stored,
                "The video $code isn't alone in its paragraph: readers would see its placeholder as text"
            );
        }

        $this->assertStringNotContainsString('<iframe', $stored);

        $this->assertSame(
            array_map( $this->buildEmbedUrl(...), static::VIDEO_CODES ),
            new Crawler($display)->filter('p > iframe')->extract(['src']),
            'The page must get back every video, in the same order'
        );

        $this->assertStringNotContainsString('==###', $display, 'A placeholder is shown as text');
    }


    // opening an article and saving it again must not change its videos
    public function testAStoredVideoIsStableAcrossResaves() : void
    {
        [$storedOnce, $display] = $this->processBody(
            '<p>Prima del video</p>' . $this->buildEditorMarkup('dQw4w9WgXcQ') . '<p>Dopo il video</p>'
        );

        [$storedTwice] = $this->processBody($display);

        $this->assertSame($storedOnce, $storedTwice);
    }


    public function testAnyOtherIframeIsDropped() : void
    {
        [$stored] = $this->processBody(
            '<p>Prima</p>' .
            '<p><iframe src="https://player.vimeo.com/video/76979871"></iframe></p>' .
            '<p><iframe src="https://www.youtube-nocookie.com.example.com/embed/dQw4w9WgXcQ?rel=0"></iframe></p>' .
            '<p>Dopo</p>'
        );

        $this->assertStringNotContainsString('iframe', $stored);
        $this->assertStringNotContainsString('youtube', $stored);
        $this->assertStringNotContainsString('vimeo', $stored);
        $this->assertStringContainsString('<p>Prima</p>', $stored);
        $this->assertStringContainsString('<p>Dopo</p>', $stored);
    }


    private function buildEmbedUrl(string $code) : string
    {
        return 'https://www.youtube-nocookie.com/embed/' . $code . '?rel=0';
    }


    // what CKEditor POSTs for a video: the "dataDowncast" of youtube.js
    private function buildEditorMarkup(string $code) : string
    {
        return '<p><iframe src="' . $this->buildEmbedUrl($code) . '"></iframe></p>';
    }


    /**
     * Nothing is persisted: setBody() only rewrites the in-memory entity, save() is never called.
     *
     * @return string[] the body as stored, then as the page shows it
     */
    private function processBody(string $rawBody) : array
    {
        $editor = static::getFactory()->createArticleEditor();

        $editor
            ->setTitle('YouTube video probe ' . bin2hex(random_bytes(4)))
            ->setBody($rawBody);

        return [(string)$editor->getEntity()->getBody(), $editor->getBodyForDisplay()];
    }
}
