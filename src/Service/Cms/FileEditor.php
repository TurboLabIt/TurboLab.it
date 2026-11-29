<?php
namespace App\Service\Cms;

use App\Entity\Cms\File as FileEntity;
use App\Entity\Cms\FileAuthor;
use App\Exception\FileLogicException;
use App\Service\Factory;
use App\Service\TextProcessor;
use App\Service\User;
use App\Trait\SaveableTrait;
use App\Trait\UploadableFileTrait;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;


class FileEditor extends File
{
    use UploadableFileTrait, SaveableTrait { save as protected traitSave; }

    protected ?string $previousFilePath = null;

    // 🔒 security-audit.md finding #1: `format` becomes an on-disk path component ("{id}.{format}") for local
    // files, so it must never carry a directory separator. This allow-list is permissive on purpose — it still
    // has to accept the label-style formats used by external "app store" files (spaces, parentheses, hyphens)
    // and compound extensions like "tar.gz". "/" and "\" are excluded by the class; ".." is rejected separately.
    const string FORMAT_ALLOWED_REGEX = '/^[a-z0-9 ().-]*$/';

    // CAB archives under a name of their own: a troubleshooting pack and a Windows update package. Their mime-type
    // says .cab, but Windows runs them (msdt.exe, wusa.exe) only with their own extension: as "title.cab" they
    // would open as an archive. An upload of one of them keeps the extension it came with
    const array CAB_FORMATS = ['diagcab', 'msu'];


    public function __construct(Factory $factory, protected TextProcessor $textProcessor)
    {
        parent::__construct($factory);
    }


    public function createFromUrl(string $url, string $title, string $format) : FileEditor
    {
        $this->enforceNotADownloadAddress($url);

        $this
            ->setExternalDownloadUrl($url)
            ->setTitle($title)
            ->setFormat($format)
            ->setAutoHash()
            ->save();

        return $this;
    }


    public function createFromUploadedFile(UploadedFile $file, ?string $title = null) : FileEditor
    {
        // general validation (from UploadableFileTrait)
        $this->validateUploadedFile($file);

        // before anything is saved: a file without extension is refused
        $format                     = $this->getUploadedFileExtension($file);
        $filenameWithoutExtension   = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $hash                       = hash_file('md5', $file->getPathname() );

        $effectiveTitle = $title !== null && trim($title) !== '' ? $title : $filenameWithoutExtension;

        $this
            ->setTitle($effectiveTitle)
            ->setFormat($format)
            ->setHash($hash)
            ->save();

        $destinationFullPath = $this->getOriginalFilePath();

        $file->move( dirname($destinationFullPath), basename($destinationFullPath) );

        return $this;
    }


    /**
     * A new version of the Download, from an uploaded file: same ID, same title, so every link to it follows.
     * The previous source (local file or external URL) is gone for good
     */
    public function replaceWithUploadedFile(UploadedFile $file) : static
    {
        $this->validateUploadedFile($file);

        // before the Download changes: a file without extension is refused
        $format = $this->getUploadedFileExtension($file);

        $hash = hash_file('md5', $file->getPathname() );
        $this->enforceSourceNotUsedElsewhere( $this->factory->createFileCollection()->loadByHash($hash) );

        $previousFilePath = $this->isLocal() ? $this->getOriginalFilePath() : null;

        // the old file is deleted below, not renamed by save()
        $this->previousFilePath = null;

        $this
            ->setExternalDownloadUrl(null)
            ->setFormat($format)
            ->setHash($hash)
            ->save();

        $newFilePath = $this->getOriginalFilePath();
        $this->assertFilePathIsWithinUploadsDir($newFilePath);

        if( !empty($previousFilePath) && $previousFilePath != $newFilePath && file_exists($previousFilePath) ) {

            $this->assertFilePathIsWithinUploadsDir($previousFilePath);
            unlink($previousFilePath);
        }

        $file->move( dirname($newFilePath), basename($newFilePath) );

        return $this;
    }


    // A new version of the Download, from an external URL: same ID and title; the format only if given
    public function replaceWithUrl(string $url, ?string $format = null) : static
    {
        $this->enforceSourceNotUsedElsewhere( $this->factory->createFileCollection()->loadByEquivalentUrl($url) );
        // another Download's address is refused just above, as a duplicate: this is its own (a redirect loop)
        $this->enforceNotADownloadAddress($url);

        // before the format changes: a local file's path is "{id}.{format}"
        $previousFilePath       = $this->isLocal() ? $this->getOriginalFilePath() : null;
        $this->previousFilePath = null;

        if( !empty($format) ) {
            $this->setFormat($format);
        }

        $this
            ->setExternalDownloadUrl($url)
            ->setAutoHash()
            ->save();

        if( !empty($previousFilePath) && file_exists($previousFilePath) ) {

            $this->assertFilePathIsWithinUploadsDir($previousFilePath);
            unlink($previousFilePath);
        }

        return $this;
    }


    // one item, one Download: the new source can't be another Download's already
    // "/scarica/123" is a Download of TurboLab.it, never the external source of one: it would redirect to itself
    protected function enforceNotADownloadAddress(string $url) : static
    {
        if( $this->factory->getFileUrlGenerator()->extractIdFromUrl( trim($url) ) !== null ) {
            throw new BadRequestHttpException(
                "Questo è l'indirizzo di un Download di TurboLab.it, non di un file esterno."
            );
        }

        return $this;
    }


    protected function enforceSourceNotUsedElsewhere(iterable $filesWithSameSource) : static
    {
        foreach($filesWithSameSource as $file) {

            if( $file->getId() != $this->getId() ) {
                throw new ConflictHttpException(
                    "Impossibile sostituire: questo elemento è già su TurboLab.it come «" . $file->getTitle() . "» ( " .
                    $file->getUrl() . " )."
                );
            }
        }

        return $this;
    }


    protected function getUploadedFileExtension(UploadedFile $file) : string
    {
        $clientExtension    = $file->getClientOriginalExtension();
        $guessedExtension   = $file->guessExtension();
        $extension          = $guessedExtension;

        // some file types, such as .ps1, have no "official" mime-type, thus are recognized as "text/plain" =>
        // this would screw the extension ==> falling back to client-provided extension
        if(
            in_array($clientExtension, ['ps1', 'service', 'bat', 'sh']) ||
            empty($extension) || in_array($extension, ['txt', 'html'])
        ) {
            $extension = $clientExtension;
        }

        // a CAB archive with a name of its own, which Windows needs to run it
        if( $extension === 'cab' && in_array(mb_strtolower($clientExtension), static::CAB_FORMATS) ) {
            $extension = $clientExtension;
        }

        // none in the name (LICENSE, hosts) and none from the content (text, HTML, a type without one): a Download
        // without format has no name on disk, "{id}.{format}". empty() as in getOriginalFileName(), so "0" too
        if( empty($extension) ) {

            $fileName = $file->getClientOriginalName();

            throw new UnprocessableEntityHttpException(
                "Il file «{$fileName}» non ha un'estensione: " . (
                    empty($guessedExtension)
                        ? "rinominalo aggiungendo quella giusta e riprova."
                        : "rinominalo, ad esempio «" . rtrim($fileName, '.') . ".{$guessedExtension}», e riprova."
                )
            );
        }

        return $extension;
    }


    public function setAutoHash() : static
    {
        $localFilePath = $this->previousFilePath ?? $this->getOriginalFilePath();

        $hash = $this->isLocal() ? hash_file('md5', $localFilePath) : md5( $this->getExternalDownloadUrl() );

        $this->entity->setHash($hash);
        return $this;
    }


    public function addAuthor(User $author) : static
    {
        $this->entity->addAuthor(
            new FileAuthor()
                ->setUser( $author->getEntity() )
        );

        return $this;
    }


    public function delete(bool $persist = true) : void
    {
        // physical file on disk (local files only; external files have no local path ➡ null)
        $filePath = $this->getOriginalFilePath();
        if( !empty($filePath) ) {

            // 🔒 never unlink outside the uploads dir, whatever the stored format (security-audit.md finding #1)
            $this->assertFilePathIsWithinUploadsDir($filePath);

            if( file_exists($filePath) ) {
                unlink($filePath);
            }
        }

        // db entity
        $em = $this->factory->getEntityManager();
        $em->remove($this->entity);

        if($persist) {
            $em->flush();
        }

        $this->clear();
    }


    public function setTitle(string $newTitle) : static
    {
        $cleanTitle = $this->textProcessor->processRawInputTitleForStorage($newTitle);
        $this->entity->setTitle($cleanTitle);
        return $this;
    }


    public function setHash(string $hash) : static
    {
        $this->entity->setHash($hash);
        return $this;
    }


    public function setFormat(string $newFormat) : static
    {
        $cleanFormat = $this->textProcessor->processRawInputTitleForStorage($newFormat);
        $cleanFormat = mb_strtolower($cleanFormat);

        // 🔒 reject anything that could turn "{id}.{format}" into a path traversal (security-audit.md finding #1)
        if(
            mb_strlen($cleanFormat) > FileEntity::FORMAT_MAX_LENGTH ||
            str_contains($cleanFormat, '..') ||
            preg_match(static::FORMAT_ALLOWED_REGEX, $cleanFormat) !== 1
        ) {
            throw new BadRequestHttpException(
                "Formato file non valido: “{$cleanFormat}”. Sono ammessi solo lettere, cifre, spazi, " .
                "parentesi tonde, punti e trattini (nessun separatore di percorso)."
            );
        }

        $this->entity->setFormat($cleanFormat);
        return $this;
    }


    public function setExternalDownloadUrl(?string $url) : static
    {
        $this->entity->setUrl($url);
        return $this;
    }


    #[\Override]
    public function clear() : static
    {
        $this->previousFilePath = null;
        return parent::clear();
    }


    #[\Override]
    public function setEntity(?FileEntity $entity = null): static
    {
        // the entity it now holds: for a null argument, a new one (File::setEntity())
        parent::setEntity($entity);
        $this->previousFilePath = empty( $this->entity->getId() ) ? null : $this->getOriginalFilePath();

        return $this;
    }


    public function save(bool $persist = true) : static
    {
        // a local file is "{id}.{format}" on disk: without one it has no name, and the Download, the page of every
        // article using it and the file maintenance fail. Checked before anything is written, whatever path set it
        // ("Modifica" included); empty() as in getOriginalFileName(), so "0" too. An external Download may have none
        if( $this->isLocal() && empty( $this->getFormat() ) ) {
            throw new BadRequestHttpException("Il formato del file è obbligatorio.");
        }

        $this->traitSave($persist);

        if( $this->isExternal() ) {
            return $this;
        }

        $previousFilePath   = $this->previousFilePath;
        $currentFilePath    = $this->getOriginalFilePath();

        if( !empty($previousFilePath) && $previousFilePath != $currentFilePath ) {

            // 🔒 never rename the upload outside the uploads dir, whatever the stored format (finding #1)
            $this->assertFilePathIsWithinUploadsDir($currentFilePath);

            rename($previousFilePath, $currentFilePath);
            $this->previousFilePath = null;
        }

        return $this;
    }


    /**
     * 🔒 Guard for the filesystem sinks (rename in save(), unlink in delete()): a last line of defence that
     * confines an on-disk file path to var/uploaded-assets/files/, so a crafted `format` can never make the app
     * write/delete outside it — independent of setFormat()'s allow-list and of PHP's mkdir() behaviour.
     * See docs/security-audit.md finding #1.
     */
    protected function assertFilePathIsWithinUploadsDir(string $filePath) : void
    {
        $uploadsDir = $this->normalizePathLexically(
            $this->projectDir->getVarDir(static::UPLOADED_FILES_FOLDER_NAME)
        );

        $target = $this->normalizePathLexically($filePath);

        if( !str_starts_with($target . DIRECTORY_SEPARATOR, $uploadsDir . DIRECTORY_SEPARATOR) ) {
            throw new FileLogicException("Blocked a file operation outside the uploads directory: $filePath");
        }
    }


    /**
     * Resolve "." and ".." purely lexically (no filesystem access, so it works for a not-yet-existing rename
     * target too). Both sides of the containment check are normalized this way and both derive from the project
     * dir, so symlinked deploy paths compare consistently without realpath().
     */
    protected function normalizePathLexically(string $path) : string
    {
        $isAbsolute = str_starts_with($path, DIRECTORY_SEPARATOR);

        $parts = [];
        foreach( explode(DIRECTORY_SEPARATOR, $path) as $segment ) {

            if( $segment === '' || $segment === '.' ) {
                continue;
            }

            if( $segment === '..' ) {
                array_pop($parts);
                continue;
            }

            $parts[] = $segment;
        }

        return ( $isAbsolute ? DIRECTORY_SEPARATOR : '' ) . implode(DIRECTORY_SEPARATOR, $parts);
    }
}
