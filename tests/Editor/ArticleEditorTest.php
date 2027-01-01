<?php
namespace App\Tests\Editor;

use App\Entity\Cms\ArticleBadge;
use App\Entity\Cms\ArticleFile;
use App\Service\Cms\ArticleEditor;
use App\Service\Cms\Badge;
use App\Service\User;
use App\Tests\BaseT;
use PHPUnit\Framework\Attributes\DataProvider;


class ArticleEditorTest extends BaseT
{
    protected static function buildEditor() : ArticleEditor
    {
        static::loginAsSystem();
        return static::getFactory()->createArticleEditor();
    }


    public static function articleEditorTestProvider() : array
    {
        return [
            [
                [
                    'test-id'               => 'test-aaa',
                    'input-title'           => <<<'END_OF_TEXTBLOCK'
                        Come mostrare un “messaggio” con ‘JS’ – <script>alert("bòòm");</script>
                        END_OF_TEXTBLOCK,
                    'input-body'            => <<<'END_OF_TEXTBLOCK'
                        Come mostrare un “messaggio” con ‘JS’ – <script>alert("bòòm");</script>
                        END_OF_TEXTBLOCK,
                    'title-stored'          => <<<'END_OF_TEXTBLOCK'
                        Come mostrare un "messaggio" con 'JS' - <script>alert("bòòm");</script>
                        END_OF_TEXTBLOCK,
                    'title-output'          => <<<'END_OF_TEXTBLOCK'
                        Come mostrare un "messaggio" con 'JS' - &lt;script&gt;alert("bòòm");&lt;/script&gt;
                        END_OF_TEXTBLOCK,
                    'abstract-stored'       => <<<'END_OF_TEXTBLOCK'
                        Come mostrare un "messaggio" con 'JS' -
                        END_OF_TEXTBLOCK,
                    'abstract-output'       => <<<'END_OF_TEXTBLOCK'
                        Come mostrare un "messaggio" con 'JS' -
                        END_OF_TEXTBLOCK,
                    'body-stored'           => <<<'END_OF_TEXTBLOCK'
                        <p>Come mostrare un "messaggio" con 'JS' - </p>
                        END_OF_TEXTBLOCK,
                    'body-output'           => <<<'END_OF_TEXTBLOCK'
                        <p>Come mostrare un "messaggio" con 'JS' - </p>
                        END_OF_TEXTBLOCK,
                    'spotlight-id'          => null
                ]
            ],
            [
                [
                    'test-id'               => 'test-bbb',
                    'input-title'           => <<<'END_OF_TEXTBLOCK'
                        Come mostrare un “messaggio&rdquo; con &lsquo;JS’ – <script>alert("b&ograve;òm");</script>
                        END_OF_TEXTBLOCK,
                    'input-body'            => <<<'END_OF_TEXTBLOCK'
                        Come mostrare un “messaggio&rdquo; con &lsquo;JS’ – <script>alert("b&ograve;òm");</script>
                        END_OF_TEXTBLOCK,
                    'title-stored'          => <<<'END_OF_TEXTBLOCK'
                        Come mostrare un "messaggio" con 'JS' - <script>alert("bòòm");</script>
                        END_OF_TEXTBLOCK,
                    'title-output'          => <<<'END_OF_TEXTBLOCK'
                        Come mostrare un "messaggio" con 'JS' - &lt;script&gt;alert("bòòm");&lt;/script&gt;
                        END_OF_TEXTBLOCK,
                    'abstract-stored'       => <<<'END_OF_TEXTBLOCK'
                        Come mostrare un "messaggio" con 'JS' -
                        END_OF_TEXTBLOCK,
                    'abstract-output'       => <<<'END_OF_TEXTBLOCK'
                        Come mostrare un "messaggio" con 'JS' -
                        END_OF_TEXTBLOCK,
                    'body-stored'           => <<<'END_OF_TEXTBLOCK'
                        <p>Come mostrare un "messaggio" con 'JS' - </p>
                        END_OF_TEXTBLOCK,
                    'body-output'           => <<<'END_OF_TEXTBLOCK'
                        <p>Come mostrare un "messaggio" con 'JS' - </p>
                        END_OF_TEXTBLOCK,
                    'spotlight-id'          => null
                ]
            ],
            [
                [
                    'test-id'               => 'test-ccc',
                    'input-title'           => <<<'END_OF_TEXTBLOCK'
                        Come mostrare un "messaggio" con 'JS' - <script>alert("bòòm");</script>
                        END_OF_TEXTBLOCK,
                    'input-body'            => <<<'END_OF_TEXTBLOCK'
                        Come mostrare un "messaggio" con 'JS' - <script>alert("bòòm");</script>
                        END_OF_TEXTBLOCK,
                    'title-stored'          => <<<'END_OF_TEXTBLOCK'
                        Come mostrare un "messaggio" con 'JS' - <script>alert("bòòm");</script>
                        END_OF_TEXTBLOCK,
                    'title-output'          => <<<'END_OF_TEXTBLOCK'
                        Come mostrare un "messaggio" con 'JS' - &lt;script&gt;alert("bòòm");&lt;/script&gt;
                        END_OF_TEXTBLOCK,
                    'abstract-stored'       => <<<'END_OF_TEXTBLOCK'
                        Come mostrare un "messaggio" con 'JS' -
                        END_OF_TEXTBLOCK,
                    'abstract-output'       => <<<'END_OF_TEXTBLOCK'
                        Come mostrare un "messaggio" con 'JS' -
                        END_OF_TEXTBLOCK,
                    'body-stored'           => <<<'END_OF_TEXTBLOCK'
                        <p>Come mostrare un "messaggio" con 'JS' - </p>
                        END_OF_TEXTBLOCK,
                    'body-output'           => <<<'END_OF_TEXTBLOCK'
                        <p>Come mostrare un "messaggio" con 'JS' - </p>
                        END_OF_TEXTBLOCK,
                    'spotlight-id'          => null
                ]
            ],
            [
                [
                    'test-id'               => 'test-ddd',
                    'input-title'           => <<<'END_OF_TEXTBLOCK'
                        O&amp;O AppBuster rimuove e reinstalla le app da Windows 10 e 11
                        END_OF_TEXTBLOCK,
                    'input-body'            => static::getTestAssetContent('article-oo-input-body.html'),
                    'title-stored'          => <<<'END_OF_TEXTBLOCK'
                        O&O AppBuster rimuove e reinstalla le app da Windows 10 e 11
                        END_OF_TEXTBLOCK,
                    'title-output'          => <<<'END_OF_TEXTBLOCK'
                        O&amp;O AppBuster rimuove e reinstalla le app da Windows 10 e 11
                        END_OF_TEXTBLOCK,
                    'abstract-stored'       => <<<'END_OF_TEXTBLOCK'
                        Le app presenti nelle versioni più recenti di Windows sono sempre di più, sono spesso criticate, apprezzate, non utilizzate (dai tradizionalisti come me), in ogni caso ormai fanno parte del sistema operativo e se proprio ne vogliamo/possiamo farne a meno, dobbiamo procedere con la loro rimozione per liberare spazio sul disco fisso. Quando la cosa va a ripetersi ad ogni reinstallazione, o grosso aggiornamento periodico, diventa necessario trovare un automatismo che ci aiuti in questa operazione. Avevamo visto alcune modalità di rimozione in un precedente articolo, oggi conosceremo O&amp;O AppBuster.
                        END_OF_TEXTBLOCK,
                    'abstract-output'       => <<<'END_OF_TEXTBLOCK'
                        Le app presenti nelle versioni più recenti di Windows sono sempre di più, sono spesso criticate, apprezzate, non utilizzate (dai tradizionalisti come me), in ogni caso ormai fanno parte del sistema operativo e se proprio ne vogliamo/possiamo farne a meno, dobbiamo procedere con la loro rimozione per liberare spazio sul disco fisso. Quando la cosa va a ripetersi ad ogni reinstallazione, o grosso aggiornamento periodico, diventa necessario trovare un automatismo che ci aiuti in questa operazione. Avevamo visto alcune modalità di rimozione in un precedente articolo, oggi conosceremo O&O AppBuster.
                        END_OF_TEXTBLOCK,
                    'body-stored'           => static::getTestAssetContent('article-oo-body-stored.html'),
                    'body-output'           => static::getTestAssetContent('article-oo-body-output.html'),
                    'spotlight-id'          => 22106
                ]
            ],
            [
                [
                    'test-id'               => 'test-eee',
                    'input-title'           => static::ARTICLE_QUALITY_TEST_STORED_TITLE,
                    'input-body'            => static::getTestAssetContent('article-quality-test-input-body.html'),
                    'title-stored'          => static::ARTICLE_QUALITY_TEST_STORED_TITLE,
                    'title-output'          => static::ARTICLE_QUALITY_TEST_OUTPUT_TITLE,
                    'abstract-stored'       => <<<'END_OF_TEXTBLOCK'
                        Questo è un articolo <em>di prova 🧪</em>, utilizzato dai test automatici per svolgere un "collaudo" dell'impianto &amp; verificare che il sistema funzioni correttamente. Questa serie di caratteri va gestita con particolare attenzione: <code>@ &amp; òàùèéì # § |!"£$%&amp;/()=?^ &lt; &gt; "double-quoted" 'single quoted' \ / | » fine</code> 🫆
                        END_OF_TEXTBLOCK,
                    'abstract-output'       => <<<'END_OF_TEXTBLOCK'
                        Questo è un articolo di prova 🧪, utilizzato dai test automatici per svolgere un "collaudo" dell'impianto & verificare che il sistema funzioni correttamente. Questa serie di caratteri va gestita con particolare attenzione: @ & òàùèéì # § |!"£$%&/()=?^ < > "double-quoted" 'single quoted' \ / | » fine 🫆
                        END_OF_TEXTBLOCK,
                    'body-stored'           => static::getTestAssetContent('article-quality-test-body-stored.html'),
                    'body-output'           => static::getTestAssetContent('article-quality-test-body-output.html'),
                    'spotlight-id'          => 9513
                ]
            ]
        ];
    }


    #[DataProvider('articleEditorTestProvider')]
    public function testArticleEditorTitle(array $arrTestData) : void
    {
        $editor =
            static::buildEditor()
                ->setTitle($arrTestData['input-title'])
                ->setBody($arrTestData['input-body']);

        $entityTitle = $editor->getEntity()->getTitle();
        $this->assertNoEntities($entityTitle);
        $this->assertSame( trim($arrTestData['title-stored']), $entityTitle );

        // getTitle() now returns the RAW title — display safety moved to Twig auto-escape on output
        // (see docs/security-audit.md #19 / raw-removal). Rendered-escaping is covered by the smoke test.
        $editorTitle = $editor->getTitle();
        $this->assertNoLegacyEntities($editorTitle);
        $this->assertSame( trim($arrTestData['title-stored']), $editorTitle);
    }


    #[DataProvider('articleEditorTestProvider')]
    public function testArticleEditorAbstract(array $arrTestData) : void
    {
        $editor =
            static::buildEditor()
                ->setTitle($arrTestData['input-title'])
                ->setBody($arrTestData['input-body'])
                // a new article is a draft: only who can edit it gets its abstract
                ->addAuthor( static::getUser(User::ID_SYSTEM) );

        $entityAbstract = $editor->getEntity()->getAbstract();
        $this->assertNoLegacyEntities($entityAbstract);
        $this->assertSame( trim($arrTestData['abstract-stored']), $entityAbstract);

        $editorAbstract = $editor->getAbstract();
        $this->assertNoLegacyEntities($editorAbstract);
        $this->assertSame( trim($arrTestData['abstract-output']), $editorAbstract);
    }


    #[DataProvider('articleEditorTestProvider')]
    public function testArticleEditorBody(array $arrTestData) : void
    {
        $editor =
            static::buildEditor()
                ->setTitle($arrTestData['input-title'])
                ->setBody($arrTestData['input-body']);

        $entityBody = $editor->getEntity()->getBody();
        $this->assertNoLegacyEntities($entityBody);
        $this->assertSame( trim($arrTestData['body-stored']), $entityBody);

        $editorBody = $editor->getBodyForDisplay();
        $this->assertNoLegacyEntities($editorBody);
        $this->assertSame( trim($arrTestData['body-output']), $editorBody);
    }


    #[DataProvider('articleEditorTestProvider')]
    public function testArticleEditorSpotlight(array $arrTestData) : void
    {
        $editor =
            static::buildEditor()
                ->setTitle($arrTestData['input-title'])
                ->setBody($arrTestData['input-body']);

        $entitySpotlightId = $editor->getEntity()->getSpotlight()?->getId();
        $this->assertSame($arrTestData['spotlight-id'], $entitySpotlightId);

        $editorSpotlightId = $editor->getSpotlight()?->getId();
        $this->assertSame($arrTestData['spotlight-id'], $editorSpotlightId);
    }


    public function testArticleEditorImageWithCacheBuster() : void
    {
        // The watermark CKEditor plugin appends ?t=<timestamp> to the image URL after the watermark
        // position is changed, to bypass the browser cache. The stored body must still resolve to
        // the real image ID and not to the cache-buster timestamp.
        $editor =
            static::buildEditor()
                ->setTitle('Cache-buster regression')
                ->setBody(
                    '<p><img src="https://dev0.turbolab.it/immagini/reg/amp-appbuster-rimuove-reinstalla-app-windows-10-11-22106.img?t=1714650000"></p>'
                );

        $this->assertSame(
            '<p><img src="==###immagine::id::22106###=="></p>',
            $editor->getEntity()->getBody()
        );

        $this->assertSame(22106, $editor->getEntity()->getSpotlight()?->getId());
    }


    public function testArticleEditorFilesAndBadgesAcceptEntities() : void
    {
        // addFile()/removeFile()/addBadge()/removeBadge() take the service or its entity, but the File/Badge entity
        // aliases weren't imported: an entity threw a TypeError. Badge junctions also matched by identity, so the
        // fresh junction removeBadge() builds never matched and nothing was removed. Nothing is saved here
        $editor = static::getArticleEditor();
        $author = static::getUser();
        $file   = static::getFile()->getEntity();
        $badge  = static::getFactory()->createBadge()->load(Badge::ID_AI)->getEntity();

        $fileIds = fn() =>
            array_map(fn(ArticleFile $junction) => $junction->getFile()->getId(), $editor->getEntity()->getFiles()->toArray());

        $badgeIds = fn() =>
            array_map(fn(ArticleBadge $junction) => $junction->getBadge()->getId(), $editor->getEntity()->getBadges()->toArray());

        $editor
            ->addFile($file, $author)
            ->addBadge($badge, $author)
            ->addBadge($badge, $author);

        $this->assertContains($file->getId(), $fileIds());

        // added twice, stored once
        $this->assertCount(1, array_keys($badgeIds(), $badge->getId()));

        $editor
            ->removeFile($file)
            ->removeBadge($badge);

        $this->assertNotContains($file->getId(), $fileIds());
        $this->assertNotContains($badge->getId(), $badgeIds());
    }
}
