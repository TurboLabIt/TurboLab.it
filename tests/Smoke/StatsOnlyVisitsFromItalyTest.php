<?php
namespace App\Tests\Smoke;

use App\Entity\Cms\Article as ArticleEntity;
use App\Entity\PhpBB\Post as PostEntity;
use App\Entity\PhpBB\User as UserEntity;
use App\Service\GoogleAnalytics;
use App\Tests\BaseT;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use TurboLabIt\BaseCommand\Service\ProjectDir;


/**
 * Every Google Analytics report behind /statistiche counts only the visits from Italy to the live site: the foreign ones are
 * mostly bots. Google is a MockHttpClient: nothing reaches it, and what the code asks is checked. The service account's key
 * is a throwaway one, in a folder of the test's own
 */
class StatsOnlyVisitsFromItalyTest extends BaseT
{
    private string $workDir;
    private array $arrReports = [];


    #[\Override]
    protected function setUp() : void
    {
        parent::setUp();
        $this->workDir = sys_get_temp_dir() . '/' . uniqid('tli-test-stats-');

        openssl_pkey_export( openssl_pkey_new(['private_key_bits' => 2048]), $privateKey );
        new Filesystem()->dumpFile(
            $this->workDir . '/' . GoogleAnalytics::CREDENTIALS_PATH,
            json_encode(['client_email' => 'stats@example.com', 'private_key' => $privateKey])
        );
    }


    #[\Override]
    protected function tearDown() : void
    {
        new Filesystem()->remove($this->workDir);
        parent::tearDown();
    }


    public function testEveryReportCountsOnlyItalyOnTheLiveSite() : void
    {
        $arrStats = $this->buildGoogleAnalytics()->getStatsForChart(7);

        // the daily series of this year and of the last one, then pages, referrers and tags
        $this->assertSame(
            ['date', 'date', 'pagePathPlusQueryString', 'pageReferrer', 'pagePathPlusQueryString'],
            array_map(fn(array $report) => $report['dimensions'][0]['name'], $this->arrReports)
        );

        foreach($this->arrReports as $i => $report) {

            $arrValues = [];
            foreach($report['dimensionFilter']['andGroup']['expressions'] ?? [] as $expression) {

                $filter = $expression['filter'];
                $arrValues[ $filter['fieldName'] ] = [$filter['stringFilter']['matchType'], $filter['stringFilter']['value']];
            }

            $this->assertSame(['EXACT', 'IT'], $arrValues['countryId'] ?? null, "Report #$i counts other countries too");
            $this->assertSame(['EXACT', 'turbolab.it'], $arrValues['hostName'] ?? null, "Report #$i counts other sites too");

            // the filter of the report itself stays: the tags' one takes only the tags' addresses
            $this->assertSame($i === 4 ? 'FULL_REGEXP' : null, $arrValues['pagePathPlusQueryString'][0] ?? null, "Report #$i");
        }

        // the rows still get where they were going
        $this->assertSame(['current' => 10, 'lastYear' => 10], $arrStats['totals']['pageViews']);
        $this->assertSame(['current' => 4, 'lastYear' => 4], $arrStats['totals']['activeUsers']);
        $this->assertSame('Una pagina', $arrStats['topPages'][0]['title']);
        $this->assertSame('https://example.com/', $arrStats['topReferrers'][0]['url']);
        $this->assertSame(10, $arrStats['topTags'][0]['views']);
    }


    private function buildGoogleAnalytics() : GoogleAnalytics
    {
        $em = static::getEntityManager();

        return new GoogleAnalytics(
            ['propertyId' => '123456789', 'metaTitleSuffix' => ' | TurboLab.it', 'siteName' => 'TurboLab.it'],
            $this->buildHttpClient(), new TagAwareAdapter(new ArrayAdapter()),
            new ProjectDir( new ContainerBag( new Container( new ParameterBag(['kernel.project_dir' => $this->workDir]) ) ) ),
            new ParameterBag(['kernel.environment' => 'test']),
            $em->getRepository(UserEntity::class), $em->getRepository(PostEntity::class), $em->getRepository(ArticleEntity::class)
        );
    }


    private function buildHttpClient() : MockHttpClient
    {
        return new MockHttpClient(function(string $method, string $url, array $arrOptions) : MockResponse {

            if( $url === GoogleAnalytics::OAUTH_TOKEN_URL ) {
                return new MockResponse( json_encode(['access_token' => 'the-access-token']) );
            }

            $this->assertSame(GoogleAnalytics::API_ENDPOINT . '123456789:runReport', $url);
            $report             = json_decode($arrOptions['body'], true, 512, JSON_THROW_ON_ERROR);
            $this->arrReports[] = $report;

            $arrDimensions = match( $report['dimensions'][0]['name'] ) {
                'date'          => [ str_replace('-', '', $report['dateRanges'][0]['startDate']) ],
                'pageReferrer'  => ['https://example.com/'],
                default         => ['/una-pagina-1', 'Una pagina | TurboLab.it']
            };

            $arrValues = fn(array $arrItems) => array_map(fn(string $value) => ['value' => $value], $arrItems);

            return new MockResponse( json_encode(['rows' => [
                ['dimensionValues' => $arrValues($arrDimensions), 'metricValues' => $arrValues(['10', '4'])]
            ]]) );
        });
    }
}
