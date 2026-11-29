<?php
namespace App\Tests\Editor;

use App\Entity\Cms\File as FileEntity;
use App\Exception\FileLogicException;
use App\Tests\BaseT;


/**
 * setEntity(null) means "a new, empty Download", as File::setEntity() does it. FileEditor's override read the ID of
 * its argument instead of the entity it ends up with: "Call to a member function getId() on null".
 *
 * @see \App\Service\Cms\FileEditor::setEntity()
 */
class FileEditorSetEntityTest extends BaseT
{
    // 👀 https://turbolab.it/scarica/1: local, so loading it remembers its path on disk
    const int ID_LOCAL_FILE = 1;


    public function testSetEntityNullGivesAnEmptyEditor() : void
    {
        $editor = static::getFactory()->createFileEditor()->load(self::ID_LOCAL_FILE);

        $editor->setEntity();

        $this->assertInstanceOf(FileEntity::class, $editor->getEntity());
        $this->assertNull($editor->getId());
        $this->assertNull($editor->getTitle());

        // the path of the Download loaded before is gone too: hashing has no file to read, instead of reading its one
        $this->expectException(FileLogicException::class);
        $editor->setAutoHash();
    }
}
