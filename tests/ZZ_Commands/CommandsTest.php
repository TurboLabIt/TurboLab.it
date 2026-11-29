<?php
namespace App\Tests\ZZ_Commands;

use App\Command\NewsletterSendCommand;
use App\Command\ShareOnSocialCommand;
use App\Command\SitemapGeneratorCommand;
use App\Tests\BaseT;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutput;


class CommandsTest extends BaseT
{
    public function testNewsletterCommand() : void
    {
        $command = static::getService(NewsletterSendCommand::class);
        $result = $command->run( new ArrayInput([]), new ConsoleOutput() );
        $this->assertEquals(NewsletterSendCommand::SUCCESS, $result);
    }


    public function testShareOnSocialCommand() : void
    {
        $command = static::getService(ShareOnSocialCommand::class);
        $result = $command->run( new ArrayInput([]), new ConsoleOutput() );
        $this->assertEquals(ShareOnSocialCommand::SUCCESS, $result);
    }


    public function testSitemapGeneratorCommand() : void
    {
        $command = static::getService(SitemapGeneratorCommand::class);
        $result = $command->run( new ArrayInput([]), new ConsoleOutput() );
        $this->assertEquals(SitemapGeneratorCommand::SUCCESS, $result);
    }


    // a command with a test class of its own runs only there, where its behaviour is checked: a second run here could
    // meet it in another ParaTest worker, and a command finding its own lock taken fails with "already running in
    // another process"
}
