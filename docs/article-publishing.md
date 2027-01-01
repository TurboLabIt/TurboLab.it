# [Stati di pubblicazione degli articoli e news](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/article-publishing.md)

Questo documento tratta gli stati di pubblicazione di un "articolo" (inteso come "articolo oppure news"): cosa vuol dire ciascuno, chi può leggere l'articolo,
cosa ricevono i visitatori e Google, e a cosa serve la data di pubblicazione, anche quando è nel futuro. Gli stati sono
i casi di [App\Enum\PublishingStatus](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Enum/PublishingStatus.php)
e si cambiano dal menu `Stato di pubblicazione` dell'editor.


## I quattro stati: chi legge l'articolo, cosa riceve Google

In questo contesto, **"il pubblico" è il visitatore che non può modificare l'articolo**:

- bot e crawler
- chi NON è loggato
- chi È loggato ma non è né un autore dell'articolo, né un membro del team/staff

Gli autori hanno sempre accesso in lettura e modifica ai propri articoli, ma non necessariamente a quelli degli altri.

I membri del team/staff hanno sempre accesso a tutti gli articoli, indipendentemente dallo stato.

Il codice di risposta HTTP e il "meta robots" variano a seconda dello stato di pubblicazione, ma sono sempre gli stessi per tutti.

| Stato | Significato | Visibile al pubblico | Codice HTTP | Meta robots |
|---|---|---|---|---|
| **Bozza** (`DRAFT`, 0) | L'autore ci sta lavorando. Un articolo nuovo, da `/scrivi`, parte da qui | No: la pagina mostra titolo, autori e l'avviso `Articolo in lavorazione (bozza)`, senza il testo. Il titolo compare in [/viste/bozze](https://turbolab.it/viste/bozze) (`noindex,nofollow`) | 503, con `Retry-After: 86400` (un giorno) | `noindex,nofollow` |
| **In revisione** (`READY_FOR_REVIEW`, 3) | L'autore l'ha segnato come `Pronto e finito` dal menu e aspetta che un amministratore lo pubblichi. Una news segnata come finita da un membro del team/staff, invece, passa subito a `Pubblicato`, con la data in coda alle altre news | Sì, a chi ha il link, testo compreso, con l'avviso `Articolo non ancora pubblicato`. Non compare in homepage né nelle pagine dei tag: lo elencano [/viste/finiti](https://turbolab.it/viste/finiti) e il feed [/feed/nuovi-finiti](https://turbolab.it/feed/nuovi-finiti) | 200 | `noindex,nofollow` |
| **Pubblicato** (`PUBLISHED`, 5) | Approvato e online. La data di uscita è determinata da [ArticlePlanner](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Cms/ArticlePlanner.php), o da un amministratore a mano (vedi sotto) | Sì, subito, anche con la data nel futuro | 200 | `index,follow,max-image-preview:large` (`noindex,follow` per le [copie web della newsletter](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/newsletter.md#la-copia-web-fuori-dai-motori-di-ricerca---noindexfollow)) |
| **Bloccato/rimosso** (`KO`, 7) | Tolto dal sito da un amministratore | No: titolo e indirizzo diventano `Articolo non disponibile`, senza il testo | 410, dopo un 301 dal vecchio indirizzo a `/pc-642/articolo-non-disponibile-{id}` | `noindex,nofollow` |


La disponibilità dell'articolo è determinata da [ArticleSentinel::canView()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Sentinel/ArticleSentinel.php):
gli stati di `PublishingStatus::VISIBLE` (`In revisione` e `Pubblicato`), più chi può modificare l'articolo.

Il codice HTTP viene da [ArticleController::buildHtml()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Controller/ArticleController.php),
i meta robots da [Article::getMetaRobots()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Cms/Article.php).

Il menu offre tutti gli stati agli amministratori, solo `Bozza` e `Pronto e finito` a chi altro può modificare
l'articolo: lo stesso Sentinel ricontrolla la scelta sul server (`enforceCanSetPublishingStatusTo()`).


## La regola: "pubblicato" vuol dire "visibile e indicizzato subito"

Un articolo nello stato `Pubblicato` è visibile a tutti e indicizzabile subito, anche se la sua data di
pubblicazione è nel futuro. La data serve solo a scaglionare le uscite in homepage e sui social: non decide se
l'articolo è online.

- **La pagina** risponde a chiunque, con `index,follow,max-image-preview:large`:
  [Article::getMetaRobots()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Cms/Article.php)
  guarda solo lo stato, non la data
- **Google la trova presto**: tramite il topic dei commenti, che si apre alla pubblicazione (vedi
  [comments.md](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/comments.md)), tramite la pagina dell'autore e
  la sitemap notturna. Ad esempio: l'[articolo #5075](https://turbolab.it/5075), in uscita il 7 dicembre 2026, era già indicizzato il 4 dicembre
- 🛑 **Niente `noindex` fino alla data**: sarebbe il contrario della regola

Un articolo `In revisione` è già visitabile da chi ha il link (`PublishingStatus::VISIBLE`), ma con `noindex,nofollow`.


## Quali componenti aspettano la data di pubblicazione per rendere visibile un articolo

Le liste di [ArticleRepository](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Repository/Cms/ArticleRepository.php)
lasciano fuori gli articoli con la data nel futuro (`addWherePublishingStatus()`, con `excludeUpcoming` attivo per
default: `publishedAt <= CURRENT_TIMESTAMP()`). Le eccezioni passano `false` esplicitamente.

| Dove | Prima della data |
|---|---|
| Homepage, [/news](https://turbolab.it/news), pagine dei tag, [feed RSS](https://turbolab.it/feed) | assente |
| Sitemap di Google News ([/sitemap/news.xml](https://turbolab.it/sitemap/news.xml)) | assente: prende gli articoli degli ultimi due giorni fino ad adesso |
| Social | assente: [ShareOnSocialCommand](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/ShareOnSocialCommand.php) condivide un articolo quando la sua data è passata |
| Newsletter | assente: prende la settimana prima dell'invio, fino ad adesso (`findLatestForNewsletter()`) |
| `datePublished` nei dati strutturati (JSON-LD) e `article:published_time` | assenti: il JSON-LD c'è da subito, senza la data ([Article::getStructuredData()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Cms/Article.php), con `isUpcoming()`), e `dateModified` è l'ultima modifica; [templates/article/index.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/article/index.html.twig) stampa `article:published_time` solo dalla data |
| Pagina dell'autore | presente (`findByAuthor()`), con la data dell'ultima modifica al posto di quella futura |
| [Calendario](https://turbolab.it/calendario) | presente, con la sua data, per chiunque (`getByPublishedDateInterval()`) |
| Sitemap notturna | presente (`loadForSitemap()`), con `lastmod` uguale all'ultima modifica, mai una data futura |


## Quale data riceve: ArticlePlanner

La data di pubblicazione viene impostata da [ArticlePlanner](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Cms/ArticlePlanner.php)
quando lo stato cambia dal menu dell'editor:

- **Una data dell'articolo ancora nel futuro resta**; una data passata viene scartata
- **News**: distribuite nella giornata, weekend compresi. La prima alle 06:30 (o adesso), la seconda alle 08:05, poi
  un'ora, più un quarto d'ora per ogni news già in coda quel giorno, mai oltre le 21:30 (poi il giorno dopo alle 06:30).
  Una news urgente esce adesso
- **Gli altri formati** (guide comprese): un giorno lavorativo a testa, senza weekend né festività italiane, e nemmeno
  il 24 e il 31 dicembre. Oggi fino alle 12:59, dalle 13:00 il primo giorno libero a mezzanotte. Lo stesso vale per una
  guida già uscita da anni e ripubblicata dopo un aggiornamento. Una guida urgente esce adesso se non è ancora
  mezzogiorno e quel giorno non esce altro, altrimenti il giorno lavorativo successivo: gli articoli già in programma
  quel giorno passano al primo giorno libero
- **Gli amministratori** possono scegliere la data a mano, fuori da queste regole: con il selettore nella barra dei
  metadati dell'articolo, oppure trascinando l'articolo su un altro giorno del [calendario](https://turbolab.it/calendario).
  La data resta quella scelta e agli autori non arriva nessuna email.
  Il trascinamento cambia solo il giorno, non l'ora, e chiede conferma solo se la data di partenza o quella di arrivo,
  ora compresa, è già passata
- ⚠️ **L'articolo di Natale** torna al 23 dicembre ogni notte, dal 7 al 31 dicembre, qualunque data gli sia stata data a
  mano: la reimposta [ChristmasArticleGeneratorCommand](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/ChristmasArticleGeneratorCommand.php)

Quindi un articolo resta online con la data nel futuro da qualche ora (news) a qualche settimana (guide, quando la coda è
lunga).


## La data che vede chi legge

📚 Le [linee guida di Google sulle date](https://developers.google.com/search/docs/appearance/publication-dates)
chiedono di non indicare date future e di tenere uguali la data visibile e quella dei dati strutturati.

La regola: **chi non è loggato non deve vedere una data di pubblicazione futura.** Fa eccezione il
[calendario](https://turbolab.it/calendario), dove chiunque vede tutti gli articoli pubblicati, compresi quelli futuri.

Chi non può modificare l'articolo, quindi anche chi non è loggato, vede `Pubblicato` senza data finché la data è
nel futuro: [templates/article/publishing-status.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/article/publishing-status.html.twig)
la mostra solo se `Article::isUpcoming()` è falso o se l'articolo è modificabile (`Article::isEditable()`). Autori e
membri del team/staff la vedono: la pagina dell'articolo non passa dalla cache per chi è loggato. Nelle schede delle liste (la
pagina dell'autore, le viste) c'è invece per tutti la data dell'ultima modifica: le viste sono una copia in cache
uguale per ogni visitatore.

Per i due mesi dopo l'ultima modifica, il titolo di un articolo pubblicato finisce con `(aggiornato: …)`
([Article::getTitleWithFreshUpdatedAt()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Cms/Article.php)):
nella pagina, nel `<title>`, nelle anteprime dei social e nei risultati di ricerca del sito. Conta qualunque modifica, anche
una precedente alla data di uscita: una news programmata può quindi risultare aggiornata prima di essere uscita. È una
scelta voluta.


## 🔗 Vedi anche

- [social-network-sharing.md](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/social-network-sharing.md) — quando un articolo programmato va sui social
- [sitemaps.md](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/sitemaps.md) — la sitemap notturna e quella di Google News
- [newsletter.md](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/newsletter.md) — quali articoli entrano nella newsletter
- [comments.md](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/comments.md) — il topic dei commenti, che si apre alla pubblicazione
