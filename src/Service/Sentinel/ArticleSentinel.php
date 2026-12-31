<?php
namespace App\Service\Sentinel;

use App\Enum\PublishingStatus;
use App\Service\Cms\Article;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;


class ArticleSentinel extends BaseSentinel
{
    protected Article $article;


    public function setArticle(Article $article) : static
    {
        $this->article = $article;
        return $this;
    }


    public function canList(?Article $article = null) : bool
    {
        $article ??= $this->article;
        return
            in_array($article->getPublishingStatus(), PublishingStatus::LISTABLE, true) ||
            $this->canView($article);
    }


    public function canView(?Article $article = null) : bool
    {
        $article ??= $this->article;
        return $article->isVisitable() || $this->canEdit($article);
    }


    public function canEdit(?Article $article = null) : bool
    {
        $article        ??= $this->article;
        $currentUser    = $this->getCurrentUser();

        if( empty($currentUser?->getId()) ) {
            return false;
        }

        return $currentUser->isEditor() || $this->isAuthor($article);
    }


    public function canDelete(?Article $article = null) : bool
    {
        return $this->getCurrentUser()?->isAdmin() ?? false;
    }


    // the date picker of the meta strip: the administrators, on a published article (a scheduled one included). The
    // other statuses have no date to show: the planner gives one at publication
    public function canSetPublishedAt(?Article $article = null) : bool
    {
        $article ??= $this->article;
        return $article->isPublished() && $this->canMoveOnCalendar();
    }


    // dragging an article to another day of the calendar, which changes its publishing date: the calendar lists
    // published articles only, so it depends on who is looking, not on the article
    public function canMoveOnCalendar() : bool { return $this->getCurrentUser()?->isAdmin() ?? false; }


    protected function isAuthor(?Article $article = null) : bool
    {
        $article ??= $this->article;
        return array_key_exists($this->getCurrentUser()?->getId() ?? -1, $article->getAuthors());
    }


    // the choices of the editor's status menu, as its JavaScript compares them (TLI_EDITOR_AVAILABLE_PUBLISHING_STATUSES):
    // the values of the statuses, and the urgent publication for the admins
    public function getAvailablePublishingStatuses(?Article $article = null) : array
    {
        $article        ??= $this->article;
        $currentUser    = $this->getCurrentUser();

        if( $currentUser->isAdmin() ) {
            return array_merge(array_column(PublishingStatus::cases(), 'value'), [Article::PUBLISHING_ACTION_PUBLISH_URGENTLY]);
        }

        if( $this->canEdit($article) ) {
            return array_column(PublishingStatus::AUTHOR_SETTABLE, 'value');
        }

        return [];
    }


    public function enforceCanEdit(?Article $article = null, string $errorMessage = "Non hai i permessi per modificare questo articolo") : static
    {
        $article ??= $this->article;

        if( empty( $this->canEdit($article) ) ) {
            throw new AccessDeniedException($errorMessage);
        }

        return $this;
    }


    public function enforceCanDelete(?Article $article = null, string $errorMessage = "Non hai i permessi per eliminare questo articolo") : static
    {
        if( empty( $this->canDelete($article) ) ) {
            throw new AccessDeniedException($errorMessage);
        }

        return $this;
    }


    public function enforceCanSetPublishedAt(?Article $article = null, string $errorMessage = "Non hai i permessi per modificare la data di pubblicazione di questo articolo") : static
    {
        if( empty( $this->canSetPublishedAt($article) ) ) {
            throw new AccessDeniedException($errorMessage);
        }

        return $this;
    }


    public function enforceCanSetPublishingStatusTo(mixed $publishingStatus, ?Article $article = null, string $errorMessage = "Non hai i permessi per impostare questo stato di pubblicazione") : static
    {
        $this->enforceCanEdit($article);

        if( !in_array($publishingStatus, $this->getAvailablePublishingStatuses($article)) ) {
            throw new AccessDeniedException($errorMessage);
        }

        return $this;
    }
}
