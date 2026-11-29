<?php
namespace App\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\TableEditor;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\ToolEvents;


#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
class IgnorePhpBBForeignKeysSchemaListener
{
    public function postGenerateSchema(GenerateSchemaEventArgs $args) : void
    {
        $schema         = $args->getSchema();
        $schemaEditor   = $schema->edit();

        foreach($schema->getTables() as $table) {

            $arrForeignKeys = $table->getForeignKeys();
            $arrToKeep      =
                array_filter($arrForeignKeys, fn(ForeignKeyConstraint $foreignKey) =>
                    !str_contains($foreignKey->getReferencedTableName()->toString(), 'phpbb_')
                );

            if( count($arrToKeep) === count($arrForeignKeys) ) {
                continue;
            }

            $schemaEditor->modifyTable($table->getObjectName(), function(TableEditor $tableEditor) use ($table, $arrToKeep) {

                $tableEditor->setForeignKeyConstraints(...array_values($arrToKeep));

                // DBAL backs each foreign key with an index: Table::edit() leaves those out and rebuilds them for the
                // keys left, so the index of a dropped key goes back in (the database has it: schema:update would drop it)
                foreach( array_diff_key($table->getIndexes(), $tableEditor->create()->getIndexes()) as $index ) {
                    $tableEditor->addIndex($index);
                }
            });
        }

        $args->setSchema( $schemaEditor->create() );
    }
}
