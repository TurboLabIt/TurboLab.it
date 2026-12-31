<?php
namespace App\Trait;

use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;


trait UploadableFileTrait
{
    protected function validateUploadedFile(UploadedFile $file) : static
    {
        $this->enforceUploadSucceeded($file);

        if( $file->getSize() == 0 ) {
            throw new UnprocessableEntityHttpException("Il file è vuoto (zero byte): non può essere caricato");
        }

        return $this;
    }


    // to call before reading the file: PHP leaves none on disk when it refuses an upload
    public function enforceUploadSucceeded(UploadedFile $file) : static
    {
        if( $file->isValid() ) {
            return $this;
        }

        throw new UnprocessableEntityHttpException(
            $file->getError() === UPLOAD_ERR_INI_SIZE
                ? "Il file è troppo grande: il massimo è " . (int)( UploadedFile::getMaxFilesize() / 1024 ** 2 ) . " MB"
                : "Il file non è stato caricato correttamente. Riprova"
        );
    }
}
