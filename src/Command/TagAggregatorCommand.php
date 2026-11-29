<?php
namespace App\Command;

use App\Service\Cms\Tag;
use App\Service\Factory;
use App\ServiceCollection\Cms\TagCollection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TurboLabIt\BaseCommand\Command\AbstractBaseCommand;


#[AsCommand(name: 'TagAggregator', description: 'Replace the synonym tags listed in BAD_TAGS with their main tag')]
class TagAggregatorCommand extends AbstractBaseCommand
{
    const array BAD_TAGS = [
        'windowsxp' => Tag::ID_WINDOWS, 'windows7' => Tag::ID_WINDOWS,
        'windows8' => Tag::ID_WINDOWS, 'windows80' => Tag::ID_WINDOWS, 'windows81' => Tag::ID_WINDOWS,
        'windows10' => Tag::ID_WINDOWS, 'windows11' => Tag::ID_WINDOWS, 'windows12' => Tag::ID_WINDOWS,
        //
        'blockchain' => Tag::ID_CRYPTOCURRENCIES, 'masternode' => Tag::ID_CRYPTOCURRENCIES,
        //
        'tablet' => Tag::ID_SMARTPHONE,
        //
        'virus' => Tag::ID_ANTIVIRUS_MALWARE, 'malware' => Tag::ID_ANTIVIRUS_MALWARE, 'antivirusantimalware' => Tag::ID_ANTIVIRUS_MALWARE,
        'ransomware' => Tag::ID_ANTIVIRUS_MALWARE, 'adware' => Tag::ID_ANTIVIRUS_MALWARE,
        'rootkit' => Tag::ID_ANTIVIRUS_MALWARE, 'browserhijacking' => Tag::ID_ANTIVIRUS_MALWARE,
        //
        'bufale' => Tag::ID_FAKE_NEWS, 'bufala' => Tag::ID_FAKE_NEWS, 'fakenews' => Tag::ID_FAKE_NEWS, 'disinformazione' => Tag::ID_FAKE_NEWS,
        //
        'disinstallare' => Tag::ID_UNINSTALL, 'disinstallazioni' => Tag::ID_UNINSTALL, 'disinstallazione' => Tag::ID_UNINSTALL,
        'rimozioneprogrammi' => Tag::ID_UNINSTALL,
        //
        'aggiornamentosoftware' => Tag::ID_SOFTWARE_UPDATE, 'aggiornamento' => Tag::ID_SOFTWARE_UPDATE, 'aggiornamenti' => Tag::ID_SOFTWARE_UPDATE,
        //
        'providerconnettivitaccessointernetisp' => Tag::ID_INTERNET_PROVIDER, 'digitaldivide' => Tag::ID_INTERNET_PROVIDER,
        'adsl' => Tag::ID_INTERNET_PROVIDER, 'fibra' => Tag::ID_INTERNET_PROVIDER,
        'connessione' => Tag::ID_INTERNET_PROVIDER,
        'retedatimobile3g4glte' => Tag::ID_INTERNET_PROVIDER, 'operatoriditelefonia' => Tag::ID_INTERNET_PROVIDER,
        'isp' => Tag::ID_INTERNET_PROVIDER,
        //
        'lan' => Tag::ID_LAN,
        //
        'wakeonlan' => Tag::ID_WAKE_ON_LAN,
        //
        'bloccapubblicitadblock' => Tag::ID_ADBLOCK,
        //
        'connettoreusb' => Tag::ID_USB, 'usb3' => Tag::ID_USB, 'usbconnector' => Tag::ID_USB,
        //
        'recuperofile' => Tag::ID_DATA_RECOVERY
    ];


    #[\Override]
    protected bool $allowDryRunOpt = true;

    protected array $arrChanges = [];


    public function __construct(protected TagCollection $tags, protected EntityManagerInterface $em, protected Factory $factory)
    {
        parent::__construct();
    }


    #[\Override]
    protected function initialize(InputInterface $input, OutputInterface $output) : void
    {
        parent::initialize($input, $output);

        // a run lists only its own changes, also when the same instance runs again (a test runs it twice)
        $this->arrChanges = [];
    }


    public function __invoke() : int
    {
        $this
            ->fxTitle('Loading tags...')
            ->tags->loadAll();

        $this->fxOK( count($this->tags) . " tag(s) loaded");

        $this->processItems($this->tags, $this->assignReplacement(...));

        $this->fxTitle("📊 Changes...");

        $tagsNum        = count($this->arrChanges);
        $articlesNum    = array_sum( array_column($this->arrChanges, 'articles') );

        if( $tagsNum > 0 ) {

            new Table($this->output)
                ->setHeaders(['Tag ID', 'Tag', 'Current replacement ID', 'Replacement ID', 'Replacement', 'Articles'])
                ->setRows($this->arrChanges)
                ->render();
        }

        if( $this->isDryRun(true) ) {

            $this->fxWarning("🧪 Nothing written: ##$tagsNum## tag(s) to change, ##$articlesNum## article(s) to move");
            return $this->endWithSuccess();
        }

        $this->em->flush();
        $this->fxOK("##$tagsNum## tag(s) changed, ##$articlesNum## article(s) moved");

        return $this->endWithSuccess();
    }


    #[\Override]
    protected function iteratorSkipCondition(mixed $id, mixed $tag) : bool
    {
        $key = $tag->getTitleComparable();
        return !array_key_exists($key, static::BAD_TAGS);
    }


    protected function assignReplacement(int $id, Tag $tag) : static
    {
        $key            = $tag->getTitleComparable();
        $replacementId  = static::BAD_TAGS[$key];
        $replacement    = $this->tags->get($replacementId);

        if( empty($replacement) ) {
            $this->endWithError("Replacement tag with ID ##$replacementId## for ##$key## doesn't exist");
        }

        if( $tag->getId() == $replacement->getId() ) {
            $this->endWithError("Tag ##$key## cannot be self-replacing!");
        }

        $currentReplacementId   = $tag->getEntity()->getReplacement()?->getId();
        $articlesNum            = $tag->getEntity()->getArticles()->count();

        if( $currentReplacementId !== $replacement->getId() || $articlesNum > 0 ) {

            $this->arrChanges[] = [
                'id'                    => $tag->getId(),
                'title'                 => $tag->getTitle(),
                'currentReplacementId'  => $currentReplacementId ?? '',
                'replacementId'         => $replacement->getId(),
                'replacementTitle'      => $replacement->getTitle(),
                'articles'              => $articlesNum
            ];
        }

        // not even in memory: a later flush in the same process would write it
        if( $this->isNotDryRun(true) ) {

            $this->factory->createTagEditor( $tag->getEntity() )
                ->setReplacement($replacement);
        }

        return $this;
    }
}
