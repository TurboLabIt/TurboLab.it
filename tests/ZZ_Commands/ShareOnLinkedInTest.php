<?php
namespace App\Tests\ZZ_Commands;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use TurboLabIt\MessengersBundle\LinkedInPageMessenger;


/**
 * What ShareOnSocial sends to LinkedIn: the package's own methods, with LinkedIn replaced by a MockHttpClient, so
 * nothing is posted. The package reads its token from kernel.project_dir/var/messenger/: each test gets a project
 * directory of its own with a fake one, fresh (renewed after 45 days), so the box's real token is never read or renewed
 */
class ShareOnLinkedInTest extends TestCase
{
    const string ORGANIZATION_ID    = '1234567';
    const string UPLOAD_URL         = 'https://www.linkedin.com/dms-uploads/share-on-linkedin-test';
    const string IMAGE_URN          = 'urn:li:image:ShareOnLinkedInTest';
    const string POST_URN           = 'urn:li:share:7400000000000000001';

    // an entity as the database may keep it, a reserved character of every kind, an underscore in the URL
    const string TITLE              = 'Un titolo (con parentesi) &amp; [quadre], #hashtag @menzione *stella* ~tilde~ | barra \ <ok>';
    const string TITLE_DECODED      = 'Un titolo (con parentesi) & [quadre], #hashtag @menzione *stella* ~tilde~ | barra \ <ok>';
    const string TITLE_ESCAPED      = 'Un titolo \(con parentesi\) & \[quadre\], \#hashtag \@menzione \*stella\* \~tilde\~ \| barra \\\\ \<ok\>';
    const string URL                = 'https://turbolab.it/notizie-1/titolo_con_underscore-1939';
    const string URL_ESCAPED        = 'https://turbolab.it/notizie-1/titolo\_con\_underscore-1939';

    protected string $projectDir;
    protected string $imagePath;
    protected array $arrRequests = [];


    #[\Override]
    protected function setUp() : void
    {
        $this->projectDir = sys_get_temp_dir() . '/tli-share-on-linkedin-test-' . bin2hex(random_bytes(6));
        $this->imagePath  = $this->projectDir . '/spotlight.png';

        new Filesystem()->dumpFile(
            $this->projectDir . '/var/messenger/' . LinkedInPageMessenger::TOKEN_RESPONSE_FILENAME,
            json_encode(['access_token' => 'test-token', 'expires_in' => 5184000, 'scope' => 'w_organization_social'])
        );

        file_put_contents($this->imagePath, 'the bytes of the image');
    }


    #[\Override]
    protected function tearDown() : void
    {
        new Filesystem()->remove($this->projectDir);
    }


    public function testTheImagePostShowsTheImageWithTheTitleAndTheLinkAsText() : void
    {
        $postUrn = $this->buildMessenger('dev')->sendUrlWithAttachedImage(static::TITLE, static::URL, $this->imagePath);

        $this->assertSame(static::POST_URN, $postUrn);
        $this->assertSame(
            [
                ['POST', 'https://api.linkedin.com/rest/images?action=initializeUpload'],
                ['PUT',  static::UPLOAD_URL],
                ['POST', 'https://api.linkedin.com/rest/posts']
            ],
            array_map(fn(array $request) => [$request['method'], $request['url']], $this->arrRequests)
        );

        $this->assertSame('the bytes of the image', $this->arrRequests[1]['body']);

        $this->assertEquals([
            'author'        => 'urn:li:organization:' . static::ORGANIZATION_ID,
            // not on LinkedIn's feeds outside production, as the link posts
            'commentary'    => '\[DEV\] ' . static::TITLE_ESCAPED . "\n" . static::URL_ESCAPED,
            'visibility'    => 'LOGGED_IN',
            'distribution'  => ['feedDistribution' => 'NONE'],
            'content'       => ['media' => ['id' => static::IMAGE_URN, 'altText' => static::TITLE_DECODED]],
            'lifecycleState'=> 'PUBLISHED'
        ], $this->getPostSent());
    }


    public function testInProductionTheImagePostIsPublicWithoutTheEnvTag() : void
    {
        $this->buildMessenger('prod')->sendUrlWithAttachedImage(static::TITLE, static::URL, $this->imagePath);

        $post = $this->getPostSent();
        $this->assertSame(static::TITLE_ESCAPED . "\n" . static::URL_ESCAPED, $post['commentary']);
        $this->assertSame('PUBLIC', $post['visibility']);
        $this->assertSame(['feedDistribution' => 'MAIN_FEED'], $post['distribution']);
    }


    // the link post, no longer used by ShareOnSocial, keeps its payload: only the env tag is escaped now ("[DEV]")
    public function testTheLinkPostKeepsItsCard() : void
    {
        $postUrn = $this->buildMessenger('dev')->sendUrl(static::TITLE, static::URL, $this->imagePath);

        $this->assertSame(static::POST_URN, $postUrn);
        $this->assertEquals([
            'author'                => 'urn:li:organization:' . static::ORGANIZATION_ID,
            'commentary'            => '\[DEV\] ',
            'visibility'            => 'LOGGED_IN',
            'distribution'          => ['feedDistribution' => 'NONE'],
            'content'               => [
                'article' => ['source' => static::URL, 'thumbnail' => static::IMAGE_URN, 'title' => static::TITLE_DECODED]
            ],
            'contentLandingPage'    => static::URL,
            'lifecycleState'        => 'PUBLISHED'
        ], $this->getPostSent());
    }


    protected function buildMessenger(string $env) : LinkedInPageMessenger
    {
        $httpClient = new MockHttpClient(function(string $method, string $url, array $options) : MockResponse {

            $this->arrRequests[] = ['method' => $method, 'url' => $url, 'body' => $options['body'] ?? null];

            return match(true) {
                str_ends_with($url, '/rest/images?action=initializeUpload') =>
                    new MockResponse(json_encode(['value' => ['uploadUrl' => static::UPLOAD_URL, 'image' => static::IMAGE_URN]])),
                $url === static::UPLOAD_URL  => new MockResponse('', ['http_code' => 201]),
                str_ends_with($url, '/rest/posts') =>
                    new MockResponse('', ['http_code' => 201, 'response_headers' => ['x-restli-id' => static::POST_URN]]),
                default => $this->fail("Unexpected request to LinkedIn: $method $url")
            };
        });

        return new LinkedInPageMessenger(
            [
                'LinkedIn' => [
                    'enabled' => true, 'organizationId' => static::ORGANIZATION_ID,
                    'clientId' => '', 'clientSecret' => '', 'oAuthRequiredRoles' => []
                ]
            ],
            $httpClient,
            new ParameterBag(['kernel.environment' => $env, 'kernel.project_dir' => $this->projectDir]),
            $this->createStub(UrlGeneratorInterface::class)
        );
    }


    protected function getPostSent() : array
    {
        $arrPostRequests =
            array_values(array_filter(
                $this->arrRequests, fn(array $request) => str_ends_with($request['url'], '/rest/posts')
            ));

        $this->assertCount(1, $arrPostRequests);
        return json_decode($arrPostRequests[0]['body'], true, 512, JSON_THROW_ON_ERROR);
    }
}
