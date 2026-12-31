<?php
namespace App\Controller\Editor;

use App\Enum\ArticleFormat;
use App\Enum\PublishingStatus;
use App\Exception\InvalidEnumException;
use App\Exception\TopicHasRepliesException;
use App\Service\Cms\ArticleAdvisor;
use App\Service\Cms\ArticleEditor;
use App\Service\Cms\ArticlePlanner;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Error;
use Exception;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\PreconditionFailedHttpException;
use Symfony\Component\Routing\Attribute\Route;


class ArticleEditorController extends ArticleEditBaseController
{
    // what the publishing date picker sends, its day, hour and minute put together by article-edit-publishable.js, and
    // the calendar, for an article dropped on another day (calendar.js): an HTML local date and time, the site's wall
    // clock to the minute, as published_at keeps it. The picker's template
    // (templates/article/editor/published-at-picker.html.twig) renders the stored date in it, to tell a change
    const string PUBLISHED_AT_INPUT_FORMAT = 'Y-m-d\TH:i';


    #[Route('/ajax/editor/article/{articleId<[1-9]+[0-9]*>}/update/', name: 'app_editor_article_update', methods: ['POST'])]
    public function update(int $articleId) : JsonResponse|Response
    {
        try {
            $this->loadArticleEditor($articleId);

            $storedRevision = $this->articleEditor->getContentRevision();

            foreach(['title', 'body'] as $param) {

                $value = $this->request->request->get($param);
                $method = "set" . ucfirst($param);
                $this->articleEditor->$method($value);
            }

            $this->enforceNotChangedElsewhere($storedRevision);

            $this->articleEditor->save();

            $jsonOkMessage = "Articolo salvato";

            return
                $this
                    ->clearCachedArticle()
                    ->createCommentsTopicPlaceholder($jsonOkMessage)
                    // for the page's next save. Only here: any other change leaves the page's text as it was, and a new
                    // revision would hide that the stored one has changed elsewhere
                    ->jsonOKResponse($jsonOkMessage, ["revision" => $this->articleEditor->getContentRevision()]);

        } catch(UniqueConstraintViolationException $ex) {

            if ($ex->getCode() != 1062 || stripos($ex, 'Duplicate entry') === false) {
                throw $ex;
            }

            $title              = $this->articleEditor->getTitle();
            $originalArticleUrl = $this->factory->createArticle()->loadByTitle($title)->getShortUrl();

            return
                $this->textErrorResponse(
                    new ConflictHttpException(trim('
                        Impossibile salvare:
                        <a href="' . $originalArticleUrl . '"  target="_blank">esiste già un articolo con questo titolo</a>.
                        Per favore, presta attenzione a non creare articoli duplicati.
                    '))
                );

        } catch(Exception|Error $ex) { return $this->textErrorResponse($ex); }
    }


    // the revision the page sends is the one of the text it started from (none: a script, or the author's choice to
    // overwrite). Not the stored one any more: this save would wipe out an edit made elsewhere, by someone else, in another
    // tab or straight in the database. A save that stores the text already there wipes out nothing: it's the second try
    // of one whose answer got lost
    protected function enforceNotChangedElsewhere(string $storedRevision) : static
    {
        $pageRevision = $this->request->request->get('revision');

        if( in_array($pageRevision, [null, $storedRevision], true) || $this->articleEditor->getContentRevision() === $storedRevision ) {
            return $this;
        }

        // 412, not 409: that's a title already taken
        throw new PreconditionFailedHttpException(
            "Non è stato salvato nulla: l'articolo è stato modificato altrove dopo che hai aperto questa pagina."
        );
    }


    // asked by the open editor every few seconds (article-edit-freshness.js)
    #[Route('/ajax/editor/article/{articleId<[1-9]+[0-9]*>}/revision', name: 'app_editor_article_revision', methods: ['GET'])]
    public function revision(int $articleId) : JsonResponse|Response
    {
        try {
            $this->loadArticleEditor($articleId);
            return $this->json(["revision" => $this->articleEditor->getContentRevision()]);

        } catch(Exception|Error $ex) { return $this->textErrorResponse($ex); }
    }


    #[Route('/ajax/editor/article/{articleId<[1-9]+[0-9]*>}/advise', name: 'app_editor_article_advise', methods: ['GET'])]
    public function advise(int $articleId, ArticleAdvisor $articleAdvisor) : JsonResponse|Response
    {
        try {
            $this->loadArticleEditor($articleId);

            $arrAdvice = $articleAdvisor->advise($this->articleEditor);

            return $this->json([
                "title"     => "🔬 Verifica articolo",
                "body"      => $this->twig->render('article/editor/advise-modal.html.twig', [
                    "arrAdvice" => $arrAdvice
                ]),
                // the automatic check after a publishing-status change opens the modal only when this is > 0
                "adviceNum" => count($arrAdvice)
            ]);

        } catch(Exception|Error $ex) { return $this->textErrorResponse($ex); }
    }


    #[Route('/ajax/editor/article/{articleId<[1-9]+[0-9]*>}/change-format/{format<[0-9]>}', name: 'app_editor_article_change-format', methods: ['POST'])]
    public function changeFormat(int $articleId, int $format) : JsonResponse|Response
    {
        try {
            $this->loadArticleEditor($articleId);

            $newFormat = ArticleFormat::fromInput($format);

            if( $this->articleEditor->getFormat() === $newFormat ) {
                return $this->jsonOKResponse('Il formato editoriale è già quello desiderato. Nessuna modifica necessaria');
            }

            $this->articleEditor
                ->setFormat($newFormat)
                ->save();

            return
                $this
                    ->clearCachedArticle()
                    ->jsonOKResponse("Formato editoriale modificato correttamente.");

        } catch(InvalidEnumException $ex) {

            // the menu sends only the formats it lists: another number is a hand-made request, the client's mistake
            return $this->textErrorResponse( new BadRequestHttpException($ex->getMessage(), $ex) );

        } catch(Exception|Error $ex) { return $this->textErrorResponse($ex); }
    }


    // the "Uso AI" menu (ai-badge.js): 1 gives the article the AI badge, 0 takes it away
    #[Route('/ajax/editor/article/{articleId<[1-9]+[0-9]*>}/set-ai-badge', name: 'app_editor_article_set-ai-badge', methods: ['POST'])]
    public function setAiBadge(int $articleId) : JsonResponse|Response
    {
        try {
            $this->loadArticleEditor($articleId);

            // the menu sends one of its two values: anything else is a hand-made request, the client's mistake
            $aiBadge = match( $this->request->request->get('aiBadge') ) {
                '1'     => true,
                '0'     => false,
                default => throw new BadRequestHttpException('Valore di "Uso AI" non valido.')
            };

            $choice = $aiBadge ? 'sì' : 'no';

            if( $this->articleEditor->hasAiBadge() === $aiBadge ) {
                return $this->jsonOKResponse("Uso AI era già \"$choice\". Nessuna modifica necessaria");
            }

            $this->articleEditor
                ->setAiBadge($aiBadge, $this->sentinel->getCurrentUserAsAuthor())
                ->save();

            return
                $this
                    ->clearCachedArticle()
                    ->jsonOKResponse(
                        "Uso AI: \"$choice\". " . ($aiBadge ? "Badge AI aggiunto all'articolo" : "Badge AI rimosso dall'articolo")
                    );

        } catch(Exception|Error $ex) { return $this->textErrorResponse($ex); }
    }


    #[Route('/ajax/editor/article/{articleId<[1-9]+[0-9]*>}/set-publishing-status', name: 'app_editor_article_set-publishing-status', methods: ['POST'])]
    public function setPublishingStatus(int $articleId, ArticlePlanner $articlePlanner) : JsonResponse|Response
    {
        try {
            $this->loadArticleEditor($articleId);

            $previousPublishedAt    = $this->articleEditor->getPublishedAt();
            $publishingStatus       = filter_var($this->request->request->get('status'), FILTER_VALIDATE_INT);

            // the menu sends the number of one of its choices: anything else is a hand-made request, the client's
            // mistake. A number this user wasn't offered is the Sentinel's to refuse (403)
            if( $publishingStatus === false ) {
                throw new BadRequestHttpException("Stato di pubblicazione non valido.");
            }

            if( $publishingStatus === ArticleEditor::PUBLISHING_ACTION_PUBLISH_URGENTLY ) {

                $publishUrgently    = true;
                $publishingStatus   = PublishingStatus::PUBLISHED->value;

            } else {

                $publishUrgently = false;
            }

            $mailer =
                $articlePlanner
                    ->setPublishingStatus($this->articleEditor, $publishingStatus, $publishUrgently)
                    ->getMailer();

            $this->articleEditor->save();

            $jsonOkMessage = "Stato di pubblicazione modificato correttamente";

            return
                $this
                    ->clearCachedArticle($previousPublishedAt)
                    ->handleNotification($mailer, $jsonOkMessage)
                    ->createCommentsTopicPlaceholder($jsonOkMessage)
                    ->jsonOKResponse($jsonOkMessage);

        } catch(Exception|Error $ex) { return $this->textErrorResponse($ex); }
    }


    // an administrator's own date for a published article, kept as given: none of the planner's rules (business days,
    // the news' slots), no e-mail to the authors
    #[Route('/ajax/editor/article/{articleId<[1-9]+[0-9]*>}/set-published-at', name: 'app_editor_article_set-published-at', methods: ['POST'])]
    public function setPublishedAt(int $articleId) : JsonResponse|Response
    {
        try {
            $this->loadArticleEditor($articleId);
            $this->sentinel->enforceCanSetPublishedAt();

            $previousPublishedAt    = $this->articleEditor->getPublishedAt();
            $txtPublishedAt         = (string)$this->request->request->get('publishedAt');
            $publishedAt            = DateTimeImmutable::createFromFormat('!' . static::PUBLISHED_AT_INPUT_FORMAT, $txtPublishedAt);

            // the picker sends a date in its own format: anything else is a hand-made request, the client's mistake. A
            // date that doesn't exist (31 February, the hour the clock skips in March) comes back as another one
            if( $publishedAt === false || $publishedAt->format(static::PUBLISHED_AT_INPUT_FORMAT) !== $txtPublishedAt ) {
                throw new BadRequestHttpException("Data di pubblicazione non valida.");
            }

            // the picker shows the minute: the stored seconds stay until the minute changes
            if( $previousPublishedAt?->format(static::PUBLISHED_AT_INPUT_FORMAT) === $txtPublishedAt ) {
                return $this->jsonOKResponse('La data di pubblicazione è già quella desiderata. Nessuna modifica necessaria');
            }

            $this->articleEditor
                ->setPublishedAt($publishedAt)
                ->save();

            return
                $this
                    ->clearCachedArticle($previousPublishedAt)
                    ->jsonOKResponse("Data di pubblicazione modificata: " . $publishedAt->format('d/m/Y H:i'));

        } catch(Exception|Error $ex) { return $this->textErrorResponse($ex); }
    }


    protected function createCommentsTopicPlaceholder(string $jsonOkMessage) : static
    {
        try {
            $this->articleEditor
                ->createCommentsTopicPlaceholder()
                ->save();

        } catch(Exception $ex) {
            throw new Exception($jsonOkMessage .
                ". Si è però verificato un errore durante la creazione del topic dei commenti: " . $ex->getMessage(),
                $ex->getCode(), $ex
            );
        }

        return $this;
    }


    #[Route('/ajax/editor/article/{articleId<[1-9]+[0-9]*>}/delete', name: 'app_editor_article_delete', methods: ['POST'])]
    public function delete(int $articleId) : JsonResponse|Response
    {
        try {
            $this->loadArticleEditor($articleId);
            $this->sentinel->enforceCanDelete();

            $articleDeletedMessage = "Articolo eliminato correttamente - ";

            $commentsTopic = $this->articleEditor->getCommentsTopic();

            if( empty($commentsTopic) ) {

                $commentsTopicHtmlLink = '';
                $okMessage = "$articleDeletedMessage L'articolo non aveva ancora un topic di commento associato, " .
                    "quindi non è stato necessario eliminare null'altro";

            } else {

                $commentsTopicUrl = $commentsTopic->getUrl();
                $commentsTopicHtmlLink = "<a href=\"$commentsTopicUrl\" target=\"_blank\">relativo topic dei commenti</a>";

                $okMessage = "$articleDeletedMessage Il $commentsTopicHtmlLink non conteneva risposte, ed è stato anch'esso eliminato";
            }


            try {

                $response =
                    $this
                        ->clearCachedArticle()
                        ->jsonOKResponse($okMessage);

                $this->articleEditor->delete();

                return $response;

            } catch(TopicHasRepliesException $e) {

                $commentsNum = $commentsTopic?->getPostNum() ?? 0;
                // the very first message of the topic is still a post, so a topic without comments still have num=1
                $commentsNum--;

                $commentsNumText = $commentsNum === 1 ? "1 risposta" : "$commentsNum risposte";

                throw new TopicHasRepliesException(
                    "$articleDeletedMessage Tuttavia, il $commentsTopicHtmlLink contiene $commentsNumText, e quindi non è stato eliminato. " .
                    "Devi valutare la qualità/rilevanza di tali risposte e, in caso, contattare un moderatore per richiedere la cancellazione manuale del topic",
                    previous: $e
                );
            }

        } catch(Exception|Error $ex) { return $this->textErrorResponse($ex); }
    }
}
