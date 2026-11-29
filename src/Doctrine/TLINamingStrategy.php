<?php
namespace App\Doctrine;

use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use App\Repository\PhpBB\BasePhpBBRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;


class TLINamingStrategy extends UnderscoreNamingStrategy
{
    public function __construct(#[Autowire(env: 'APP_FORUM_DB_NAME')] protected string $forumDatabaseName)
        { parent::__construct(); }


    #[\Override]
    public function classToTableName(string $className) : string
    {
        // this returns "article", "article_author", "user", "topic", ...
        $tableName = parent::classToTableName($className);
        if( stripos($className, 'App\\Entity\\PhpBB\\') !== 0 ) {
            return $tableName;
        }

        // transforms to "turbolab_it_forum.phpbb_users", "turbolab_it_forum.phpbb_topics", ...
        return $this->forumDatabaseName . '.' . BasePhpBBRepository::TABLE_PREFIX . $tableName . 's';
    }
}
