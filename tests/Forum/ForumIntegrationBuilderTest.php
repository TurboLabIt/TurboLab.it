<?php
namespace App\Tests\Forum;

use App\Command\ForumIntegrationBuilderCommand;
use App\Service\HtmlProcessorForDisplay;
use App\Tests\BaseT;
use Closure;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBagInterface;
use Symfony\Component\Filesystem\Filesystem;
use TurboLabIt\BaseCommand\Service\ProjectDir;
use Twig\Environment;
use Twig\Error\RuntimeError;


/**
 * phpBB includes the files of ForumIntegrationBuilder in its pages: one that doesn't find them dies with "Unable to find
 * template". The command emptied their folder first, until 2026-12-17: when IssueTest ran it, the tests that were opening
 * a forum page in another ParaTest worker failed now and then.
 *
 * What the files contain is IssueTest's: here Twig is a stub, and each test has a project folder of its own
 */
class ForumIntegrationBuilderTest extends BaseT
{
    const string LAST_TEMPLATE = 'forum/99-footer.html.twig';

    protected string $projectDir;
    protected string $outputDir;


    #[\Override]
    protected function setUp() : void
    {
        parent::setUp();

        $this->projectDir   = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('tli-forum-integration-builder-test-');
        $this->outputDir    =
            $this->projectDir . '/src/Forum/ext-turbolabit/forumintegration/styles/prosilver/template/event/';
    }


    #[\Override]
    protected function tearDown() : void
    {
        new Filesystem()->remove($this->projectDir);
        parent::tearDown();
    }


    public function testAForumPageFindsEveryFileWhileTheyAreReplaced() : void
    {
        // a new checkout: the folder isn't in git
        $this->runBuilder(fn() : string => 'the first run');

        $arrFileNames = array_keys( $this->readFiles() );
        $this->assertContains('overall_header_head_append.html', $arrFileNames);

        // a page that opens each file now, and reads it when the command is over
        $arrOpenFiles = [];
        foreach($arrFileNames as $fileName) {
            $arrOpenFiles[$fileName] = fopen($this->outputDir . $fileName, 'r');
        }

        // the file of an event that the integration no longer uses
        file_put_contents($this->outputDir . 'index_body_markforums_after.html', 'a leftover');

        $checks = 0;
        $filesystem = $this->buildWatchedFilesystem(function() use($arrFileNames, &$checks) : void {

            $checks++;
            $arrMissing = array_diff($arrFileNames, array_keys( $this->readFiles() ));
            $this->assertSame([], $arrMissing, 'A forum page opened now would die: these files are missing');
        });

        $this->runBuilder(fn() : string => 'the second run', $filesystem);

        $this->assertGreaterThanOrEqual(
            count($arrFileNames), $checks, "The files weren't written through the watched Filesystem: nothing was checked"
        );

        // the same files, the new content, nothing else: neither the leftover, nor a file written aside
        $arrFiles = $this->readFiles();
        $this->assertSame($arrFileNames, array_keys($arrFiles));

        foreach($arrFiles as $fileName => $html) {

            $this->assertStringEndsWith('the second run', $html, $fileName);

            // written in place, the file would have changed under the page that was reading it
            $this->assertStringEndsWith('the first run', stream_get_contents($arrOpenFiles[$fileName]), $fileName);
            fclose($arrOpenFiles[$fileName]);
        }
    }


    public function testAFailedRunLeavesTheForumTheFilesItHas() : void
    {
        $this->runBuilder(fn() : string => 'the first run');
        $arrFiles = $this->readFiles();

        try {
            $this->runBuilder(
                fn(string $template) : string =>
                    $template === static::LAST_TEMPLATE ? throw new RuntimeError('a broken template') : 'the second run'
            );

            $this->fail('The run should have failed: the last template is broken');

        } catch(RuntimeError $ex) {

            $this->assertStringContainsString('a broken template', $ex->getMessage());
        }

        $this->assertSame($arrFiles, $this->readFiles());
    }


    protected function runBuilder(Closure $fxRender, Filesystem $filesystem = new Filesystem()) : void
    {
        $parameterBag = $this->createStub(ContainerBagInterface::class);
        $parameterBag->method('get')->willReturn($this->projectDir);

        $twig = $this->createStub(Environment::class);
        $twig->method('render')->willReturnCallback($fxRender);

        $command = new class(
            new ProjectDir($parameterBag), $twig, static::getFactory(), static::getService(HtmlProcessorForDisplay::class),
            $filesystem
        ) extends ForumIntegrationBuilderCommand {

            // a command locks itself by name: in another ParaTest worker, IssueTest may be running the real one
            #[\Override]
            protected bool $allowParallelExec = true;
        };

        $output = new BufferedOutput();
        $result = $command->run(new ArrayInput([]), $output);

        $this->assertSame(ForumIntegrationBuilderCommand::SUCCESS, $result, $output->fetch());
    }


    /**
     * Symfony's own Filesystem, with $fxCheck run right before and right after everything the command does with it
     */
    protected function buildWatchedFilesystem(Closure $fxCheck) : Filesystem
    {
        return new class($fxCheck) extends Filesystem {

            public function __construct(protected Closure $fxCheck) {}


            #[\Override]
            public function dumpFile(string $filename, $content) : void
            {
                ($this->fxCheck)();
                parent::dumpFile($filename, $content);
                ($this->fxCheck)();
            }


            #[\Override]
            public function remove(string|iterable $files) : void
            {
                ($this->fxCheck)();
                parent::remove($files);
                ($this->fxCheck)();
            }
        };
    }


    protected function readFiles() : array
    {
        $arrFiles = [];
        foreach( array_diff(scandir($this->outputDir), ['.', '..']) as $fileName ) {
            $arrFiles[$fileName] = file_get_contents($this->outputDir . $fileName);
        }

        return $arrFiles;
    }
}
