# [Dev snippet](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/dev-snippet.md)


## 👤 Utente corrente e login

````php
$this->getCurrentUser();    // il service App\Service\User, oppure null: da passare al template come 'CurrentUser'
$this->getUser();           // l'entity App\Entity\PhpBB\User, oppure null
$this->loginRequired();     // AccessDeniedException per chi non ha eseguito il login
````

````html
{% if CurrentUser and CurrentUser.isEditor %}
    ...
{% endif %}
````

Le pagine informative e di manutenzione (`/info`, `/scarica/da-controllare`, `/immagini/orfane`) rispondono 200 a tutti, ma mostrano i dati solo a chi ha eseguito il login: scelta voluta, al posto di un errore.

* [BaseController.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Controller/BaseController.php)
* [file/need-fixing.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/file/need-fixing.html.twig)


## 🥷 CSRF

````php
const string CSRF_TOKEN_ID  = 'something';
...
'csrfTokenFieldName'    => static::CSRF_TOKEN_PARAM_NAME,
'csrfToken'             => $this->csrfTokenManager->getToken(static::CSRF_TOKEN_ID)->getValue()
````

* [ArticleNewController.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Controller/Editor/ArticleNewController.php)
* [🔍 Search](https://github.com/search?q=repo%3ATurboLabIt%2FTurboLab.it%20CSRF_TOKEN_ID&type=code)


````html
<input type="hidden" name="{{ csrfTokenFieldName }}" value="{{ csrfToken }}">
````

* [article/editor/new.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/article/editor/new.html.twig)
* [🔍 Search](https://github.com/search?q=repo%3ATurboLabIt%2FTurboLab.it%20%7B%7B%20csrfToken%20%7D%7D&type=code)


````php
$this->validateCsrfToken();
````

* [ArticleNewController.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Controller/Editor/ArticleNewController.php)
* [🔍 Search](https://github.com/search?q=repo%3ATurboLabIt%2FTurboLab.it%20validateCsrfToken&type=code)


## 🛑 Endpoint AJAX

````php
$this->ajaxOnly();

try {
    ...
} catch(Exception|Error $ex) {

    return $this->textErrorResponse($ex);
}
````

- `ajaxOnly()` non controlla nulla in dev e test: una prova passa anche senza `XMLHttpRequest`, quindi il controllo va verificato a parte
- `textErrorResponse()` risponde con il messaggio dell'eccezione e il suo codice (400 per una richiesta che Symfony stesso rifiuta di leggere), e ⚠️ non scrive nulla nel log, nemmeno per un 500: scelta voluta. Finiscono in `prod.log` solo gli errori che nessuno intercetta, 4xx compresi, tranne 404, 405 e quelli di `ajaxOnly()` ([framework.yaml](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/packages/framework.yaml), [monolog.yaml](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/packages/monolog.yaml))


## 🪧 Chalkboard message

````html
{% embed 'parts/alert-chalkboard.html.twig' %}

    {% block alertTitle %}
       ....
    {% endblock %}

    {% block alertBodyStyle %}{% endblock %}
    {% block alertBody %}
        <div>...</div>
    {% endblock %}

{% endembed %}
````

* [article/index.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/article/index.html.twig)
* [🔍 Search](https://github.com/search?q=repo%3ATurboLabIt%2FTurboLab.it%20alert-chalkboard.html.twig&type=code)


## Env check

````php
use EnvTrait;

public function __construct(ParameterBagInterface $parameters)
{
    $this->parameters = $parameters;
}

public function something()
{
    if( $this->isDev() ) {
      ...
    }
}
...
````


## 🗄️ Pagina in cache

````php
public function index(?int $page = null) : Response
    { return $this->tliStandardControllerResponse(["app_news"], $page); }

#[\Override]
protected function buildHtmlNumPage(?int $page) : Response|string { ... }
````

* [NewsController.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Controller/NewsController.php)
* [TagController.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Controller/TagController.php) (con un pezzo di URL nella chiave)

La copia in cache dura 10 minuti (`CACHE_DEFAULT_EXPIRY`), 4 ore per articoli, tag e autori. ⚠️ Una modifica fatta direttamente nel database si vede solo allora, oppure dopo un deploy.

- in dev e test `isCachable()` risponde sempre `false` (tranne a una richiesta locale con l'header `x-tli-cache-warmer`), quindi un test HTTP non vede i problemi della cache: si prova direttamente la logica, come in [ViewCacheKeyCollisionTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Security/ViewCacheKeyCollisionTest.php)
- una chiave con dentro un pezzo di URL passa sempre da `buildViewCacheKey('tag', $tagSlugDashId, $page)`: aggiunge il prefisso del controller, perché due pagine diverse non abbiano la stessa chiave, e codifica i caratteri che Symfony Cache rifiuta
- la copia è una sola per tutti i visitatori: niente che dipenda da chi guarda. Una pagina che cambia per chi ha eseguito il login usa `isCachable(true)`, che per lui la costruisce ogni volta
- fa eccezione il formato delle immagini (AVIF, WebP, PNG...), che dipende da ciò che il client supporta: c'è una copia per ogni formato, e la chiave passa da `addImageFormat($cacheKey)`. ⚠️ Solo la chiave, mai i tag: `invalidateTags()` deve svuotarle tutte


## Cached response

````php
$html =
    $this->cache->get($cacheKey, function(ItemInterface $cacheItem) use(...) {

        $cacheItem->expiresAfter(3600 * 24);

        return
            $this->renderView(..., [
                ...
            ]);
    });

return new Response($html);
````

⚠️ Un elemento salvato così sta in `cache.app`, che `php bin/console cache:clear` **non** svuota: in dev serve `php bin/console cache:pool:clear cache.app` (`/manifest.json`, ad esempio, ci resta 90 giorni). Un deploy, invece, svuota tutto.


## 🕒 Date e ora

````php
use function Symfony\Component\Clock\now;

#[ORM\Column]
protected ?DateTimeImmutable $publishedAt = null;

$twoDaysAgo = now('-2 days');
$tomorrow   = $twoDaysAgo->modify('+3 days');
````

- sempre `DateTimeImmutable`, mai `DateTime`: DBAL 4.6 ha deprecato i tipi mutabili e DBAL 5 li toglie. Lo controlla [ImmutableDatesTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Convention/ImmutableDatesTest.php), che legge anche i sorgenti
- ⚠️ `$date->modify('+1 day');` da solo su una riga non fa nulla: il risultato va assegnato
- `createdAt` e `updatedAt` arrivano da [TimestampableEntityTrait](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Trait/TimestampableEntityTrait.php), non dal trait di Gedmo con lo stesso scopo, che usa `DateTime`
- l'ora corrente è `now()`, mai `new DateTimeImmutable()`, `time()` o `date()`: così un test la sposta con `ClockSensitiveTrait::mockTime()`. Le eccezioni: una query che usa il `NOW()` di MySQL e i valori confrontati con quello, gli orari che controlla un altro orologio (sessioni di phpBB, token di Google, file su disco), l'attesa del lock delle immagini animate (con l'ora ferma non finirebbe mai) e `TliRuntime`, che le *special page* caricano senza l'autoloader di Composer


## 🔢 Valori ammessi: enum

````php
#[ORM\Column(type: Types::SMALLINT, enumType: PublishingStatus::class)]

PublishingStatus::fromInput($status);                                   // da una richiesta: InvalidEnumException se non esiste
in_array($status, PublishingStatus::AUTHOR_SETTABLE, true);
$sql .= " AND publishing_status = " . PublishingStatus::PUBLISHED->value;
````

* [src/Enum/](https://github.com/TurboLabIt/TurboLab.it/tree/main/src/Enum)

Database, documenti di Meilisearch e JSON dell'editor continuano a contenere il numero: serve `->value` ovunque il valore finisca in una query SQL, in una stringa o come chiave di un array. I valori che non vengono mai salvati (`FORMAT_ACTION_SPONSOR`, `PUBLISHING_ACTION_PUBLISH_URGENTLY`) restano costanti intere di [Article](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Cms/Article.php).


## ↕️ Ordinamento in Doctrine

````php
use SortDirection;

->orderBy('t.publishedAt', SortDirection::Descending)
````

Mai le stringhe `'ASC'` e `'DESC'`, deprecate da ORM 3.7 (in SQL e DQL scritti a mano vanno ancora bene). Lo controlla [DoctrineSortDirectionTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Convention/DoctrineSortDirectionTest.php): segnala anche una direzione tenuta in una variabile, perché da lì non può leggerne il tipo.


## ⌨️ Comando console

````php
#[AsCommand(name: 'ShareOnSocial', description: '...')]
class ShareOnSocialCommand extends AbstractBaseCommand
{
    const string CLI_OPT_SERVICES   = 'service';

    #[\Override]
    protected bool $allowDryRunOpt  = true;

    public function __invoke(#[Option('Limit to these services', self::CLI_OPT_SERVICES)] array $arrServices = []) : int
    {
        ...
        return $this->endWithSuccess();
    }
}
````

* [ShareOnSocialCommand.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/ShareOnSocialCommand.php)
* [FilesHasherCommand.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/FilesHasherCommand.php) (senza opzioni sue)
* [AbstractBaseCommand.php](https://github.com/TurboLabIt/php-symfony-basecommand/blob/main/src/Command/AbstractBaseCommand.php)

- il nome di un'opzione è nella sua costante `CLI_OPT_*`: la usa il cron, quindi rinominare il parametro non deve cambiarlo
- chi ridefinisce `initialize()` chiama `parent::initialize()`, o il comando non parte. `buildItemTitle()` e `iteratorSkipCondition()` ricevono un `mixed`: un tipo più stretto è un errore fatale
- con `--dry-run` non basta saltare il `flush()`: un'entity modificata, o passata a `persist()` o `remove()`, verrebbe scritta dal primo `flush()` successivo nello stesso processo


## 🐚 Script bash che aspettano un tasto

⚠️ Mai annidare `sudo … | sudo tee` in uno script che chiede di premere un tasto: sudo-rs, il `sudo` di Ubuntu 26.04, si prende il tasto al posto dello script. [deploy.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/deploy.sh) usa `sudo script -qe` proprio per questo.


## 🔣 Caratteri invisibili

Un separatore di riga (U+2028), un segno di direzione, uno spazio a larghezza zero o un BOM non si scrive mai come carattere: si costruisce dal suo codice (`String.fromCodePoint(0x2028)` in JavaScript, `mb_chr(0x2028)` in PHP, `chr(0x2028)` in Python) o si cerca con la sua categoria (`\p{Zl}`, con il flag `u`). Nel sorgente non si vede, GitHub lo segnala, e un U+2028 rompe una regex JavaScript.

⚠️ Claude Code può scrivere nel file il carattere vero al posto di una sequenza di escape a quattro cifre: dopo averne scritta una, si controlla.


## 🏷️ Attributi e tipi nativi, non YAML e docblock

- i valori di `.env` e i parametri arrivano nel costruttore con `#[Autowire]`, più `#[\SensitiveParameter]` su chiavi, token e password; i listener sono `#[AsEventListener]` o `#[AsDoctrineListener]`, filtri e funzioni Twig `#[AsTwigFilter]` o `#[AsTwigFunction]`. [config/services.yaml](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/services.yaml) resta quello di Symfony
- la configurazione che arriva da una *recipe* resta com'è, anche dove non ci serve: `composer recipes:update` la aggiorna senza conflitti
- un docblock spiega, oppure dichiara il contenuto di una `Collection<int, ArticleTag>` che PHPStan usa per controllare il codice. Mai uno scritto solo per far tacere PHPStan


## 🧪 Strade già provate e scartate

Misurate sul codice e sui dati del sito il 2026-11-29: prima di riproporne una serve un motivo nuovo.

- **`Dom\HTMLDocument` per il corpo degli articoli**: qualche articolo viene letto in modo diverso, e cambia l'*escaping* degli attributi
- **L'estensione Uri di PHP 8.5 per gli indirizzi dei Download**: RFC 3986 rifiuta `ed2k://`, WHATWG tratta diversamente i domini internazionali. Restano `parse_url()` e `filter_var()`
- **`#[MapQueryParameter]`, `#[IsCsrfTokenValid]`, `#[IsGranted]`, `getInt()` e `getBoolean()`**: rispondono 400, 401 o 404 dove il sito risponde altro. Dove ci sono già, restano
- **Un test in `tests/Convention/` che imponga `now()`**: segnalerebbe anche ogni `new DateTimeImmutable($valore)` che legge una data, e sono molti


## 💤 Migliorie rimandate

Viste il 2026-11-29 e rimandate per scelta: non si ripropongono, si tirano fuori quando qualcuno chiede cosa resta da migliorare. Chi ne fa una toglie la sua riga.

- la finestra dei tag dell'editor inverte, a ogni salvataggio, due tag principali con lo stesso *ranking*, e con loro l'URL dell'articolo
- `ShareOnSocial` non ha un limite all'indietro per i video (gli articoli ce l'hanno, 12 ore), e fuori da prod il video a caso va in errore se la lista è vuota
- i log del cron ricevono una riga per ogni elemento, circa 31.000 per ogni `FilesToArticles`: `IteratorTrait` di [php-symfony-basecommand](https://github.com/TurboLabIt/php-symfony-basecommand) ridisegna la barra a ogni passo
- `FilesHasher` fa un solo `flush()`, alla fine, e non gestisce `md5_file()` che restituisce `false`
- le immagini che un articolo mostra e il database non ha più le elenca solo `ImagesToArticles`: agli autori non lo dice nessuno
- `ChristmasArticleGeneratorTest` riscrive a ogni esecuzione l'edizione vera dell'anno sul database di dev
- `Tag::getArticles()` ignora la pagina richiesta se ne ha già caricata una
- la barra finale e i segmenti `.` e `..` nei link ad articoli e tag non vengono normalizzati (due badge linkano così: il controllo dei link dei test dovrebbe seguire un 301)
- un client che accetta solo `image/jpeg` non riceve mai il formato `jpg` (`Image::getClientSupportedBestFormat()` cerca `image/jpg`)

Resta invece com'è, per scelta, il `FILTER_VALIDATE_INT` sul cambio di stato di un articolo: `03` e `3.0` sono un 400.
