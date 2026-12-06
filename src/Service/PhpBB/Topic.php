<?php
namespace App\Service\PhpBB;

use App\Entity\PhpBB\Topic as TopicEntity;
use App\Exception\TopicDeleteException;
use App\Repository\PhpBB\TopicRepository;
use App\Service\BaseServiceEntity;
use App\Service\Factory;
use App\Service\HtmlProcessorBase;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\HttpClient\HttpClient;


class Topic extends BaseServiceEntity
{
    const string ENTITY_CLASS = TopicEntity::class;

    // 👀 https://turbolab.it/forum/viewtopic.php?t=2676
    const int ID_NEWSLETTER_COMMENTS    = 2676;
    const int TITLE_MAX_LENGTH_FRONTEND = 120;

    #[\Override]
    protected ?TopicEntity $entity = null;


    public function __construct(protected Factory $factory) { $this->clear(); }


    #[\Override]
    public function getTitle() : ?string
    {
        // this returns: Commenti a &quot;Ricevere &quot;TurboLab.it&quot; via email: Come dis/iscriversi dalla newsletter&quot;
        $text = parent::getTitle();
        return HtmlProcessorBase::decode($text);
    }


    public static function buildCommentsTitle(string $title, ?int $id = null) : string
    {
        $title = HtmlProcessorBase::decode($title);
        $titleLength = mb_strlen($title);

        $maxTitleLength = static::TITLE_MAX_LENGTH_FRONTEND - 20;
        $maxTitleLength -= empty($id) ? 0 : ( mb_strlen(" (#$id)") );

        $processedTitle =
            $titleLength <= ($maxTitleLength+3) ? $title
                : (mb_substr($title, 0, $maxTitleLength - 3) . '...');

        $postTitle = "Commenti a \"$processedTitle\"";

        if( !empty($id) ) {
            $postTitle .= " (#$id)";
        }

        return $postTitle;
    }


    public static function encodeTextAsTitle(string $postTitle) : string
    {
        $postTitleDecoded = HtmlProcessorBase::decode($postTitle);

        // phpBB come salva l'HTML a database? https://turbolab.it/forum/viewtopic.php?t=13553
        $postTitleEncoded = htmlspecialchars($postTitleDecoded, ENT_COMPAT, 'UTF-8');

        // encode emojis and 4-byte characters to HTML entities
        $postTitleEncoded = mb_encode_numericentity($postTitleEncoded, [0x10000, 0x10FFFF, 0, 0xFFFFFF], 'UTF-8');

        return trim($postTitleEncoded);
    }


    //<editor-fold defaultstate="collapsed" desc="*** 🗄️ Database ORM entity ***">
    #[\Override]
    public function getRepository() : TopicRepository
    {
        return $this->factory->getEntityManager()->getRepository(TopicEntity::class);
    }

    public function setEntity(?TopicEntity $entity = null) : static
    {
        $this->entity = $entity ?? new (static::ENTITY_CLASS)();
        return $this;
    }

    public function getEntity() : ?TopicEntity { return $this->entity ?? null; }
    //</editor-fold>


    //<editor-fold defaultstate="collapsed" desc="*** 🕸️ URL ***">
    public function getUrl(int $urlType = UrlGeneratorInterface::ABSOLUTE_URL) : string
        { return $this->factory->getForumUrlGenerator()->generateTopicViewUrl($this, $urlType); }

    public function getCanonicalUrl(int $urlType = UrlGeneratorInterface::ABSOLUTE_URL) : string
        { return $this->factory->getForumUrlGenerator()->generateTopicCanonicalUrl($this, $urlType); }

    public function getReplyUrl(int $urlType = UrlGeneratorInterface::ABSOLUTE_URL) : string
        { return $this->factory->getForumUrlGenerator()->generateTopicReplyUrl($this, $urlType); }

    public function getCommentsAjaxLoadingUrl(int $urlType = UrlGeneratorInterface::ABSOLUTE_URL) : ?string
        { return $this->factory->getForumUrlGenerator()->generateCommentsAjaxLoadingUrl($this, $urlType); }
    //</editor-fold>


    public function getLastPostDateTime() : DateTimeImmutable
    {
        return
            DateTimeImmutable::createFromTimestamp( $this->entity->getLastPostTime() )
                ->setTimezone(new DateTimeZone('Europe/Rome'));
    }


    public function delete() : bool
    {
        $deleteTopicEndpoint =
            $this->factory->getUrlGenerator()
                ->generate('app_home', [], UrlGeneratorInterface::ABSOLUTE_URL) . 'comments-topic-delete/';

        $response =
            HttpClient::create()->request(Request::METHOD_DELETE, $deleteTopicEndpoint, [
                'verify_peer' => false,
                'verify_host' => false,
                'query' => ['topic-id' => $this->getId()],
            ]);


        try {

            $response->getContent();

        } catch(Exception $ex) {

            $message = $response->getContent(false);

            if( !empty($message) ) { $message .= " 🦠 "; }

            $message .= $ex->getMessage();

            throw new TopicDeleteException($message, $ex->getCode(), $ex);
        }

        return true;
    }


    public function getFirstPostId() : ?int { return $this->entity->getFirstPostId(); }

    public function getPostNum() : ?int { return $this->entity->getPostNum(); }
}
