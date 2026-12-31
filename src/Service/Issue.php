<?php
namespace App\Service;

use App\Entity\Bug;
use App\Entity\Cms\Visit;
use App\Entity\PhpBB\Forum;
use App\Entity\PhpBB\Post as PostEntity;
use App\Repository\BugRepository;
use App\Service\Cms\Article;
use App\Service\PhpBB\Post;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use TurboLabIt\BaseCommand\Traits\EnvTrait;

use function Symfony\Component\Clock\now;


class Issue
{
    const int READ_GUIDE_AGAIN_AFTER_DAYS = 14;

    use EnvTrait;

    public function __construct(
        protected EntityManagerInterface $entityManager,
        protected Post $post, protected GitHub $github,
        protected HttpClientInterface $httpClient, protected UrlGeneratorInterface $urlGenerator,
        protected Article $article, protected ParameterBagInterface $parameters,
    ) {}


    public function readGuideRequired(User $author) : static
    {
        $article = $this->article->load(Article::ID_ISSUE_REPORT);

        $visit =
            $this->entityManager->getRepository(Visit::class)->getByContentAndUser(
                $author->getEntity(), $article->getEntity(),
                now()->modify('-' . static::READ_GUIDE_AGAIN_AFTER_DAYS . ' days')
            );

        if( empty($visit) ) {
            throw new AccessDeniedHttpException(trim('
                Sembra che tu non abbia letto 📚
                <a href="' . $article->getUrl() . '" target="_blank">la guida</a>
                di recente. Per favore, leggi (o ri-leggi) la guida ora, poi riprova ad aprire la issue.
                Grazie per la comprensione 😊
            '));
        }

        return $this;
    }


    public function rateLimiting(User $author, string $authorIpAddress) : static
    {
        $bugByUser = $this->entityManager->getRepository(Bug::class)->getRecentByAuthor($author, $authorIpAddress);

        if( $this->isProd() && count($bugByUser) >= BugRepository::TIME_LIMIT_BUGS_NUM ) {

            $lastIssueDate =
                array_last($bugByUser)->getCreatedAt()->modify('+' . BugRepository::TIME_LIMIT_MINUTES . ' minutes');
            throw new TooManyRequestsHttpException(60 * BugRepository::TIME_LIMIT_MINUTES,
                "Stai aprendo troppe issue (tu, oppure qualcuno con il tuo stesso indirizzo IP)! " .
                "Per favore, riprova dopo le ore " . $lastIssueDate->format('H:i:s') . ". Grazie!"
            );
        }

        return $this;
    }


    public function createFromForumPostId(int $postId, User $author, string $authorIpAddress) : Bug
    {
        if( empty($postId) || $postId < 1) {
            throw new BadRequestHttpException("L'ID del post non è valido");
        }

        $postEntity = $this->entityManager->getRepository(PostEntity::class)->getOneById($postId);

        if( !$postEntity instanceof PostEntity ) {
            throw new NotFoundHttpException("Il post non esiste");
        }

        if( !in_array($postEntity->getForumId(), [Forum::ID_TLI, Forum::ID_COMMENTS]) ) {
            throw new AccessDeniedHttpException("Non è possibile aprire una issue da un post di questo forum");
        }

        $this->post->setEntity($postEntity);

        $issueTitle = HtmlProcessorBase::decode( $this->post->getTitle() );

        // remove "Re: " (reply) from the beginning of the title
        $issueTitle = trim(preg_replace('/^re:\s*/i', '', $issueTitle));

        $postUrl    = $this->post->getUrl();
        $guideUrl   = $this->article->load(Article::ID_ISSUE_REPORT)->getUrl();

        $issueBody  = trim('
            🗨️ [Post originale](' . $postUrl . ')' . PHP_EOL . PHP_EOL .
            'Autore del post: ' . $this->post->getUser()?->getUsername() . " || " .
            'Issue creata da: ' . $author->getUsername() . PHP_EOL . PHP_EOL .
            // the issue is just an index: the discussion stays on the forum. GitHub renders this as an "alert" box
            '> [!NOTE]' . PHP_EOL .
            '> Per favore, **non lasciare messaggi qui**, ' .
                'ma [rispondi nella discussione sul forum](' . $postUrl . ').' . PHP_EOL .
            '>' . PHP_EOL .
            '> Leggi [la guida completa](' . $guideUrl . '): spiega come proporre idee e segnalare problemi nel modo più efficace. Grazie!'
        );

        $arrGitHubResponse = $this->github->createIssue($issueTitle, $issueBody);

        $remoteId   = $arrGitHubResponse["number"];
        $remoteUrl  = $arrGitHubResponse["html_url"];

        $bug =
            new Bug()
                ->setRemoteId($remoteId)
                ->setRemoteUrl($remoteUrl)
                ->setPost($this->post->getEntity())
                ->setUser($author->getEntity())
                ->setUserIpAddress($authorIpAddress);

        $this->entityManager->persist($bug);
        $this->entityManager->flush();

        return $bug;
    }


    public function updatePost(Bug $bug) : string
    {
        $endpointUrl = $this->urlGenerator->generate('app_home', [], UrlGeneratorInterface::ABSOLUTE_URL) . 'issue-add-to-post/';

        try {
            $response =
                $this->httpClient->request(Request::METHOD_POST, $endpointUrl, [
                    'verify_peer' => false,
                    'verify_host' => false,
                    'body' => [
                        'issue-url'         => $bug->getRemoteUrl(),
                        'issue-remote-id'   => $bug->getRemoteId(),
                        'post-id'           => $bug->getPost()->getId(),
                        'user-id'           => $bug->getUser()->getId()
                    ],
                ]);

            $statusCode     = $response->getStatusCode();
            $responseText   = $response->getContent(false);

            if( $statusCode === Response::HTTP_OK ) {
                return $responseText;
            }

            $errorMessage = trim("$responseText 🦠 HTTP $statusCode");

        } catch(TransportExceptionInterface $ex) {

            // no answer to read: connection refused, timeout...
            $statusCode     = Response::HTTP_BAD_GATEWAY;
            $errorMessage   = $ex->getMessage();
        }

        // the issue is on GitHub already: whatever went wrong here, the user must know it, or they would open another one
        throw new HttpException($statusCode, trim('
            L\'issue è stata creata
            <a href="https://github.com/TurboLabIt/TurboLab.it/issues" target="_blank">su GitHub</a> (grazie!),
            ma si è verificato un errore durante l\'aggiornamento del post qui sul forum.<br><br>
            Per favore, apri una nuova discussione per segnalare questo nuovo problema. Grazie (di nuovo)!<br><br>
            Dettagli dell\'errore: ' . $errorMessage
        ), $ex ?? null);
    }


    public function getPost() : Post { return $this->post; }
}
