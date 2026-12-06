<?php
namespace App\Service\Cms;

use App\Entity\Cms\ArticleAuthor;
use App\Entity\Cms\ArticleBadge;
use App\Entity\Cms\ArticleFile;
use App\Entity\Cms\ArticleImage;
use App\Entity\Cms\ArticleTag;
use App\Entity\Cms\Tag as TagEntity;
use App\Entity\Cms\Image as ImageEntity;
use App\Entity\Cms\File as FileEntity;
use App\Entity\Cms\Badge as BadgeEntity;
use App\Entity\PhpBB\Forum;
use App\Enum\ArticleFormat;
use App\Enum\CommentsTopicNeedsUpdate;
use App\Enum\PublishingStatus;
use App\Exception\TopicHasRepliesException;
use App\Service\Factory;
use App\Service\PhpBB\Topic;
use App\Entity\PhpBB\Topic as TopicEntity;
use App\Service\TextProcessor;
use App\Service\User;
use DateTimeImmutable;
use Exception;


class ArticleEditor extends Article
{
    public function __construct(Factory $factory, protected TextProcessor $textProcessor)
    {
        parent::__construct($factory);
    }

    //<editor-fold defaultstate="collapsed" desc="*** 🏗️ Loaders for existing articles ***">
    public function loadExistingNewsletterOnTheWeb() : static
    {
        $this->clear();

        $articleEntity = $this->getRepository()->findExistingNewsletterOnTheWeb();
        $this->setEntity($articleEntity);

        return $this;
    }


    public function loadExistingChristmas() : static
    {
        $this->clear();

        $articleEntity = $this->getRepository()->findExistingChristmas();
        $this->setEntity($articleEntity);

        return $this;
    }


    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 📜 Title and Body ***">
    public function setTitle(string $newTitle) : static
    {
        $cleanTitle = $this->textProcessor->processRawInputTitleForStorage($newTitle);
        $this->entity->setTitle($cleanTitle);
        return $this;
    }


    public function setBody(string $body) : static
    {
        $cleanBody = $this->textProcessor->processRawInputBodyForStorage($body, $this->isAllowExtendedHtml());
        $this->entity->setBody($cleanBody);

        $spotlightId = $this->textProcessor->getSpotlightId();
        if( empty($spotlightId) ) {

            $this->entity->setSpotlight(null);

        } else {

            try {
                $spotlight = $this->factory->createImage()->load($spotlightId)->getEntity();
                $this->entity->setSpotlight($spotlight);

            } catch(Exception) {
                $this->entity->setSpotlight(null);
            }
        }

        $abstract = $this->textProcessor->getAbstract();
        $this->entity->setAbstract($abstract);

        //
        $fileIdsInBody  = $this->textProcessor->getFileIds();
        $currentFiles   = $this->getFiles();
        $missingFileIds = array_diff($fileIdsInBody, array_keys($currentFiles));

        if( empty($missingFileIds) ) {
            return $this;
        }

        $this->addFiles(
            $this->factory->createFileCollection()->load($missingFileIds),
            $this->factory->getCurrentUserAsAuthor()
        );

        return $this;
    }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** ℹ️ Attributes ***">
    public function setFormat(ArticleFormat $format) : static
    {
        $this->entity->setFormat($format);
        return $this;
    }


    public function setArchived(bool $archived) : static
    {
        $this->entity->setArchived($archived);
        return $this;
    }


    public function excludeFromPeriodicUpdateList(bool $exclude = true) : static
    {
        $this->entity->excludeFromPeriodicUpdateList($exclude);
        return $this;
    }


    public function setCommentsTopic(Topic $topic) : static
    {
        $this->entity->setCommentsTopic( $topic->getEntity() );
        return $this;
    }


    public function setPublishedAt(?DateTimeImmutable $publishedAt) : static
    {
        $this->entity->setPublishedAt($publishedAt);
        return $this;
    }


    public function setPublishingStatus(PublishingStatus $status) : static
    {
        $this->entity->setPublishingStatus($status);
        return $this;
    }


    public function setCommentsTopicNeedsUpdate(CommentsTopicNeedsUpdate $status) : static
    {
        $this->entity->setCommentsTopicNeedsUpdate($status);
        return $this;
    }


    public function allowExtendedHtml(bool $allow = true) : static
    {
        $this->entity->allowExtendedHtml($allow);
        return $this;
    }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 👥 Authors ***">
    public function addAuthor(User $author) : static
    {
        // invalidate the cached author list
        $this->arrAuthors = null;

        $this->entity->addAuthor(
            new ArticleAuthor()
                ->setArticle($this->entity)
                ->setUser( $author->getEntity() )
        );

        return $this;
    }


    public function setAuthors(iterable $newAuthors, User $author) : static
    {
        // invalidate the cached author list
        $this->arrAuthors = null;

        $oldAuthorJunctions = $this->entity->getAuthors()->getValues();
        foreach($oldAuthorJunctions as $junction) {
            $this->entity->removeAuthor($junction);
        }

        $oldAuthorJunctionByAuthorId = [];
        foreach($oldAuthorJunctions as $junction) {

            $authorId = $junction->getUser()->getId();
            $oldAuthorJunctionByAuthorId[$authorId] = $junction;
        }

        foreach($newAuthors as $user) {

            $userId = $user->getId();
            $existingAuthorJunction = $oldAuthorJunctionByAuthorId[$userId] ?? null;

            if( empty($existingAuthorJunction) ) {

                $this->addAuthor($user);

            } else {

                $this->entity->addAuthor($existingAuthorJunction);
            }
        }

        return $this;
    }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 🏷️ Tags ***">
    public function addTag(Tag|TagEntity $tag, User $author) : static
    {
        $tagToAdd = $tag instanceof Tag ? $tag->getEntity() : $tag;

        $this->entity->addTag(
            new ArticleTag()
                ->setTag($tagToAdd)
                ->setUser( $author->getEntity() )
        );

        return $this;
    }


    public function setTags(iterable $newTags, User $author) : static
    {
        // invalidate the cached tag list
        $this->arrTags = null;

        $oldTagJunctions = $this->entity->getTags()->getValues();
        foreach($oldTagJunctions as $junction) {
            $this->entity->removeTag($junction);
        }

        $oldTagJunctionByTagId = [];
        foreach($oldTagJunctions as $junction) {

            $tagId = $junction->getTag()->getId();
            $oldTagJunctionByTagId[$tagId] = $junction;
        }

        foreach($newTags as $tag) {

            // a replaced tag is never assigned: its replacement takes its place, as in autotag()
            $tag    = $tag->getReplacement() ?? $tag;
            $tagId  = $tag->getId();
            $existingTagJunction = $oldTagJunctionByTagId[$tagId] ?? null;

            if( empty($existingTagJunction) ) {

                $this->addTag($tag, $author);

            } else {

                $this->entity->addTag($existingTagJunction);
            }
        }

        return $this;
    }


    public function autotag(User $user) : static
    {
        $title = $this->getTitle();
        $titleNoStopWords = $this->factory->getStopWords()->removeFromSting($title);
        $arrTitleWords = preg_split('/[^a-zA-Z0-9]+/', $titleNoStopWords, -1, PREG_SPLIT_NO_EMPTY);

        $arrNoAutoTags = [Tag::ID_DEFAULT_TAG, Tag::ID_TEST_NO_ARTICLES, Tag::ID_NEWSLETTER_TLI];

        $tags =
            $this->factory->createTagCollection()->loadBySearch($arrTitleWords, false)
                ->filter(fn(Tag $tag) => !in_array($tag->getId(), $arrNoAutoTags));

        $arrTitleWordsCombined = $arrTitleWords;
        for($i = 0; $i < count($arrTitleWords) - 1; $i++) {
            // the separator is just for visual clarity - it will be removed before the comparison
            $arrTitleWordsCombined[] = $arrTitleWords[$i] . "|" . $arrTitleWords[$i+1];
        }

        $arrAddedTag = [];

        foreach($arrTitleWordsCombined as $candidate) {

            if( empty($candidate) || empty( trim($candidate) ) || mb_strlen($candidate) < 2 ) {
                continue;
            }

            $arrTagToAdd =
                $tags->lookupSearchExtract(
                    $this->factory->createTagEditor()->setTitle($candidate),
                    fn(Tag $candidateTag, Tag $realTag) => $candidateTag->getTitleComparable() === $realTag->getTitleComparable()
                );

            foreach($arrTagToAdd as $tagToAdd) {

                if( !$tagToAdd instanceof Tag ) {
                    continue;
                }

                $tagId              = $tagToAdd->getId();
                $replacementTag     = $tagToAdd->getReplacement();
                $replacementTagId   = $replacementTag?->getId();

                if(
                    in_array($tagId, $arrAddedTag) ||
                    ( !empty($replacementTagId) && in_array($replacementTagId, $arrAddedTag) )
                ) {
                    continue;
                }

                $arrAddedTag[] = $tagId;
                if( !empty($replacementTagId) ) {
                    $arrAddedTag[] = $replacementTagId;
                }

                $tagToAdd = $replacementTag ?? $tagToAdd;
                $this->addTag($tagToAdd, $user);
            }
        }

        return $this;
    }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 🖼️ Images ***">
    public function addImage(Image|ImageEntity $image, User $author) : static
    {
        $imageToAdd = $image instanceof Image ? $image->getEntity() : $image;

        $this->entity->addImage(
            new ArticleImage()
                ->setImage($imageToAdd)
        );

        return $this;
    }

    public function addImages(iterable $images, User $author) : static
    {
        foreach($images as $image) {
            $this->addImage($image, $author);
        }

        return $this;
    }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 📎 File ***">
    public function addFile(File|FileEntity $file, User $author) : static
    {
        $fileEntity     = $file instanceof File ? $file->getEntity() : $file;
        $authorEntity   = $author->getEntity();

        $this->entity->addFile(
            new ArticleFile()
                ->setFile($fileEntity)
                ->setUser($authorEntity)
        );

        $this->arrFiles = null;

        return $this;
    }

    public function addFiles(iterable $files, User $author) : static
    {
        foreach($files as $file) {
            $this->addFile($file, $author);
        }

        return $this;
    }


    public function removeFile(File|FileEntity $file) : static
    {
        $fileEntity = $file instanceof File ? $file->getEntity() : $file;
        $junction   = new ArticleFile()->setFile($fileEntity);

        $this->entity->removeFile($junction);

        return $this;
    }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 📎 Badge ***">
    public function addBadge(Badge|BadgeEntity $badge, User $author) : static
    {
        $badgeEntity    = $badge instanceof Badge ? $badge->getEntity() : $badge;
        $authorEntity   = $author->getEntity();

        $this->entity->addBadge(
            new ArticleBadge()
                ->setBadge($badgeEntity)
                ->setUser($authorEntity)
        );

        $this->arrBadges = null;

        return $this;
    }

    public function addBadges(iterable $badges, User $author) : static
    {
        foreach($badges as $badge) {
            $this->addBadge($badge, $author);
        }

        return $this;
    }


    public function removeBadge(Badge|BadgeEntity $badge) : static
    {
        $badgeEntity = $badge instanceof Badge ? $badge->getEntity() : $badge;
        $junction   = new ArticleBadge()->setBadge($badgeEntity);

        $this->entity->removeBadge($junction);

        $this->arrBadges = null;

        return $this;
    }


    // the editor's "Uso AI" menu: $user is who set it, stored with the link
    public function setAiBadge(bool $aiBadge, User $user) : static
    {
        $badge = $this->factory->createBadge()->load(Badge::ID_AI);
        return $aiBadge ? $this->addBadge($badge, $user) : $this->removeBadge($badge);
    }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 💬 Comments topic ***">
    public function createCommentsTopicPlaceholder() : static
    {
        if( !empty( $this->getCommentsTopic() ) || !$this->isCommentsTopicAllowed() ) {
            return $this;
        }

        $newTopicEntity =
            $this->factory->getEntityManager()->getRepository(TopicEntity::class)
                ->insertNewRow(
                    Topic::buildCommentsTitle( $this->getTitle(), $this->getId() ),
                    'Post in preparazione...'
                    , Forum::ID_COMMENTS);

        $commentsTopic = $this->factory->createTopic($newTopicEntity);
        return $this->setCommentsTopic($commentsTopic);
    }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 🗑️ Delete ***">
    public function delete(bool $persist = true) : bool
    {
        $commentsTopic = $this->getCommentsTopic();

        $em = $this->factory->getEntityManager();
        $em->remove($this->entity);

        if($persist) {
            $em->flush();
        }

        $this->clear();

        $commentsNum = $commentsTopic?->getPostNum() ?? 0;

        // the very first message of the topic is still a post, so a topic without comments still have num=1
        if( $commentsNum > 1 ) {
            throw new TopicHasRepliesException()->setTopic($commentsTopic);
        }

        return $commentsTopic?->delete() ?? true;
    }
    //</editor-fold>

    //<editor-fold defaultstate="collapsed" desc="*** 💾 Save ***">
    public function save(bool $persist = true) : static
    {
        if( $this->entity->getCommentsTopicNeedsUpdate() !== CommentsTopicNeedsUpdate::NEVER ) {
            $this->entity->setCommentsTopicNeedsUpdate(CommentsTopicNeedsUpdate::YES);
        }

        $title = $this->getTitle();
        if(
            $this->entity->isNewsletter() ||
            stripos($title, 'Auguri di buone feste da TLI') !== false ||
            stripos($title, 'La storia di Windows, ann') !== false
        ) {
            $this->excludeFromPeriodicUpdateList();
        }

        if($persist) {

            $this->factory->getEntityManager()->persist($this->entity);
            $this->factory->getEntityManager()->flush();
        }

        return $this;
    }
    //</editor-fold>
}
