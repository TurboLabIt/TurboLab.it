<?php
namespace App\Tests\Editor;

use App\Command\TagAggregatorCommand;
use App\Entity\Cms\ArticleTag;
use App\Enum\ArticleFormat;
use App\Service\Cms\ArticleEditor;
use App\Service\Cms\Tag;
use App\Tests\BaseT;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;


/**
 * A replaced tag (tag.replacement_id, assigned nightly by TagAggregatorCommand) 301s to its replacement, so it must
 * never be assigned to an article. autotag() always swapped it, but the tag editor didn't: the search offered it as-is
 * when the term matched mid-title ("installazion" listed "disinstallazioni"), and set-tags stored whatever it got.
 * An article tagged that way failed TagTest::testOpenLatestArticlesTags until the nightly aggregator re-pointed it,
 * putting the replacement in the replaced tag's place among the article's tags since 2026-11-29.
 *
 * Nothing is saved: every change stays in memory and is discarded with the kernel, or, for TagAggregator, in a
 * transaction rolled back after the test, so no other process ever sees an article tagged with a replaced tag.
 * TagAggregator runs in this class only: in another one it could meet this run in another ParaTest worker, and a
 * command finding its own lock taken fails.
 *
 * @see \App\ServiceCollection\Cms\TagCollection::loadBySearchTagOrCreate()
 * @see \App\Service\Cms\ArticleEditor::setTags()
 * @see \App\Service\Cms\TagEditor::setReplacement()
 * @see \App\Command\TagAggregatorCommand::BAD_TAGS
 */
class TagReplacementTest extends BaseT
{
    // replaced by Tag::ID_UNINSTALL in TagAggregatorCommand::BAD_TAGS
    const string REPLACED_TAG_TITLE = 'disinstallazioni';

    // the articles a test built: the search index isn't in the transaction, so their documents go in tearDown()
    private array $arrArticlesToUnindex = [];


    // so it's not in the sitemap: TagRepository::findForSitemap()
    public function testAReplacedTagsPageRedirectsToItsReplacement() : void
    {
        $this->expectRedirect( $this->getReplacedTag()->getUrl(), static::getTag(Tag::ID_UNINSTALL)->getUrl() );
    }


    public static function searchTermProvider() : array
    {
        return [
            // mid-title matches: these listed the replaced tags as-is
            ['installazion'], ['install'], ['stallazioni'],
            // perfect and prefix matches
            ['disinstallazioni'], ['disinstall'],
        ];
    }


    #[DataProvider('searchTermProvider')]
    public function testSearchNeverOffersAReplacedTag(string $term) : void
    {
        $this->getReplacedTag();

        $tags = static::getFactory()->createTagCollection()->loadBySearchTagOrCreate($term);

        $arrOfferedIds = [];
        foreach($tags as $tag) {

            $this->assertNull($tag->getReplacement(), "Replaced tag ##" . $tag->getId() . "## offered for ##$term##");
            $arrOfferedIds[] = $tag->getId();
        }

        $this->assertContains(Tag::ID_UNINSTALL, $arrOfferedIds, "The replacement isn't offered for ##$term##");
    }


    public function testSetTagsAssignsTheReplacementInstead() : void
    {
        $replacedTag    = $this->getReplacedTag();
        $articleEditor  = static::getArticleEditor();

        $articleEditor->setTags([$replacedTag, static::getTag(Tag::ID_WINDOWS)], static::getUser());

        $this->assertTagIds([Tag::ID_UNINSTALL, Tag::ID_WINDOWS], $articleEditor);
    }


    public function testSetTagsDoesNotDuplicateTheReplacement() : void
    {
        $replacedTag    = $this->getReplacedTag();
        $articleEditor  = static::getArticleEditor();

        $articleEditor->setTags([
            $replacedTag, static::getTag(Tag::ID_UNINSTALL), static::getTag(Tag::ID_WINDOWS)
        ], static::getUser());

        $this->assertTagIds([Tag::ID_UNINSTALL, Tag::ID_WINDOWS], $articleEditor);
    }


    public function testSetTagsDropsAReplacedTagTheArticleAlreadyHas() : void
    {
        $replacedTag    = $this->getReplacedTag();
        $articleEditor  = static::getArticleEditor();

        // tagged before this fix: the tag modal lists it, and sends it back on save
        $articleEditor->getEntity()->addTag(
            new ArticleTag()
                ->setTag( $replacedTag->getEntity() )
                ->setUser( static::getUser()->getEntity() )
        );

        $articleEditor->setTags([$replacedTag, static::getTag(Tag::ID_WINDOWS)], static::getUser());

        $this->assertTagIds([Tag::ID_UNINSTALL, Tag::ID_WINDOWS], $articleEditor);
    }


    /** --dry-run since 2026-11-29: before, the only way to see what a run would change was to run it */
    public function testTheAggregatorDryRunWritesNothingAndTheRealRunMovesTheArticles() : void
    {
        $replacedTag    = $this->getReplacedTag();
        $replacement    = static::getTag(Tag::ID_UNINSTALL);

        $connection = static::getEntityManager()->getConnection();
        $connection->beginTransaction();

        // what the nightly run repairs: articles tagged with the replaced tag (one has the replacement too), and the
        // replaced tag no longer pointing to its replacement
        $arrArticleIds = [
            $this->createArticleTaggedWith([$replacedTag]),
            $this->createArticleTaggedWith([$replacedTag, $replacement])
        ];

        $connection->update('tag', ['replacement_id' => null], ['id' => $replacedTag->getId()]);

        // as on a run of the command: nothing loaded yet
        static::getEntityManager()->clear();

        $arrBefore  = $this->describeWhatTheAggregatorWrites();
        $output     = $this->runTagAggregator(['--dry-run' => true]);
        $this->assertSame($arrBefore, $this->describeWhatTheAggregatorWrites(), "A dry run must write nothing");

        $this->assertMatchesRegularExpression(
            '/^\|\s*' . $replacedTag->getId() . '\s*\|\s*' . preg_quote($replacedTag->getTitle(), '/') . '\s*\|\s*\|\s*' .
                Tag::ID_UNINSTALL . '\s*\|[^|]+\|\s*2\s*\|$/m',
            $output, "A dry run must report the tag, the replacement it would get and the 2 articles that would move"
        );

        $this->runTagAggregator();

        $this->assertSame(
            Tag::ID_UNINSTALL,
            (int)$connection->fetchOne('SELECT replacement_id FROM tag WHERE id = ?', [$replacedTag->getId()]),
            "The run must point the tag to its replacement"
        );

        foreach($arrArticleIds as $articleId) {

            $this->assertSame(
                [Tag::ID_UNINSTALL],
                array_map(intval(...), $connection->fetchFirstColumn("SELECT tag_id FROM article_tag WHERE article_id = ?", [$articleId])),
                "The run must move article $articleId to the replacement, once"
            );
        }
    }


    /**
     * Article::getTags() lists the tags by their own ranking first (the higher first), then, among tags of the same
     * ranking, by the ranking of their link to the article (the higher first): the first one is the top tag, the one
     * in the article's URL. setReplacement() copied the replaced link's ranking onto the new link, but Article::addTag()
     * gives every link it adds the article's highest ranking (since a66c6ea, 2025-07-24): the replacement went ahead of
     * every tag of its own ranking, often as the top tag, and the article moved to another URL
     */
    public function testTheReplacementTakesThePlaceOfTheTagItReplaces() : void
    {
        $replacedTag    = $this->getReplacedTag();
        $replacement    = static::getTag(Tag::ID_UNINSTALL);

        $this->assertLessThan(
            $replacement->getRanking(), $replacedTag->getRanking(),
            "Fixture: ##" . static::REPLACED_TAG_TITLE . "## must rank below its replacement, so that it's never the top tag here"
        );

        $connection = static::getEntityManager()->getConnection();
        $connection->beginTransaction();

        // two tags of the replacement's own ranking, so that the order between them and the replacement depends only on
        // the ranking of their links, whatever the ranking of real tags
        $tagLinkedFirst = $this->createTagRankedAs($replacement);
        $tagLinkedLast  = $this->createTagRankedAs($replacement);

        // each article is tagged in this order, so its links rank 1, 2, 3...: the expected tags are listed as getTags()
        // lists them, the higher ranking first
        $arrExpectedTagIdsByArticleId = [
            // the replacement takes the ranking of the link it replaces, between the other two
            $this->createArticleTaggedWith([$tagLinkedFirst, $replacedTag, $tagLinkedLast]) =>
                [$tagLinkedLast->getId(), Tag::ID_UNINSTALL, $tagLinkedFirst->getId()],
            // an article that already has the replacement keeps its link as it is, whether the replaced one ranked higher...
            $this->createArticleTaggedWith([$replacement, $tagLinkedFirst, $replacedTag]) =>
                [$tagLinkedFirst->getId(), Tag::ID_UNINSTALL],
            // ... or lower
            $this->createArticleTaggedWith([$tagLinkedFirst, $replacedTag, $tagLinkedLast, $replacement]) =>
                [Tag::ID_UNINSTALL, $tagLinkedLast->getId(), $tagLinkedFirst->getId()]
        ];

        $connection->update('tag', ['replacement_id' => null], ['id' => $replacedTag->getId()]);
        static::getEntityManager()->clear();

        $arrUrlsBefore = [];
        foreach( array_keys($arrExpectedTagIdsByArticleId) as $articleId ) {
            $arrUrlsBefore[$articleId] = static::getArticle($articleId)->getUrl();
        }

        $this->runTagAggregator();
        static::getEntityManager()->clear();

        foreach($arrExpectedTagIdsByArticleId as $articleId => $arrExpectedTagIds) {

            $article = static::getArticle($articleId);

            $this->assertSame(
                $arrExpectedTagIds, array_keys( $article->getTags() ),
                "Article $articleId: the replacement must take the place of the link it replaces, or keep its own"
            );

            // ranked below the others, the replaced tag was never the top tag: the top tag, and with it the URL, stays
            $this->assertSame($arrUrlsBefore[$articleId], $article->getUrl(), "Article $articleId must keep its URL");
        }
    }


    #[\Override]
    protected function tearDown() : void
    {
        $connection = static::getEntityManager()->getConnection();

        while( $connection->isTransactionActive() ) {
            $connection->rollBack();
        }

        static::unindexArticles($this->arrArticlesToUnindex);
        $this->arrArticlesToUnindex = [];

        parent::tearDown();
    }


    protected function getReplacedTag() : Tag
    {
        $tag = static::getFactory()->createTag()->loadByTitle(static::REPLACED_TAG_TITLE);

        $this->assertSame(
            Tag::ID_UNINSTALL, $tag->getReplacement()?->getId(),
            "Fixture: ##" . static::REPLACED_TAG_TITLE . "## is no longer replaced by ##" . Tag::ID_UNINSTALL . "##"
        );

        return $tag;
    }


    protected function assertTagIds(array $arrExpectedIds, ArticleEditor $articleEditor) : void
        { $this->assertArraysHaveIdenticalValuesIgnoringOrder($arrExpectedIds, array_keys( $articleEditor->getTags() )); }


    // ArticleEditor::addTag() takes a replaced tag as it is, unlike setTags()
    protected function createArticleTaggedWith(array $arrTags) : int
    {
        $author = static::getUser();

        $article =
            static::getFactory()->createArticleEditor()
                ->setTitle( uniqid('tli-test-tag-aggregator-') )
                ->setFormat(ArticleFormat::ARTICLE)
                ->addAuthor($author);

        foreach($arrTags as $tag) {
            $article->addTag($tag, $author);
        }

        // before the save: the search index takes it then, outside the transaction
        $this->arrArticlesToUnindex[] = $article->getEntity();

        return $article->save()->getId();
    }


    protected function createTagRankedAs(Tag $tag) : Tag
    {
        $newTag = static::getFactory()->createTagEditor()->setTitle( uniqid('tli-test-tag-ranking-') );
        $newTag->getEntity()->setRanking( $tag->getRanking() );

        return $newTag->save();
    }


    /**
     * The rows TagAggregator can write: tags, their links to articles, and the articles (updated_at moves with any change
     * Doctrine makes to one). Read in the test's transaction, they don't show what other processes write meanwhile
     */
    protected function describeWhatTheAggregatorWrites() : array
    {
        $connection = static::getEntityManager()->getConnection();

        return [
            'tag'           => md5( serialize( $connection->fetchAllNumeric('SELECT * FROM tag ORDER BY id') ) ),
            'article_tag'   => md5( serialize( $connection->fetchAllNumeric('SELECT * FROM article_tag ORDER BY id') ) ),
            'article'       => md5( serialize( $connection->fetchAllNumeric('SELECT id, updated_at FROM article ORDER BY id') ) )
        ];
    }


    protected function runTagAggregator(array $arrOptions = []) : string
    {
        $output = new BufferedOutput();
        $result = static::getService(TagAggregatorCommand::class)->run(new ArrayInput($arrOptions), $output);
        $text   = $output->fetch();

        $this->assertSame(TagAggregatorCommand::SUCCESS, $result, $text);
        return $text;
    }
}
