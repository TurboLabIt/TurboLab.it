<?php
namespace App\Tests\Forum;

use App\Entity\PhpBB\Forum;
use App\Enum\ImageSize;
use App\Service\User;
use App\Tests\BaseT;
use Dom\Element;
use Dom\HTMLDocument;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\HttpClient;


/**
 * What the forum's index, forums and topics tell the search engines and the social networks, through our own phpBB
 * extension (src/Forum/ext-turbolabit/seo): a description, the preview of a link and, on a topic, the discussion as
 * structured data. Google refused the previous extension's, which had no text.
 *
 * phpBB isn't Symfony's: through nginx only, as a guest and as Google reads it, on the box's real topics. What the
 * structured data says is compared with what the page shows
 */
class ForumSeoTest extends BaseT
{
    const string EXTENSION_NAME = 'turbolabit/seo';

    // the extension's listener::TEXT_LENGTH: a longer post, a log mostly, is cut there
    const int TEXT_LENGTH       = 5000;


    #[\Override]
    protected function setUp() : void
    {
        parent::setUp();

        $isEnabled =
            (bool)static::getEntityManager()->getConnection()->fetchOne(
                "SELECT ext_active FROM " . $this->forumTable('ext') . " WHERE ext_name = ?", [static::EXTENSION_NAME]
            );

        $this->assertTrue($isEnabled,
            "The forum of this box doesn't have " . static::EXTENSION_NAME . " enabled (its database may be older than that). Run: " .
            "bash scripts/phpbb-cli.sh extension:enable " . static::EXTENSION_NAME . " && bash scripts/phpbb-cli.sh cache:purge"
        );
    }


    public function testIndexForumsAndTopicsHaveADescriptionAndALinkPreview() : void
    {
        $topicPath = '/forum/viewtopic.php?t=' . $this->getPost('topics.topic_posts_approved > 100')['topic_id'];

        $arrPaths = [
            '/forum/'                                       => 'website',
            '/forum/viewforum.php?f=' . Forum::ID_TLI       => 'website',
            $topicPath                                      => 'article',
            "$topicPath&start=" . $this->getPostsPerPage()  => 'article'
        ];

        $arrDescriptions = [];

        foreach($arrPaths as $path => $ogType) {

            $page       = $this->fetchPage($path);
            $arrTags    = $this->getMetaTags($page);

            // twice: another extension prints it too
            foreach([
                'description', 'robots', 'og:type', 'og:site_name', 'og:locale', 'og:url', 'og:title', 'og:description', 'og:image',
                'twitter:card', 'twitter:site'
            ] as $name) {

                $this->assertCount(1, $arrTags[$name] ?? [], "Failing path: $path, tag: $name");
                $this->assertNotSame('', trim($arrTags[$name][0]), "Failing path: $path, tag: $name");
            }

            $this->assertSame($ogType, $arrTags['og:type'][0], "Failing path: $path");
            $this->assertSame($page->querySelector('link[rel="canonical"]')?->getAttribute('href'), $arrTags['og:url'][0], "Failing path: $path");
            $this->assertSame($arrTags['description'][0], $arrTags['og:description'][0], "Failing path: $path");
            $this->assertLessThanOrEqual(156, mb_strlen($arrTags['description'][0]), "Failing path: $path");
            $this->assertStringContainsString('max-image-preview:large', $arrTags['robots'][0], "Failing path: $path");
            $this->assertStringStartsWith('https://', $arrTags['og:image'][0], "Failing path: $path");

            $arrDescriptions[] = $arrTags['description'][0];
        }

        $this->assertSame($arrDescriptions, array_unique($arrDescriptions), "Each page must have its own description");
    }


    // it says noindex: ForumNoindexTest
    public function testAServicePageHasNone() : void
    {
        $page = $this->fetchPage('/forum/ucp.php?mode=login');
        $this->assertEmpty( array_intersect(['description', 'og:title', 'og:image'], array_keys( $this->getMetaTags($page) )) );
        $this->assertEmpty( $this->getStructuredData($page) );
    }


    /** [the SQL condition for a post, of which the page is the newest on the box] */
    public static function postProvider() : Generator
    {
        yield from [
            'a reply that quotes a post'            => ["posts.post_text LIKE '%<QUOTE%'"],
            'a post with code'                      => ["posts.post_text LIKE '%<CODE%'"],
            // printed as it is, it would close the <script> of the structured data
            'a post that says </script>'            => ["posts.post_text LIKE '%&lt;/script&gt;%'"],
            'a post with a spoiler'                 => ["posts.post_text LIKE '%<SPOILER%'"],
            'a post with a smiley'                  => ["posts.post_text LIKE '%<E>%'"],
            'a post with an image'                  => ["posts.post_text LIKE '%<IMG%'"],
            'an edited post'                        => ["posts.post_edit_time > posts.post_time"],
            'a title phpBB keeps HTML-encoded'      => ["topics.topic_title LIKE '%&quot;%' AND topics.forum_id != " . Forum::ID_COMMENTS],
            // its username is HTML
            'a post by the tester'                  => ["posts.poster_id = " . User::ID_TESTER],
            'comments to an article'                => ["topics.forum_id = " . Forum::ID_COMMENTS],
            'a topic without replies'               => ["topics.topic_posts_approved = 1"]
        ];
    }


    #[DataProvider('postProvider')]
    public function testTheStructuredDataOfATopicIsWhatItsPageShows(string $sqlWhere) : void
    {
        $arrPost        = $this->getPost("$sqlWhere AND (topics.forum_id != " . Forum::ID_COMMENTS . " OR topics.topic_posts_approved > 1)");
        $path           = '/forum/viewtopic.php?p=' . $arrPost['post_id'];
        $page           = $this->fetchPage($path);
        $arrBlocks      = $this->getStructuredData($page);
        $this->assertCount(1, $arrBlocks, "Failing path: $path");

        $arrDiscussion  = $arrBlocks[0];
        $title          = trim( html_entity_decode($arrPost['topic_title'], ENT_QUOTES | ENT_HTML5) );

        $this->assertSame('DiscussionForumPosting', $arrDiscussion['@type'], "Failing path: $path");
        $this->assertSame($title, $arrDiscussion['headline'], "Failing path: $path");
        $this->assertSame([$title], $this->getMetaTags($page)['og:title'] ?? [], "Failing path: $path");
        $this->assertSame($arrPost['topic_posts_approved'] - 1, $arrDiscussion['commentCount'], "Failing path: $path");
        // the topic's first page
        $this->assertStringEndsWith('/forum/viewtopic.php?t=' . $arrPost['topic_id'], $arrDiscussion['url'], "Failing path: $path");

        $arrById = [];
        foreach($arrDiscussion['comment'] ?? [] as $arrComment) {

            $this->assertSame('Comment', $arrComment['@type'], "Failing path: $path");
            $arrById[ (int)explode('#p', $arrComment['url'], 2)[1] ] = $arrComment;
        }

        $arrPostsOnPage     = iterator_to_array( $page->querySelectorAll('div.post[id^="p"]') );
        $arrPostIdsOnPage   = array_map(fn(Element $post) => (int)substr($post->id, 1), $arrPostsOnPage);
        $this->assertContains((int)$arrPost['post_id'], $arrPostIdsOnPage, "Failing path: $path");

        $arrReplyIdsOnPage  = array_diff($arrPostIdsOnPage, [(int)$arrPost['topic_first_post_id']]);
        $this->assertSame(
            array_values( array_intersect($arrReplyIdsOnPage, array_keys($arrById)) ), array_keys($arrById),
            "Only the replies on the page, in their order. Failing path: $path"
        );

        foreach($arrPostsOnPage as $postOnPage) {

            $id             = (int)substr($postOnPage->id, 1);
            $message        = "Post $id, failing path: $path";
            $arrData        = $id === (int)$arrPost['topic_first_post_id'] ? $arrDiscussion : $arrById[$id] ?? [];
            $visibleText    = $this->getVisibleText($postOnPage);
            $dataText       = (string)preg_replace('/\s+/u', '', $arrData['text'] ?? '');

            // cut at the end of a word, so a little before the limit, and closed by an ellipsis
            if( str_ends_with($dataText, '…') && mb_strlen($arrData['text']) > static::TEXT_LENGTH - 500 ) {
                $visibleText = mb_substr($visibleText, 0, mb_strlen($dataText) - 1) . '…';
            }

            $this->assertSame($visibleText, $dataText, $message);

            // a reply with nothing but a quote or a video: Google wants a text or an image
            if( empty($arrData) ) {
                continue;
            }

            $this->assertNotSame('', ($arrData['text'] ?? '') . implode('', $arrData['image'] ?? []), $message);
            $this->assertSame( $postOnPage->querySelector('.author [class^="username"]')?->textContent, $arrData['author']['name'], $message );

            $this->assertSame(
                strtotime( (string)$postOnPage->querySelector('.author time')?->getAttribute('datetime') ),
                strtotime($arrData['datePublished']), $message
            );
        }
    }


    // the opening post is on the first page only: Google wants its title and its address there, and only the replies here
    public function testThePagesAfterTheFirst() : void
    {
        $arrPost        = $this->getPost('topics.topic_posts_approved > 100');
        $firstPath      = '/forum/viewtopic.php?t=' . $arrPost['topic_id'];
        $arrFirst       = $this->getStructuredData( $this->fetchPage($firstPath) )[0];
        $arrSecond      = $this->getStructuredData( $this->fetchPage("$firstPath&start=" . $this->getPostsPerPage()) )[0];

        $this->assertArrayHasKey('text', $arrFirst);
        $this->assertArrayNotHasKey('text', $arrSecond);

        foreach(['url', 'headline', 'author', 'datePublished', 'commentCount'] as $property) {
            $this->assertSame($arrFirst[$property], $arrSecond[$property], "Failing property: $property");
        }

        $this->assertNotEmpty($arrSecond['comment']);
        $this->assertEmpty( array_intersect( array_column($arrFirst['comment'], 'url'), array_column($arrSecond['comment'], 'url') ) );
    }


    // only the post that introduces the article, which is the site's own: Google wants the users' discussions
    public function testTheCommentsToAnArticleThatHasNoneAreNoDiscussion() : void
    {
        $arrPost    = $this->getPost('topics.topic_posts_approved = 1 AND topics.forum_id = ' . Forum::ID_COMMENTS);
        $page       = $this->fetchPage('/forum/viewtopic.php?t=' . $arrPost['topic_id']);

        $this->assertEmpty( $this->getStructuredData($page) );
        $this->assertCount(1, $this->getMetaTags($page)['description'] ?? []);
    }


    /**
     * The browser keeps their place while they arrive. Without their size, the text under the image at the top of the
     * comments to an article jumped down as the page loaded, up to a CLS of 0.10 on a desktop (2026-12-06)
     */
    public function testTheSitesOwnImagesInAPostComeWithTheirSize() : void
    {
        // the addresses of those images: TLI2's, and TLI1's
        $arrSizesByAddress = ['/immagini/reg/[0-9]+/[^"]*-([0-9]+)[.]' => ImageSize::REG, '/immagini/([0-9]+)/med"' => ImageSize::MED];

        foreach($arrSizesByAddress as $addressRegex => $size) {

            $arrPost    = $this->getPost("posts.post_id = topics.topic_first_post_id AND posts.post_text REGEXP 'turbolab[.]it$addressRegex'");
            $path       = '/forum/viewtopic.php?t=' . $arrPost['topic_id'];
            $image      = $this->fetchPage($path)->querySelector("#p{$arrPost['post_id']} img.postimage[src*=\"/immagini/\"]");
            $this->assertInstanceOf(Element::class, $image, "Failing path: $path");

            $this->assertSame(1, preg_match("#$addressRegex#", $image->getAttribute('src') . '"', $arrMatches), "Failing path: $path");
            $arrExpected = static::getFactory()->createImage()->load((int)$arrMatches[1])->getBuildDimensions($size);
            $this->assertNotNull($arrExpected, "The original of image $arrMatches[1] isn't on this box");

            // a pixel of rounding is nothing to a reader
            $this->assertEqualsWithDelta(
                $arrExpected, [(int)$image->getAttribute('width'), (int)$image->getAttribute('height')], 1, "Failing path: $path"
            );

            // narrower than its size, on a phone, it keeps its proportions
            $this->assertSame('height:auto', $image->getAttribute('style'), "Failing path: $path");
        }
    }


    /** What the author of a post wrote there, without any space: the quotes and phpBB's own texts aren't theirs */
    private function getVisibleText(Element $post) : string
    {
        $content = $post->querySelector('.content');
        $this->assertInstanceOf(Element::class, $content);

        foreach($content->querySelectorAll('blockquote, .codebox > p, .spoiler_button, noscript') as $element) {
            $element->remove();
        }

        foreach($content->querySelectorAll('img.smilies') as $smiley) {
            $smiley->replaceWith( (string)$smiley->getAttribute('alt') );
        }

        return (string)preg_replace('/\s+/u', '', (string)$content->textContent);
    }


    /** The newest post for a SQL condition, in a forum everyone can read, with its topic. Not a recent topic: other ParaTest workers may be changing it */
    private function getPost(string $sqlWhere) : array
    {
        $arrPost =
            static::getEntityManager()->getConnection()->fetchAssociative("
                SELECT posts.post_id, topics.topic_id, topics.topic_title, topics.topic_first_post_id, topics.topic_posts_approved
                FROM " . $this->forumTable('posts') . " AS posts
                INNER JOIN " . $this->forumTable('topics') . " AS topics ON topics.topic_id = posts.topic_id
                WHERE
                    posts.post_visibility = 1 AND topics.topic_visibility = 1 AND
                    topics.forum_id NOT IN (" . implode(',', Forum::ID_OFFLIMIT) . ") AND
                    topics.topic_last_post_time < UNIX_TIMESTAMP() - 3 * 86400 AND
                    ($sqlWhere)
                ORDER BY posts.post_id DESC
                LIMIT 1
            ");

        $this->assertIsArray($arrPost, "No such post in this box's forum: $sqlWhere");
        return $arrPost;
    }


    private function getPostsPerPage() : int
    {
        return
            (int)static::getEntityManager()->getConnection()->fetchOne(
                "SELECT config_value FROM " . $this->forumTable('config') . " WHERE config_name = 'posts_per_page'"
            );
    }


    private function forumTable(string $tableName) : string { return $_ENV['APP_FORUM_DB_NAME'] . ".phpbb_$tableName"; }


    private function fetchPage(string $path) : HTMLDocument
    {
        $response =
            HttpClient::create(['verify_peer' => false, 'verify_host' => false, 'timeout' => 30])
                ->request('GET', 'https://' . $_ENV['APP_SITE_DOMAIN'] . $path);

        $this->assertSame(200, $response->getStatusCode(), "Failing path: $path");

        return HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR, 'UTF-8');
    }


    /** name or property => every value the page gives it */
    private function getMetaTags(HTMLDocument $page) : array
    {
        $arrTags = [];
        foreach($page->querySelectorAll('head meta[name], head meta[property]') as $meta) {
            $arrTags[ (string)($meta->getAttribute('name') ?? $meta->getAttribute('property')) ][] = (string)$meta->getAttribute('content');
        }

        return $arrTags;
    }


    private function getStructuredData(HTMLDocument $page) : array
    {
        $arrBlocks = [];
        foreach($page->querySelectorAll('script[type="application/ld+json"]') as $script) {
            $arrBlocks[] = json_decode((string)$script->textContent, true, 512, JSON_THROW_ON_ERROR);
        }

        return $arrBlocks;
    }
}
