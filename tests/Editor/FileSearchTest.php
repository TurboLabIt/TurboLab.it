<?php
namespace App\Tests\Editor;

use App\Entity\Cms\File as FileEntity;
use App\Service\Cms\FileEditor;
use App\Tests\BaseT;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;


/**
 * The "Aggiungi un Download" search (docs/downloadable-files.md): text finds a Download by its title or its URL,
 * accented letters included, and a Download's own address ("/scarica/123", its ID, the absolute URL) finds that
 * Download. That address is never an external source: it would make a Download that redirects to another one.
 *
 * @see \App\ServiceCollection\Cms\FileCollection::loadSerp()
 * @see \App\ServiceCollection\Cms\FileCollection::loadByEquivalentUrl()
 * @see \App\Repository\Cms\FileRepository::getSerpByFulltext()
 */
class FileSearchTest extends BaseT
{
    private const string FIXTURE_TITLE_PREFIX = 'tli-test-file-search-';

    private const string REFUSED_MESSAGE = "Questo è l'indirizzo di un Download di TurboLab.it, non di un file esterno.";

    private ?int $fileId = null;


    public function testFoundByAWordOfItsUrl() : void
    {
        $urlWord = uniqid('urlword');
        $file    = $this->createExternalFile( uniqid(self::FIXTURE_TITLE_PREFIX), "https://example.com/$urlWord/setup.exe" );

        $this->assertArrayHasKey( $file->getId(), $this->search($urlWord), "A word only in the URL must find it" );
    }


    public function testAccentedLettersAreKept() : void
    {
        // stripping "é" turned the term into "perchtli…", a word nothing contains
        $accentedWord   = uniqid('perchétli');
        $file           = $this->createExternalFile( self::FIXTURE_TITLE_PREFIX . $accentedWord, 'https://example.com/' . uniqid() . '.zip' );

        $this->assertArrayHasKey( $file->getId(), $this->search($accentedWord) );
    }


    public function testPunctuationSplitsWords() : void
    {
        $word1  = uniqid('first');
        $word2  = uniqid('second');
        $file   = $this->createExternalFile( self::FIXTURE_TITLE_PREFIX . "$word1 $word2", 'https://example.com/' . uniqid() . '.zip' );

        // "youtube-dl" used to become "youtubedl"
        $this->assertArrayHasKey( $file->getId(), $this->search("$word1-$word2") );
    }


    // a link to a project's download page has no format, and it's still a Download to find and reuse
    public function testFoundWithoutAFormat() : void
    {
        $file = $this->createExternalFile( uniqid(self::FIXTURE_TITLE_PREFIX), 'https://example.com/' . uniqid() . '/' );

        static::getEntityManager()->getConnection()->executeStatement(
            "UPDATE file SET format = '' WHERE id = :id", ['id' => $file->getId()]
        );

        $this->assertArrayHasKey( $file->getId(), $this->search( $file->getTitle() ) );
    }


    public function testFoundByItsIdOrItsAddress() : void
    {
        $file   = $this->createExternalFile( uniqid(self::FIXTURE_TITLE_PREFIX), 'https://example.com/' . uniqid() . '.zip' );
        $fileId = $file->getId();

        foreach([ (string)$fileId, "/scarica/$fileId", $file->getUrl() ] as $term) {

            $results = $this->search($term);
            $this->assertSame( $fileId, array_key_first($results), "«{$term}» must find the Download, first" );
        }

        $matches = static::getFactory()->createFileCollection()->loadByEquivalentUrl( $file->getUrl() );
        $this->assertSame( [$fileId], array_map(fn($match) => $match->getId(), iterator_to_array($matches, false) ),
            "Its address pasted in the modal must be that Download («Usa questo»), not a new external one" );
    }


    public function testFoundByItsAddressHoweverItIsWritten() : void
    {
        $file   = $this->createExternalFile( uniqid(self::FIXTURE_TITLE_PREFIX), 'https://example.com/' . uniqid() . '.zip' );
        $fileId = $file->getId();

        foreach( self::addressSpellings($fileId) as $address ) {

            $this->assertSame( $fileId, array_key_first( $this->search($address) ), "«{$address}» must find the Download, first" );

            $matches = static::getFactory()->createFileCollection()->loadByEquivalentUrl($address);
            $this->assertSame( [$fileId], array_map(fn($match) => $match->getId(), iterator_to_array($matches, false) ),
                "«{$address}» pasted in the modal must be that Download («Usa questo»), not a new external one" );
        }
    }


    public function testItsAddressIsNeverAnExternalSource() : void
    {
        $file       = $this->createExternalFile( uniqid(self::FIXTURE_TITLE_PREFIX), 'https://example.com/' . uniqid() . '.zip' );
        $ownUrl     = $file->getUrl();
        $missingUrl = str_replace("/scarica/{$file->getId()}", '/scarica/' . PHP_INT_MAX, $ownUrl);

        $this->assertRefused(
            fn() => static::getFactory()->createFileEditor()
                ->createFromUrl($missingUrl, uniqid(self::FIXTURE_TITLE_PREFIX), 'zip'),
            "A Download's address must not become a new external Download"
        );

        $this->assertRefused(
            fn() => $this->reload( $file->getId() )->replaceWithUrl($ownUrl),
            "A Download replaced with its own address would redirect to itself"
        );
    }


    // "www." and capitals in the host, a "/" at the end or repeated, a "." segment: each one used to get through
    public function testItsAddressIsNeverAnExternalSourceHoweverItIsWritten() : void
    {
        $file = $this->createExternalFile( uniqid(self::FIXTURE_TITLE_PREFIX), 'https://example.com/' . uniqid() . '.zip' );

        foreach( self::addressSpellings(PHP_INT_MAX) as $missingAddress ) {

            $this->assertRefused(
                fn() => static::getFactory()->createFileEditor()
                    ->createFromUrl($missingAddress, uniqid(self::FIXTURE_TITLE_PREFIX), 'zip'),
                "«{$missingAddress}» must not become a new external Download"
            );
        }

        foreach( self::addressSpellings( $file->getId() ) as $ownAddress ) {

            $this->assertRefused(
                fn() => $this->reload( $file->getId() )->replaceWithUrl($ownAddress),
                "A Download replaced with its own address («{$ownAddress}») would redirect to itself"
            );
        }

        $this->assertStringStartsWith( 'https://example.com/', $this->reload( $file->getId() )->getExternalDownloadUrl(),
            "A refused replacement changes nothing" );
    }


    public function testMagnetAndEd2kAreNotDownloadAddresses() : void
    {
        $generator = static::getFactory()->getFileUrlGenerator();

        $this->assertNull( $generator->extractIdFromUrl('magnet:?xt=urn:btih:c7f67b2aa427fb27d8869750d1e12b6858aaaf61') );
        $this->assertNull( $generator->extractIdFromUrl('ed2k://|file|ubuntu.iso|2785017856|C82633642AF72E8426A954F613794846|/') );
    }


    #[\Override]
    protected function tearDown() : void
    {
        if( !empty($this->fileId) ) {

            static::loginAsSystem();
            $em     = static::getEntityManager();
            $entity = $em->find(FileEntity::class, $this->fileId);

            if( $entity !== null ) {
                $em->remove($entity);
                $em->flush();
            }
        }

        $this->fileId = null;
        parent::tearDown();
    }


    //<editor-fold defaultstate="collapsed" desc="*** 🧰 fixtures ***">
    private function createExternalFile(string $title, string $url) : FileEditor
    {
        static::loginAsSystem();

        $file = static::getFactory()->createFileEditor()->createFromUrl($url, $title, 'zip');
        $this->fileId = $file->getId();

        return $this->reload($this->fileId);
    }


    private function assertRefused(callable $fxAction, string $message) : void
    {
        $exception = null;
        try { $fxAction(); } catch(BadRequestHttpException $ex) { $exception = $ex; }

        $this->assertInstanceOf(BadRequestHttpException::class, $exception, $message);
        $this->assertSame( self::REFUSED_MESSAGE, $exception->getMessage(), $message );
    }


    // the same address however it's written: the site answers them all, but "//scarica/123" (a 404)
    private static function addressSpellings(int $fileId) : array
    {
        return [
            "https://www.turbolab.it/scarica/$fileId",
            "https://TurboLab.it/scarica/$fileId",
            "https://turbolab.it/scarica/$fileId/",
            "https://turbolab.it/./scarica/$fileId",
            "https://turbolab.it//scarica/$fileId",
            "/scarica/$fileId/",
        ];
    }


    /** The IDs found, in the order shown */
    private function search(string $term) : array
    {
        $arrIds = [];
        foreach( static::getFactory()->createFileCollection()->loadSerp($term) as $file ) {
            $arrIds[ $file->getId() ] = $file->getId();
        }

        return $arrIds;
    }


    private function reload(int $fileId) : FileEditor
    {
        static::getEntityManager()->clear();
        return static::getFactory()->createFileEditor()->load($fileId);
    }
    //</editor-fold>
}
