<?php
namespace App\Repository\PhpBB;

use App\Repository\BaseRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\DependencyInjection\Attribute\Autowire;


abstract class BasePhpBBRepository extends BaseRepository
{
    const string TABLE_PREFIX = "phpbb_";


    public function __construct(ManagerRegistry $registry, #[Autowire(env: 'APP_FORUM_DB_NAME')] protected string $forumDatabaseName)
        { parent::__construct($registry); }


    protected function getPhpBBTableName(?string $tableName = null, bool $asAlias = true) : string
    {
        if( empty($tableName) ) {

            // this is something like: "turbolab_it_forum.phpbb_users"
            $tableName = $this->getTableName('');
            $prefixToRemoveForAlias = $this->forumDatabaseName . "." . static::TABLE_PREFIX;
            $tableAlias = substr($tableName, strlen($prefixToRemoveForAlias));
            return "$tableName AS `$tableAlias`";
        }

        if( stripos($tableName, static::TABLE_PREFIX) !== 0 ) {
            $tableName = static::TABLE_PREFIX . $tableName;
        }

        $dbName     = $this->forumDatabaseName;
        $dbDotTable = "$dbName.$tableName";

        if( !$asAlias ) {
            return $dbDotTable;
        }

        $tableAlias = substr($tableName, strlen(static::TABLE_PREFIX));
        return "$dbDotTable AS `$tableAlias`";
    }
}
